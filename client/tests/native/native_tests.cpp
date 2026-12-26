#include "actions/equipment.hpp"
#include "client/action_inventory.hpp"
#include "client/actor_locks.hpp"
#include "client/automatic_activation.hpp"
#include "client/connection_notice.hpp"
#include "client/menu_bridge_codec.hpp"
#include "client/menu_panels.hpp"
#if defined(_WIN32)
#ifndef NOMINMAX
#define NOMINMAX
#endif
#include "client/context_publication.hpp"
#include "client/isolated_portrait.hpp"
#include "client/player_dialogue.hpp"
#include "client/visual_capture.hpp"
#include "net/winhttp_notify_transport.hpp"
#endif
#include "client/auto_portraits.hpp"
#include "client/conversation_holds.hpp"
#include "client/object_npcs.hpp"
#include "client/order_action.hpp"
#include "client/private_narrator.hpp"
#include "client/spectator_sync.hpp"
#include "client/synth_client.hpp"
#include "features/speech/FillerAdmission.h"
#include "features/speech/OpenMicRules.h"
#include "features/speech/VoiceMuteHold.h"
#include "core/cancellation.hpp"
#include "core/config.hpp"
#include "core/event_witness.hpp"
#include "core/merchant_stock.hpp"
#include "core/object_npc_store.hpp"
#include "core/priority_event_queue.hpp"
#include "core/runtime_identity.hpp"
#include "core/save_context.hpp"
#include "core/snapshot.hpp"
#include "core/task_lanes.hpp"
#include "core/world_event.hpp"
#include "fallout/fake_fallout_runtime.hpp"
#include "fallout/flat/flat_confirmation_view.hpp"
#include "fallout/musician_performance.hpp"
#include "fallout/game_thread_dispatcher.hpp"
#include "fallout/seat_order.hpp"
#include "features/bgl/BglMerchantRestock.h"
#include "features/bgl/BglPositions.h"
#include "features/books/PhysicalDiaries.h"
#include "features/chat/ChatPanel.h"
#include "features/diary/DiaryAudioPlayer.h"
#include "features/saves/RollbackPrompt.h"
#include "features/settings/NativeProfiles.h"
#include "features/speech/LineTiming.h"
#include "integration/native_api.hpp"
#include "net/game_rpc_reads.hpp"
#include "ui/server_page_url.hpp"
#include "net/notify_wake.hpp"
#include "presentation/dialogue_presentation.hpp"
#include "presentation/scene_admission.hpp"
#include "targeting/targeting.hpp"
#include "trade/confirmed_trade.hpp"
#include "ui/hud_layout.hpp"
#include "ui/prisma_settings.hpp"
#include "ui/settings_catalog.hpp"
#include "voice/voice_sample_resolver.hpp"
#include "voice/voice_sample_worker.hpp"

#include <atomic>
#include <chrono>
#include <cmath>
#include <condition_variable>
#include <exception>
#include <future>
#include <iostream>
#include <limits>
#include <mutex>
#include <stdexcept>
#include <string>
#include <thread>
#include <type_traits>
#include <utility>
#include <vector>

namespace {

using namespace std::chrono_literals;
using synth::core::EventPriority;
using synth::core::QueuePushResult;
using synth::core::RuntimeGeneration;
using synth::core::RuntimeVariant;
using synth::core::SnapshotClock;
using synth::core::UnitVector3;
using synth::core::Vec3;
using synth::core::WorldPose;

int assertions = 0;

#define CHECK(condition)                                                                        \
    do {                                                                                        \
        ++assertions;                                                                           \
        if (!(condition)) {                                                                     \
            throw std::runtime_error{std::string{"CHECK failed: "} + #condition + " at " +     \
                                     __FILE__ + ":" + std::to_string(__LINE__)};                \
        }                                                                                       \
    } while (false)

template <class Exception, class Function>
void check_throws(Function&& function) {
    ++assertions;
    try {
        std::forward<Function>(function)();
    } catch (const Exception&) {
        return;
    }
    throw std::runtime_error{"expected exception was not thrown"};
}

WorldPose pose(Vec3 position = {}) {
    return WorldPose{position,
                     UnitVector3::from({0.0, 2.0, 0.0}),
                     UnitVector3::from({0.0, 0.0, 3.0})};
}

void test_runtime_identity() {
    using namespace synth::core;
    CHECK(to_string(Game::fallout4) == "fo4");
    CHECK(to_string(RuntimeVariant::flat) == "flat");
    CHECK(to_string(RuntimeVariant::vr) == "vr");
    CHECK(parse_game("fo4") == Game::fallout4);
    CHECK(!parse_game("fallout4"));
    CHECK(parse_runtime_variant("flat") == RuntimeVariant::flat);
    CHECK(parse_runtime_variant("vr") == RuntimeVariant::vr);
    CHECK(!parse_runtime_variant("VR"));
}

void test_combat_target_identity_and_unavailable_evidence() {
    using namespace synth::core;
    const ActorSnapshot source{0x0001A4D7, "Preston", {}, "Fallout4.esm", "save:one", true, false, true};
    const CombatTargetSnapshot observed{"identified", CombatantIdentity{0xFF000123, "Fallout4.esm", "save:one", "Raider", "HumanRace"}};
    const auto enriched = source.with_combat_target(observed);
    CHECK(source.combat_target().observation == "unavailable");
    CHECK(enriched.combat_target() == observed);
    CHECK(source.with_details_from(enriched).combat_target() == observed);
    const ActorSnapshot peaceful{source.form_id(), source.name(), {}, source.origin_plugin(), source.playthrough_id()};
    CHECK(peaceful.with_details_from(enriched).combat_target().observation == "unavailable");
    CHECK(source.with_combat_target({"none", std::nullopt}).combat_target().observation == "none");
    for (int bad = 0; bad < 9; ++bad) {
        auto value = observed;
        if (bad == 0) value.observation = "unavailable";
        if (bad == 1) value.observation = "none";
        if (bad == 2) value.observation = "guessed";
        if (bad == 3) value.actor.reset();
        if (bad == 4) value.actor->form_id = source.form_id();
        if (bad == 5) value.actor->playthrough_id = "foreign:save";
        if (bad == 6) value.actor->origin_plugin = "../Fallout4.esm";
        if (bad == 7) value.actor->display_name.clear();
        if (bad == 8) value.actor->form_id = 0;
        check_throws<std::invalid_argument>([&] { (void)source.with_combat_target(value); });
    }
    check_throws<std::invalid_argument>([&] { (void)peaceful.with_combat_target(observed); });
    for (const auto state : {std::pair{false, false}, std::pair{true, true}}) {
        const ActorSnapshot unavailable{source.form_id(), source.name(), {}, source.origin_plugin(), source.playthrough_id(), state.first, state.second, true};
        check_throws<std::invalid_argument>([&] { (void)unavailable.with_combat_target(observed); });
    }
}

void test_generation_and_cancellation() {
    using namespace synth::core;
    GenerationClock clock;
    const auto first = clock.current();
    CHECK(first == RuntimeGeneration::initial());
    CHECK(clock.is_current(first));
    check_throws<std::invalid_argument>([] { (void)RuntimeGeneration::from_value(0); });

    CancellationSource source{first};
    auto token = source.token();
    CancellationSource turn_a{token};
    CancellationSource turn_b{token};
    CHECK(turn_a.token().generation() == first);
    CancellationSource child{turn_a.token()};
    CancellationSource grandchild{child.token()};
    CHECK(turn_a.contains(turn_a.token()));
    CHECK(turn_a.contains(child.token()));
    CHECK(turn_a.contains(grandchild.token()));
    CHECK(!turn_a.contains(turn_b.token()));
    CHECK(!turn_a.contains(token));
    CHECK(!turn_a.contains(CancellationToken{}));
    CHECK(!turn_a.cancel_if_owner(turn_b.token()));
    CHECK(!turn_a.cancel_if_owner(token));
    CHECK(!turn_a.cancel_if_owner(child.token()));
    CHECK(!turn_a.cancel_if_owner(CancellationToken{}));
    CHECK(!turn_a.is_cancelled());
    CHECK(turn_a.cancel_if_owner(turn_a.token()));
    CHECK(child.is_cancelled());
    CHECK(grandchild.is_cancelled());
    CHECK(turn_a.contains(grandchild.token())); // Identity ownership is separate from cancellation state.
    CHECK(!turn_b.cancel_if_owner(turn_a.token()));
    CHECK(turn_a.token().is_cancelled());
    CHECK(!turn_b.is_cancelled());
    CHECK(!source.is_cancelled());
    check_throws<std::invalid_argument>([] { (void)CancellationSource{CancellationToken{}}; });
    CHECK(!token.is_cancelled());
    CHECK(token.is_current(clock));

    const auto second = clock.advance();
    CHECK(second.value() == first.value() + 1);
    CHECK(!token.is_current(clock));
    source.cancel();
    CHECK(source.is_cancelled());
    CHECK(token.is_cancelled());
    CHECK(turn_b.is_cancelled());
    CHECK(synth::core::CancellationToken{}.is_cancelled());
}

void test_snapshot_values_and_immutability() {
    using namespace synth::core;
    check_throws<std::invalid_argument>([] { (void)UnitVector3::from({0.0, 0.0, 0.0}); });
    check_throws<std::invalid_argument>([] {
        (void)UnitVector3::from({std::numeric_limits<double>::infinity(), 0.0, 0.0});
    });
    const auto unit = UnitVector3::from({0.0, 3.0, 4.0});
    CHECK(std::abs(unit.value().y - 0.6) < 1e-12);
    CHECK(std::abs(unit.value().z - 0.8) < 1e-12);
    check_throws<std::invalid_argument>([] { (void)synth::core::ActorSnapshot{0, "npc", {}}; });
    check_throws<std::invalid_argument>([] { (void)synth::core::ActorSnapshot{1, "", {}}; });
    CHECK((ActorSnapshot{1,"Unobserved",{}}.inventory_observation() == "unavailable"));
    const auto inventory_actor = [](std::size_t count) {
        return ActorSnapshot{1,"Inventory",{},"Fallout4.esm","save-a",true,false,false,false,false,
            1,"","","",false,100,100,
            std::vector<InventoryItemSnapshot>(count,{0x4822,"Fallout4.esm","Pistol",1,50,4.2,43,false}),
            std::nullopt,{},"unavailable","unknown","unknown",false,0,false,false,false,std::nullopt,0,"","complete"};
    };
    CHECK(inventory_actor(512).inventory().size()==512);
    check_throws<std::invalid_argument>([&] { (void)inventory_actor(513); });
    CHECK((ActorSnapshot{1,"Unobserved",{}}.faction_completeness() == "unavailable"));
    CHECK((!ActorSnapshot{1,"Unobserved",{}}.health_percent_available()));
    CHECK((!ActorSnapshot{1,"Unobserved",{}}.action_points_percent_available()));
    const ActorSnapshot measured{1,"Measured",{},"Fallout4.esm","save-a",true,false,false,false,false,
        1,"","","",false,0,40,{},std::nullopt,{},"unavailable","unknown","unknown",false,0,
        false,false,false,std::nullopt,0,"","unavailable","unavailable",true,false};
    CHECK(measured.health_percent()==0 && measured.health_percent_available());
    CHECK(measured.action_points_percent()==40 && !measured.action_points_percent_available());
    const FactionMembershipSnapshot valid_faction{
        0x5DE41, "Fallout4.esm", "MinutemenFaction", "MinutemenFaction", 0};
    const FactionMembershipSnapshot invalid_faction{
        0x5DE41, "../unsafe.esm", "Unsafe", "", 0};
    CHECK(valid_faction.valid());
    CHECK(!invalid_faction.valid());
    const auto faction_actor = [&](const std::string& mode, const std::string& quality,
                                   std::vector<FactionMembershipSnapshot> factions) {
        return ActorSnapshot{1,"NPC",{},"Fallout4.esm","save-a",true,false,false,false,false,
            1,"","","",false,100,100,{},std::nullopt,std::move(factions),mode,
            "unknown","unknown",false,0,false,false,false,std::nullopt,0,"","unavailable",quality};
    };
    for (const auto mode : {"effective","base_only"}) {
        CHECK(faction_actor(mode,"complete",{}).faction_completeness()=="complete");
        CHECK(faction_actor(mode,"partial",{valid_faction}).faction_completeness()=="partial");
        CHECK(faction_actor(mode,"",{}).faction_completeness()=="partial");
        check_throws<std::invalid_argument>([&]{(void)faction_actor(mode,"unavailable",{});});
    }
    CHECK(faction_actor("unavailable","unavailable",{}).faction_completeness()=="unavailable");
    check_throws<std::invalid_argument>([&]{(void)faction_actor("unavailable","complete",{});});
    check_throws<std::invalid_argument>([&]{(void)faction_actor("unavailable","unavailable",{valid_faction});});
    check_throws<std::invalid_argument>([&]{(void)faction_actor("effective","invented",{});});
    const PackageSnapshot valid_package{
        0xA2420, "Fallout4.esm", "SandboxPackage", "SandboxPackage"};
    CHECK(valid_package.valid());

    std::vector<ActorSnapshot> actors;
    actors.emplace_back(0x1234, "Piper", Vec3{1.0, 2.0, 3.0});
    const auto now = SnapshotClock::now();
    RuntimeSnapshot snapshot{Game::fallout4,
                             RuntimeVariant::flat,
                             RuntimeGeneration::initial(),
                             9,
                             now,
                             pose(),
                             std::nullopt,
                             std::nullopt,
                             std::nullopt,
                             ActorSnapshot{0x14, "Sole Survivor", {}, "Fallout4.esm", "unknown"},
                             std::move(actors)};
    CHECK(snapshot.actors().size() == 1);
    CHECK(snapshot.actors_observation() == "partial");
    for (const auto quality : {"complete", "partial", "unavailable"}) {
        const RuntimeSnapshot observed{Game::fallout4, RuntimeVariant::flat, RuntimeGeneration::initial(),
            1, now, pose(), std::nullopt, std::nullopt, std::nullopt,
            ActorSnapshot{0x14,"Player",{}}, {}, 0, std::nullopt, {}, {}, {}, {}, {}, {}, {}, quality};
        CHECK(observed.actors_observation() == quality);
        CHECK(observed.with_requested_actor(snapshot.actors().front()).actors_observation() == "partial");
        CHECK(observed.actors().empty());
    }
    for (const auto quality : {"invented", "cached", "unavailable"}) {
        check_throws<std::invalid_argument>([&] {
            (void)RuntimeSnapshot{Game::fallout4, RuntimeVariant::flat, RuntimeGeneration::initial(),
                1, now, pose(), std::nullopt, std::nullopt, std::nullopt,
                snapshot.player(), snapshot.actors(), 0, std::nullopt, {}, {}, {}, {}, {}, {}, {}, quality};
        });
    }
    CHECK(snapshot.nearby_items_observation() == "unavailable");
    CHECK(snapshot.points_of_interest_observation() == "unavailable");
    for (const auto quality : {"complete", "partial", "cached", "unavailable"}) {
        const RuntimeSnapshot observed{Game::fallout4, RuntimeVariant::flat, RuntimeGeneration::initial(),
            1, now, pose(), std::nullopt, std::nullopt, std::nullopt,
            ActorSnapshot{0x14,"Player",{}}, {}, 0, std::nullopt, {}, {}, {}, {}, {}, quality, quality};
        CHECK(observed.nearby_items_observation() == quality);
        CHECK(observed.points_of_interest_observation() == quality);
    }
    check_throws<std::invalid_argument>([&] {
        (void)RuntimeSnapshot{Game::fallout4, RuntimeVariant::flat, RuntimeGeneration::initial(),
            1, now, pose(), std::nullopt, std::nullopt, std::nullopt,
            ActorSnapshot{0x14,"Player",{}}, {}, 0, std::nullopt, {}, {}, {}, {}, {}, "invented", "complete"};
    });
    CHECK(snapshot.actors()[0].name() == "Piper");
    CHECK(snapshot.actors()[0].origin_plugin() == "Fallout4.esm");
    CHECK(snapshot.actors()[0].playthrough_id() == "unknown");
    CHECK(snapshot.effective_listener_pose(now) == &snapshot.player_pose());
    CHECK(snapshot.hmd_pose_capability(now) == PoseCapability::unavailable);

    static_assert(std::is_same_v<decltype(std::declval<const RuntimeSnapshot&>().actors()),
                                 const std::vector<ActorSnapshot>&>);
    check_throws<std::invalid_argument>([&] {
        (void)RuntimeSnapshot{Game::fallout4,
                              RuntimeVariant::flat,
                              RuntimeGeneration::initial(),
                              1,
                              now,
                              pose(),
                              TimedPose{pose(), now, 5ms, 1},
                              std::nullopt,
                              std::nullopt,
                              ActorSnapshot{0x14, "Sole Survivor", {}, "Fallout4.esm", "unknown"},
                              {}};
    });
}

void test_priority_queue_reservations_and_halt() {
    synth::core::BoundedPriorityEventQueue<std::string> queue{5, 2, 1};
    CHECK(queue.try_push("background", EventPriority::background) == QueuePushResult::accepted);
    CHECK(queue.try_push("normal", EventPriority::normal) == QueuePushResult::accepted);
    CHECK(queue.try_push("background-2", EventPriority::background) == QueuePushResult::saturated);
    CHECK(queue.try_push("player-1", EventPriority::player) == QueuePushResult::accepted);
    CHECK(queue.try_push("player-2", EventPriority::player) == QueuePushResult::accepted);
    CHECK(queue.try_push("player-3", EventPriority::player) == QueuePushResult::saturated);

    CHECK(queue.try_pop() == "player-1");
    CHECK(queue.try_pop() == "player-2");
    CHECK(queue.try_pop() == "normal");
    CHECK(queue.try_pop() == "background");
    CHECK(!queue.try_pop());

    CHECK(queue.try_push("old", EventPriority::normal) == QueuePushResult::accepted);
    CHECK(queue.try_push("stop", EventPriority::halt) == QueuePushResult::accepted);
    const auto halted_health = queue.health();
    CHECK(halted_health.halted);
    CHECK(halted_health.discarded_on_halt == 1);
    CHECK(halted_health.size == 1);
    CHECK(queue.try_push("late", EventPriority::player) == QueuePushResult::halted);
    CHECK(queue.try_pop() == "stop");
    CHECK(!queue.try_pop());
    CHECK(queue.health().rejected_after_halt == 1);

    check_throws<std::invalid_argument>([] {
        synth::core::BoundedPriorityEventQueue<int> invalid{2, 2, 1};
    });
}

void test_priority_queue_thread_safety() {
    synth::core::BoundedPriorityEventQueue<int> queue{102, 1, 1};
    std::vector<std::thread> producers;
    for (int producer = 0; producer < 4; ++producer) {
        producers.emplace_back([&queue, producer] {
            for (int item = 0; item < 25; ++item) {
                const auto result = queue.try_push(producer * 25 + item, EventPriority::normal);
                if (result != QueuePushResult::accepted) {
                    throw std::runtime_error{"unexpected queue saturation"};
                }
            }
        });
    }
    for (auto& producer : producers) {
        producer.join();
    }
    CHECK(queue.health().size == 100);
    std::size_t popped{};
    while (queue.try_pop()) {
        ++popped;
    }
    CHECK(popped == 100);
}

void test_fake_runtime_flat_and_vr_pose_freshness() {
    using namespace synth::core;
    using synth::runtime::FakeFalloutRuntime;

    const auto now = SnapshotClock::now();
    FakeFalloutRuntime flat{RuntimeVariant::flat};
    flat.set_player_pose(pose({1.0, 2.0, 3.0}));
    flat.set_actors({ActorSnapshot{0x42, "Nick", {4.0, 5.0, 6.0}}});
    const auto flat_snapshot = flat.capture_snapshot(now);
    CHECK(flat_snapshot->game() == Game::fallout4);
    CHECK(flat_snapshot->variant() == RuntimeVariant::flat);
    CHECK(flat_snapshot->effective_listener_pose(now)->position() == (Vec3{1.0, 2.0, 3.0}));
    CHECK(flat_snapshot->hmd_pose_capability(now) == PoseCapability::unavailable);
    check_throws<std::logic_error>([&] { flat.set_hmd_pose(pose(), now, 10ms); });

    FakeFalloutRuntime vr{RuntimeVariant::vr};
    vr.set_player_pose(pose({100.0, 100.0, 100.0}));
    vr.set_hmd_pose(pose({7.0, 8.0, 9.0}), now, 50ms);
    const auto fresh = vr.capture_snapshot(now + 25ms);
    CHECK(fresh->hmd_pose_capability(now + 25ms) == PoseCapability::fresh);
    CHECK(fresh->effective_listener_pose(now + 25ms)->position() == (Vec3{7.0, 8.0, 9.0}));
    CHECK(fresh->hmd_pose()->frame() == 0);
    CHECK(fresh->hmd_pose_capability(now + 51ms) == PoseCapability::stale);
    CHECK(fresh->effective_listener_pose(now + 51ms) == nullptr);

    vr.clear_hmd_pose();
    const auto missing = vr.capture_snapshot(now + 60ms);
    CHECK(missing->hmd_pose_capability(now + 60ms) == PoseCapability::unavailable);
    CHECK(missing->effective_listener_pose(now + 60ms) == nullptr);
    CHECK(vr.capabilities().size() == 2);
}

void test_game_thread_dispatcher() {
    using synth::runtime::DispatchResult;
    using synth::runtime::FakeFalloutRuntime;
    using synth::runtime::GameThreadDispatcher;

    FakeFalloutRuntime runtime{RuntimeVariant::flat};
    GameThreadDispatcher dispatcher{runtime, 2};
    const auto generation = runtime.generation();

    std::thread producer{[&] {
        CHECK(dispatcher.try_enqueue(generation, [](synth::runtime::IFalloutRuntime& target) {
                  target.present_notification("worker command");
              }) == DispatchResult::accepted);
    }};
    producer.join();
    CHECK(dispatcher.drain() == 1);
    CHECK(runtime.notifications() == std::vector<std::string>{"worker command"});

    CHECK(dispatcher.try_enqueue(generation, [](synth::runtime::IFalloutRuntime& target) {
              target.present_notification("stale");
          }) == DispatchResult::accepted);
    const auto next_generation = runtime.advance_generation();
    CHECK(next_generation != generation);
    CHECK(dispatcher.drain() == 0);
    CHECK(dispatcher.health().stale == 1);
    CHECK(runtime.notifications().size() == 1);

    CHECK(dispatcher.try_enqueue(next_generation, [](auto&) {}) == DispatchResult::accepted);
    CHECK(dispatcher.try_enqueue(next_generation, [](auto&) {}) == DispatchResult::accepted);
    CHECK(dispatcher.try_enqueue(next_generation, [](auto&) {}) == DispatchResult::saturated);
    CHECK(dispatcher.health().saturated == 1);
    CHECK(dispatcher.drain() == 2);

    CHECK(dispatcher.try_enqueue(next_generation, [](auto&) {}) == DispatchResult::accepted);
    dispatcher.discard_pending();
    CHECK(dispatcher.health().pending == 0);
    CHECK(dispatcher.health().discarded == 1);

    bool runtime_asserted = false;
    bool dispatcher_asserted = false;
    std::thread wrong_thread{[&] {
        try {
            runtime.present_notification("wrong");
        } catch (const std::logic_error&) {
            runtime_asserted = true;
        }
        try {
            (void)dispatcher.drain();
        } catch (const std::logic_error&) {
            dispatcher_asserted = true;
        }
    }};
    wrong_thread.join();
    CHECK(runtime_asserted);
    CHECK(dispatcher_asserted);

    dispatcher.stop_accepting();
    CHECK(dispatcher.try_enqueue(next_generation, [](auto&) {}) == DispatchResult::stopped);
    CHECK(!dispatcher.health().accepting);
}

// Synthetic archive bytes exercise the parser without distributing any game audio.
void test_voice_archive_bounds_and_cancellation() {
    using namespace synth::voice;
    const auto root = std::filesystem::temp_directory_path() /
        ("synth-voice-unit-" + std::to_string(SnapshotClock::now().time_since_epoch().count()));
    CHECK(std::filesystem::create_directory(root));
    struct Cleanup {
        std::filesystem::path root;
        ~Cleanup() { std::error_code ignored; std::filesystem::remove_all(root, ignored); }
    } cleanup{root};
    const std::string name = "sound/voice/Fallout4.esm/NPCMPaladinDanse/test.fuz";
    const auto archive = root / "Fallout4 - Voices.ba2";
    const auto write_archive = [&](std::uint64_t offset, std::uint32_t version = 1) {
        std::ofstream output{archive, std::ios::binary | std::ios::trunc};
        const auto number = [&](std::uint64_t value, std::size_t size) {
            for (std::size_t i = 0; i < size; ++i) output.put(static_cast<char>((value >> (8 * i)) & 255));
        };
        output.write("BTDX", 4); number(version, 4); output.write("GNRL", 4);
        number(1, 4); number(60 + 80'000, 8);
        number(0, 8); number(0, 8); number(offset, 8);
        number(0, 4); number(80'000, 4); number(0, 4);
        output << std::string(80'000, 'x');
        number(name.size(), 2); output << name;
    };
    write_archive(60);
    SampleIndex index;
    index.scan(root, {"Fallout4.esm"}, [] { return false; });
    CHECK(index.samples().size() == 1);
    CHECK(SampleIndex::read(index.samples().at("npcmpaladindanse")).size() == 80'000);
    index.scan(root, {"Other.esp"}, [] { return false; });
    CHECK(index.samples().empty());
    bool cancelled{};
    try { index.scan(root, {"Fallout4.esm"}, [] { return true; }); }
    catch (const std::runtime_error&) { cancelled = true; }
    CHECK(cancelled);
    write_archive(std::numeric_limits<std::uint64_t>::max());
    index.scan(root, {"Fallout4.esm"}, [] { return false; });
    CHECK(index.samples().empty());
    write_archive(60, 99);
    index.scan(root, {"Fallout4.esm"}, [] { return false; });
    CHECK(index.unsupported_archives() == 1);
    CHECK(index.samples().empty());
    write_archive(60);
    const auto loose = root / "Sound/Voice/Fallout4.esm/NPCMPaladinDanse/override.fuz";
    std::filesystem::create_directories(loose.parent_path());
    { std::ofstream output{loose, std::ios::binary}; output << std::string(60'000, 'y'); }
    index.scan(root, {"Fallout4.esm"}, [] { return false; });
    CHECK(index.samples().at("npcmpaladindanse").loose);
    CHECK(SampleIndex::read(index.samples().at("npcmpaladindanse")).front() == 'y');
    const auto rejected_file = root / "rejected.txt";
    { std::ofstream output{rejected_file}; output << "# Reject the bad loose sample only\nSound\\Voice\\Fallout4.esm\\NPCMPaladinDanse\\override.fuz\n"; }
    const auto rejected = SampleIndex::read_rejected_sources(rejected_file);
    index.scan(root, {"Fallout4.esm"}, [] { return false; }, rejected);
    CHECK(index.samples().size() == 1);
    CHECK(!index.samples().at("npcmpaladindanse").loose);
    CHECK(SampleIndex::read(index.samples().at("npcmpaladindanse")).front() == 'x');
    auto all_rejected = rejected;
    all_rejected.push_back(lower(name));
    index.scan(root, {"Fallout4.esm"}, [] { return false; }, all_rejected);
    CHECK(index.samples().empty());
    CHECK(SampleIndex::read_rejected_sources(root / "missing.txt").empty());
    { std::ofstream output{rejected_file}; output << "sound/voice/../npc/test.fuz\n"; }
    bool rejected_unsafe{};
    try { (void)SampleIndex::read_rejected_sources(rejected_file); }
    catch (const std::runtime_error&) { rejected_unsafe = true; }
    CHECK(rejected_unsafe);
    { std::ofstream output{rejected_file}; output << std::string(65'537, 'x'); }
    bool rejected_oversized{};
    try { (void)SampleIndex::read_rejected_sources(rejected_file); }
    catch (const std::runtime_error&) { rejected_oversized = true; }
    CHECK(rejected_oversized);
    CHECK(!safe_component("../outside"));
    CHECK(!safe_component(std::string(129, 'a')));
}

}  // namespace

// Sampled residency: baseline on arm, unavailable never ends a line, absence then the same line is new.
void test_dialogue_residency_tracker() {
    using synth::core::DialogueLine;
    synth::core::DialogueResidencyTracker tracker;
    const DialogueLine line{{0x2F1E, "Fallout4.esm", "save-001", "Piper"}, 0xF1A2B, "Fallout4.esm", "Get it while it's hot."};
    auto other = line;
    other.speaker = {0x2F1F, "Fallout4.esm", "save-001", "Piper"}; // Same display name, distinct identity.
    CHECK(!tracker.present(0, line));
    tracker.arm(1);
    CHECK(!tracker.present(1, line)); // Already resident when armed: a delayed first sample claims nothing.
    CHECK(!tracker.present(1, line));
    CHECK(tracker.present(1, other));
    CHECK(!tracker.present(1, other)); // Unavailable samples are simply not reported to the tracker.
    tracker.absent(1);
    CHECK(tracker.present(1, other));
    tracker.absent(2);                 // A stale owner cannot invent an absence.
    CHECK(!tracker.present(1, other));
    CHECK(tracker.present(1, line));
    tracker.arm(2);                    // Load/session replacement re-baselines.
    CHECK(!tracker.present(1, other) && !tracker.present(2, line));
    tracker.absent(2);
    CHECK(tracker.present(2, line));
    auto renamed = line;
    renamed.speaker.display_name = "Piper Wright"; // A name change mid-line is the same residency.
    CHECK(!tracker.present(2, renamed));
    tracker.excluded(2);               // A positively observed player line ends NPC residency...
    CHECK(tracker.present(2, line));   // ...so identical NPC speech after it is a new observation.
    tracker.excluded(1);               // A stale owner cannot invent a transition.
    CHECK(!tracker.present(2, line));
    auto invalid = line;
    invalid.text = std::string{"bad"} + char{0x0A} + "control";
    CHECK(!invalid.valid() && !tracker.present(2, invalid));
    tracker.invalidate();
    CHECK(!tracker.present(2, other));
}

void test_smart_wait_notice_and_byte_limit() {
    using namespace synth;
    using client::PrivateNarrator;

    // Underlying 500-byte validation and single-line normalization remain exact.
    static_assert(PrivateNarrator::smart_wait_bytes == 500);
    CHECK(!PrivateNarrator::smart_wait_line(""));
    CHECK(!PrivateNarrator::smart_wait_line("  \t\r\n "));
    CHECK(PrivateNarrator::smart_wait_line("  watch\tthe\nroad  ") == std::optional<std::string>{"watch the road"});
    CHECK(PrivateNarrator::smart_wait_line(std::string(500, 'a')) == std::optional<std::string>(std::string(500, 'a')));
    CHECK(!PrivateNarrator::smart_wait_line(std::string(501, 'a')));
    CHECK(!PrivateNarrator::smart_wait_line(std::string{"bad"} + char{0x07} + "line"));
    CHECK(!PrivateNarrator::smart_wait_line(std::string{"bad"} + char{0x7F} + "line"));
    CHECK(!PrivateNarrator::smart_wait_line("bad\xC2\x80line"));

    class SmartWaitTransport final : public client::IHttpTransport {
    public:
        client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
            const auto event = json::parse(request.body);
            const auto type = protocol_native::text(event, "type");
            const auto id = protocol_native::text(event, "request_id");
            const auto turn = protocol_native::text(event, "turn_id");
            const auto generation = json::write(protocol_native::required(event, "generation"));
            const auto seq = json::write(protocol_native::required(event, "context_sequence"));
            const auto line = [&](std::string_view kind, std::string_view suffix, std::string_view payload) {
                return std::string{R"({"schema":"synth.response.line.v2","protocol_version":2,"type":")"} +
                    std::string{kind} + R"(","line_id":")" + id + ":" + std::string{suffix} + R"(","request_id":")" +
                    id + R"(","turn_id":")" + turn + R"(","generation":)" + generation +
                    R"(,"game":"fo4","runtime_variant":"flat","payload":)" + std::string{payload} +
                    R"(,"context_sequence":)" + seq + "}\n";
            };
            std::string wire = line("response_start", "start", R"({"server_version":"0.1.0"})");
            if (type == "init") {
                wire += line("status", "status", R"({"code":"init_accepted","private_narrator":true})");
            } else if (type == "context") {
                wire += line("status", "status", R"({"code":"context_accepted"})");
            } else if (type == "narrator_command") {
                wire += line("narrator_state", "state",
                    R"({"state_id":12,"selected":{"definition_id":"nd-0123456789abcdef0123456789abcdef","revision_id":4,"display_name":"Mercer"},)"
                    R"("definitions":[{"definition_id":"nd-0123456789abcdef0123456789abcdef","revision_id":4,"display_name":"Mercer"}],)"
                    R"("transcript":[],"triggers":["smart_wait"]})");
            }
            wire += line("response_end", "end", R"({"status":"complete"})");
            return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(wire)}};
        }
        void cancel_all() noexcept override {}
    };

    SmartWaitTransport wire;
    client::SessionOptions options{};
    options.runtime_session_id = "smart-wait-notice-test";
    options.runtime_variant = "flat";
    options.client_version = "test";
    options.runtime_version = "1.11.240";
    options.capabilities = {"narrator.private.v1", "narrator.triggers.v1", "narrator.smart_wait.v1",
                            "context.saved_anchor", "dialogue.turn_ownership"};
    options.protocol_version = 2;
    client::SynthClient synth_client{wire, std::move(options)};
    CHECK(synth_client.initialize(1, false).status == client::RequestStatus::complete);
    CHECK(synth_client.private_narrator_ready());

    tasks::TaskLanes lanes{{tasks::LaneConfig{"network", 4, 1, 3}}, 1};
    std::atomic_bool terminal{};
    client::ConversationHolds holds;
    client::DialogueRequests requests{{synth_client, lanes, terminal, holds,
        [](const auto&, const auto&, core::CancellationToken, const auto&) { return client::RequestOutcome{}; },
        [](const auto&, const auto&, const auto&) {}, [](const auto&) { return false; }, [](std::string) {},
        [](const client::RequestOutcome&) {}}};
    core::CancellationSource session{core::RuntimeGeneration::initial()};
    const protocol_native::Identity player{"0x00000014", "Fallout4.esm", "save:smart-wait", "Player", ""};
    std::vector<std::string> notices;
    PrivateNarrator narrator{{synth_client, lanes, requests, terminal, session.token(),
        [&](const auto&, core::CancellationToken cancellation) {
            auto out = synth_client.publish_context(0, "save:smart-wait", player, std::nullopt, {}, {}, std::nullopt, {}, {}, {});
            out.context_binding.cancellation = std::move(cancellation);
            return out;
        },
        [](const auto&, const auto&, const auto&, const auto&, auto) {},
        [](std::uint64_t, const auto&) {},
        [&](std::string message) { notices.push_back(std::move(message)); },
        30'000,
        {}}};
    const auto snapshot = std::make_shared<const core::RuntimeSnapshot>(core::Game::fallout4, core::RuntimeVariant::flat,
        session.token().generation(), 1, core::SnapshotClock::now(), pose(),
        std::nullopt, std::nullopt, std::nullopt,
        core::ActorSnapshot{0x14, "Player", {}, "Fallout4.esm", "save:smart-wait"},
        std::vector<core::ActorSnapshot>{});
    CHECK(narrator.refresh(snapshot));
    lanes.shutdown(tasks::ShutdownMode::drain);
    CHECK(narrator.view().loaded);

    const std::string expected_notice = "SYNTH Smart Wait: describe the wait in one short line";
    for (const std::string& rejected : {std::string{"   "}, std::string(501, 'x'), std::string{"bad\x01text"}}) {
        notices.clear();
        CHECK(!narrator.hold_wait(rejected));
        CHECK(!narrator.wait_held());
        CHECK(notices.size() == 1);
        CHECK(notices.front() == expected_notice);
        CHECK(notices.front().find("500 bytes") == std::string::npos);
    }

    notices.clear();
    CHECK(narrator.hold_wait(std::string(500, 'y')));
    CHECK(narrator.wait_held());
    CHECK(notices.size() == 1);
    CHECK(notices.front().find("SYNTH Smart Wait ready:") == 0);
}

void test_object_npc_parse_and_privacy() {
    using synth::client::ObjectNpcs;
    namespace core = synth::core;
    namespace client = synth::client;
    namespace json = synth::json;
    namespace protocol_native = synth::protocol_native;
    namespace tasks = synth::tasks;

    // 1. Validate direct native Item NPC UI command builder (no `/npc make` chat parser).
    const auto plain = ObjectNpcs::menu_command("Skully", "A grinning skull", false, "");
    CHECK(plain && !plain->malformed && plain->name == "Skully" && plain->bio == "A grinning skull" &&
          !plain->is_private && plain->voice_id.empty());

    const auto priv_only = ObjectNpcs::menu_command("Quiet Skull", "Only I hear you", true, "");
    CHECK(priv_only && !priv_only->malformed && priv_only->name == "Quiet Skull" &&
          priv_only->bio == "Only I hear you" && priv_only->is_private && priv_only->voice_id.empty());

    const auto voice_only = ObjectNpcs::menu_command("Boston Skull", "", false, "maleboston");
    CHECK(voice_only && !voice_only->malformed && voice_only->name == "Boston Skull" &&
          voice_only->bio.empty() && !voice_only->is_private && voice_only->voice_id == "maleboston");

    const auto both_ci = ObjectNpcs::menu_command("Rusty Tin", "Secret tin", true, "FemaleRough");
    CHECK(both_ci && !both_ci->malformed && both_ci->name == "Rusty Tin" &&
          both_ci->bio == "Secret tin" && both_ci->is_private && both_ci->voice_id == "FemaleRough");

    CHECK(!ObjectNpcs::menu_command("", "bio only", true, "").has_value());
    CHECK(!ObjectNpcs::menu_command("   ", "", false, "").has_value());
    CHECK(!ObjectNpcs::menu_command("Skully", "", false, "bad..id").has_value());
    CHECK(!ObjectNpcs::menu_command("Skully", "", false, "bad/voice").has_value());

    // 2. End-to-end ObjectNpcs registration + list hydration + aimed/locate/is_private_actor.
    class ObjectNpcWireStub final : public client::IHttpTransport {
    public:
        std::vector<std::string> requests;
        client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
            requests.push_back(request.body);
            const auto event = json::parse(request.body);
            const auto type = protocol_native::text(event, "type");
            const auto req_id = protocol_native::text(event, "request_id");
            const auto turn_id = protocol_native::text(event, "turn_id");
            const auto gen = protocol_native::integer(event, "generation");
            auto line = [&](std::string ltype, std::string lid, json::Value payload) {
                return json::write(json::Value{protocol_native::object({
                    {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                    {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                    {"request_id", req_id}, {"turn_id", turn_id}, {"generation", gen},
                    {"game", "fo4"}, {"runtime_variant", "flat"}, {"context_sequence", std::uint64_t{0}},
                    {"payload", std::move(payload)}})}) + "\n";
            };
            std::string body = line("response_start", req_id + ":start",
                json::Value{protocol_native::object({{"server_version", "0.1.0"}})});
            if (type == "init") {
                body += line("status", req_id + ":status",
                    json::Value{protocol_native::object({{"code", "init_accepted"}, {"object_npcs", true}})});
            } else if (type == "npc_add") {
                const auto& payload = protocol_native::required(event, "payload");
                const auto action = protocol_native::text(payload, "action");
                if (action == "register") {
                    const auto* priv = payload.find("private");
                    const bool is_priv = priv && priv->is_bool() && priv->as_bool();
                    auto detail = protocol_native::object({
                        {"character_id", std::uint64_t{701}},
                        {"name", protocol_native::text(protocol_native::required(payload, "actor"), "display_name")},
                        {"binding", protocol_native::required(payload, "binding")},
                    });
                    if (is_priv) detail.emplace_back("private", json::Value{true});
                    body += line("status", req_id + ":status:1",
                        json::Value{protocol_native::object({{"code", "object_npc_registered"}, {"detail", json::write(json::Value{std::move(detail)})}})});
                } else {
                    const std::string d1 = R"({"binding":{"ref_plugin":"Fallout4.esm","ref_id":"0x0001F2A3","base_plugin":"Fallout4.esm","base_id":"0x00059B02"},"name":"Public Skull"})";
                    const std::string d2 = R"({"binding":{"ref_plugin":"Fallout4.esm","ref_id":"0x0001F2A4","base_plugin":"Fallout4.esm","base_id":"0x00059B02"},"name":"Secret Skull","private":true})";
                    body += line("status", req_id + ":status:1",
                        json::Value{protocol_native::object({{"code", "object_npc_listed"}, {"detail", d1}})});
                    body += line("status", req_id + ":status:2",
                        json::Value{protocol_native::object({{"code", "object_npc_listed"}, {"detail", d2}})});
                }
            }
            body += line("response_end", req_id + ":end", json::Value{protocol_native::object({{"status", "complete"}})});
            return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
        }
        void cancel_all() noexcept override {}
    };

    ObjectNpcWireStub wire;
    client::SessionOptions options;
    options.runtime_session_id = "session:flat:obj-test";
    options.runtime_variant = "flat";
    options.client_version = "0.1.0";
    options.runtime_version = "1.11.240";
    options.capabilities = {"dialogue.text", "npc.object.v1"};
    options.protocol_version = 2;
    client::SynthClient synth_client{wire, std::move(options)};
    CHECK(synth_client.initialize(1, false).status == client::RequestStatus::complete);
    CHECK(synth_client.object_npcs_ready());

    tasks::TaskLanes lanes{{tasks::LaneConfig{"network", 4, 1, 3}}, 1};
    std::atomic_bool terminal{};
    core::CancellationSource session{core::RuntimeGeneration::initial()};
    std::vector<std::string> notices;
    ObjectNpcs object_npcs{{synth_client, lanes, terminal, session.token(),
        [&](std::string msg) { notices.push_back(std::move(msg)); }}};

    // Pump list to hydrate both public and private entries.
    object_npcs.pump("save:obj-test");
    lanes.shutdown(tasks::ShutdownMode::drain);

    const protocol_native::Identity pub_actor{"0x0001F2A3", "Fallout4.esm", "save:obj-test", "Public Skull"};
    const protocol_native::Identity priv_actor{"0x0001F2A4", "Fallout4.esm", "save:obj-test", "Secret Skull"};
    CHECK(!object_npcs.is_private_actor(pub_actor));
    CHECK(object_npcs.is_private_actor(priv_actor));
}

void test_object_npc_store_and_cosave() {
    using namespace synth::core;

    // 1. Deterministic encode/decode round-trip with and without moved 0xFF FormID.
    const ObjectNpcBinding b1{"Fallout4.esm", 0x0001F2A3U, "Fallout4.esm", 0x00059B02U};
    const ObjectNpcBinding b2{"MyMod.esp", 0x00000801U, "Fallout4.esm", 0x00059B02U};
    const std::vector<ObjectNpcRecord> input{
        {b1, 0xFF001234U, "Skully"},
        {b2, std::nullopt, "Desk Fan"},
    };
    const auto encoded = encode_object_npc_records(input);
    CHECK(encoded.has_value());
    const auto decoded = decode_object_npc_records(*encoded);
    CHECK(decoded.has_value() && *decoded == input);

    // 2. Reject malformed payloads: truncated, trailing byte, bad flags, non-0xFF moved, duplicate bindings, >32 entries.
    {
        auto truncated = *encoded;
        truncated.pop_back();
        CHECK(!decode_object_npc_records(truncated).has_value());

        auto trailing = *encoded;
        trailing.push_back(0x00);
        CHECK(!decode_object_npc_records(trailing).has_value());

        std::vector<ObjectNpcRecord> bad_moved{{b1, 0x00012345U, "Skully"}};
        CHECK(!encode_object_npc_records(bad_moved).has_value());

        std::vector<ObjectNpcRecord> duplicate{{b1, 0xFF001234U, "Skully"}, {b1, 0xFF005678U, "Skully"}};
        CHECK(!encode_object_npc_records(duplicate).has_value());

        std::vector<ObjectNpcRecord> too_many;
        for (std::uint32_t i = 1; i <= maximum_object_npc_records + 1; ++i)
            too_many.push_back({{"Fallout4.esm", i, "Fallout4.esm", 0x00059B02U}, std::nullopt, "Item"});
        CHECK(!encode_object_npc_records(too_many).has_value());
    }

    // 3. Store enforces 32-entry bound and upsert/set_moved semantics.
    ObjectNpcStore store;
    for (std::uint32_t i = 1; i <= maximum_object_npc_records; ++i)
        CHECK(store.upsert({{"Fallout4.esm", i, "Fallout4.esm", 0x00059B02U}, std::nullopt, "Item"}));
    CHECK(store.size() == maximum_object_npc_records);
    CHECK(!store.upsert({{"Fallout4.esm", 999U, "Fallout4.esm", 0x00059B02U}, std::nullopt, "Overflow"}));
    CHECK(store.set_moved({"Fallout4.esm", 1U, "Fallout4.esm", 0x00059B02U}, 0xFF00ABCDU, "Skully"));
    CHECK(store.moved_for({"Fallout4.esm", 1U, "Fallout4.esm", 0x00059B02U}) == 0xFF00ABCDU);
    CHECK(store.set_moved({"Fallout4.esm", 1U, "Fallout4.esm", 0x00059B02U}, std::nullopt));
    CHECK(!store.moved_for({"Fallout4.esm", 1U, "Fallout4.esm", 0x00059B02U}).has_value());

    // 4. Co-save write_object_npcs / read_object_npcs round-trip and legacy save without ONPC.
    struct FakeSerialization final {
        struct Entry {
            std::uint32_t type{}, version{};
            std::vector<std::uint8_t> data;
        };
        mutable std::vector<Entry> records;
        mutable std::size_t cursor{};
        mutable std::size_t current{};
        bool WriteRecord(std::uint32_t type, std::uint32_t version, const void* buf, std::uint32_t len) const {
            const auto* bytes = static_cast<const std::uint8_t*>(buf);
            records.push_back({type, version, std::vector<std::uint8_t>(bytes, bytes + len)});
            return true;
        }
        bool GetNextRecordInfo(std::uint32_t& type, std::uint32_t& version, std::uint32_t& len) const {
            if (cursor >= records.size()) return false;
            current = cursor++;
            type = records[current].type;
            version = records[current].version;
            len = static_cast<std::uint32_t>(records[current].data.size());
            return true;
        }
        std::uint32_t ReadRecordData(void* buf, std::uint32_t len) const {
            const auto& data = records[current].data;
            const auto n = std::min<std::size_t>(len, data.size());
            std::copy_n(data.begin(), n, static_cast<std::uint8_t*>(buf));
            return static_cast<std::uint32_t>(n);
        }
    };

    ObjectNpcStore saved_store;
    saved_store.restore(input);
    FakeSerialization cosave;
    CHECK(write_object_npcs(cosave, saved_store));
    CHECK(cosave.records.size() == 1 && cosave.records[0].type == object_npc_record_type &&
          cosave.records[0].version == object_npc_record_version);

    ObjectNpcStore loaded_store;
    std::uint32_t type{}, version{}, len{};
    CHECK(cosave.GetNextRecordInfo(type, version, len));
    CHECK(read_object_npcs(cosave, version, len, loaded_store));
    CHECK(loaded_store.records() == input);

    // Wrong version is refused without clobbering existing store.
    CHECK(!read_object_npcs(cosave, object_npc_record_version + 1, len, loaded_store));

    // Legacy save (SCTX only, no ONPC) clears store cleanly and leaves it empty.
    SaveContextStore save_ctx{RuntimeVariant::flat};
    PlaythroughUuid seed{};
    seed[0] = 0x42;
    CHECK(save_ctx.start_new_game([&] { return seed; }).resolution == IdentityResolution::new_game);
    FakeSerialization legacy_cosave;
    CHECK(write_saved_context(legacy_cosave, save_ctx));
    loaded_store.clear();
    save_ctx.begin_load();
    read_saved_context(legacy_cosave, save_ctx,
        [&](const FakeSerialization& src, std::uint32_t rtype, std::uint32_t rver, std::uint32_t rlen) {
            if (rtype == object_npc_record_type) (void)read_object_npcs(src, rver, rlen, loaded_store);
        });
    CHECK(loaded_store.size() == 0);
}

void test_object_npc_travel_drop_and_settings_refresh() {
    using namespace synth;
    using namespace synth::client;

    // 1. WakeTopic::object_npc_settings parse and WakeSignal counter.
    {
        const auto wake = transport::parse_notify_frame(
            R"({"schema":"synth.notify.hint.v1","type":"wake","topic":"object_npc.settings_changed"})");
        CHECK(wake.has_value() && wake->kind == transport::HintKind::wake &&
              wake->topic == transport::WakeTopic::object_npc_settings);
        transport::WakeSignal signal;
        CHECK(signal.object_npc_settings_refresh_requests() == 0);
        signal.request_object_npc_settings_refresh();
        CHECK(signal.object_npc_settings_refresh_requests() == 1);
    }

    // 2. Wire stub supporting dynamic settings updates across list refreshes.
    class TravelWireStub final : public client::IHttpTransport {
    public:
        std::atomic_bool skully_private{false};
        std::atomic_bool skully_talk_while_carried{true};
        std::atomic_bool include_desk_fan{false};
        std::atomic_int list_calls{0};

        client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
            const auto event = json::parse(request.body);
            const auto type = protocol_native::text(event, "type");
            const auto req_id = protocol_native::text(event, "request_id");
            const auto turn_id = protocol_native::text(event, "turn_id");
            const auto gen = protocol_native::integer(event, "generation");
            auto line = [&](std::string ltype, std::string lid, json::Value payload) {
                return json::write(json::Value{protocol_native::object({
                    {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                    {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                    {"request_id", req_id}, {"turn_id", turn_id}, {"generation", gen},
                    {"game", "fo4"}, {"runtime_variant", "flat"}, {"context_sequence", std::uint64_t{0}},
                    {"payload", std::move(payload)}})}) + "\n";
            };
            std::string body = line("response_start", req_id + ":start",
                json::Value{protocol_native::object({{"server_version", "0.1.0"}})});
            if (type == "init") {
                body += line("status", req_id + ":status",
                    json::Value{protocol_native::object({{"code", "init_accepted"}, {"object_npcs", true}})});
            } else if (type == "npc_add") {
                const auto& payload = protocol_native::required(event, "payload");
                const auto action = protocol_native::text(payload, "action");
                if (action == "register") {
                    auto detail = protocol_native::object({
                        {"character_id", std::uint64_t{701}},
                        {"name", protocol_native::text(protocol_native::required(payload, "actor"), "display_name")},
                        {"binding", protocol_native::required(payload, "binding")},
                    });
                    body += line("status", req_id + ":status:1",
                        json::Value{protocol_native::object({{"code", "object_npc_registered"},
                            {"detail", json::write(json::Value{std::move(detail)})}})});
                } else {
                    ++list_calls;
                    auto skully = protocol_native::object({
                        {"binding", json::parse(R"({"ref_plugin":"Fallout4.esm","ref_id":"0x0001F2A3","base_plugin":"Fallout4.esm","base_id":"0x00059B02"})")},
                        {"name", "Skully"},
                    });
                    if (skully_private.load()) skully.emplace_back("private", json::Value{true});
                    if (!skully_talk_while_carried.load()) skully.emplace_back("talk_while_carried", json::Value{false});
                    body += line("status", req_id + ":status:1",
                        json::Value{protocol_native::object({{"code", "object_npc_listed"},
                            {"detail", json::write(json::Value{std::move(skully)})}})});
                    if (include_desk_fan.load()) {
                        const std::string fan = R"({"binding":{"ref_plugin":"Fallout4.esm","ref_id":"0x0001F2A4","base_plugin":"Fallout4.esm","base_id":"0x0001F905"},"name":"Desk Fan"})";
                        body += line("status", req_id + ":status:2",
                            json::Value{protocol_native::object({{"code", "object_npc_listed"}, {"detail", fan}})});
                    }
                }
            }
            body += line("response_end", req_id + ":end", json::Value{protocol_native::object({{"status", "complete"}})});
            return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
        }
        void cancel_all() noexcept override {}
    };

    const std::vector<core::LoadedPlugin> plugins{{"Fallout4.esm", false, 0, 0, 0, "00"}};
    const auto make_snapshot = [&](std::vector<core::InventoryItemSnapshot> inventory,
                                   std::vector<core::NearbyItemSnapshot> nearby,
                                   std::string nearby_obs = {}) {
        core::ActorSnapshot player{0x00000014U, "Player", {10.0, 20.0, 30.0}, "Fallout4.esm", "save:travel-test"};
        if (!inventory.empty()) player = player.with_inventory(std::move(inventory), "complete");
        return std::make_shared<const core::RuntimeSnapshot>(
            core::Game::fallout4, RuntimeVariant::flat, RuntimeGeneration::initial(), 1, SnapshotClock::now(),
            pose({10.0, 20.0, 30.0}), std::nullopt, std::nullopt, std::nullopt, std::move(player),
            std::vector<core::ActorSnapshot>{}, 100, std::nullopt, plugins,
            std::vector<core::QuestSnapshot>{}, std::move(nearby),
            std::vector<core::PointOfInterestSnapshot>{}, std::string{}, std::move(nearby_obs));
    };

    const auto make_world_item = [](std::uint32_t ref_id, std::optional<std::string> ref_plugin,
                                    std::uint32_t base_id, std::string name, double distance,
                                    bool looking_at, std::uint32_t count = 1, Vec3 pos = {100.0, 200.0, 30.0}) {
        core::NearbyItemSnapshot item;
        item.reference_id = ref_id;
        item.base_form_id = base_id;
        item.cell_form_id = 0x00000D74U;
        item.reference_origin_plugin = std::move(ref_plugin);
        item.base_origin_plugin = "Fallout4.esm";
        item.cell_origin_plugin = "Fallout4.esm";
        item.display_name = std::move(name);
        item.position = pos;
        item.distance = distance;
        item.weight = 1.0;
        item.count = count;
        item.form_type = 32;
        item.value = 5;
        item.looking_at = looking_at;
        return item;
    };

    const auto make_inv_item = [](std::uint32_t base_id, std::string name, std::uint32_t count = 1) {
        core::InventoryItemSnapshot item;
        item.form_id = base_id;
        item.origin_plugin = "Fallout4.esm";
        item.display_name = std::move(name);
        item.count = count;
        item.value = 5;
        item.weight = 1.0;
        item.form_type = 32;
        return item;
    };

    TravelWireStub wire;
    client::SessionOptions options;
    options.runtime_session_id = "session:flat:travel-test";
    options.runtime_variant = "flat";
    options.client_version = "0.1.0";
    options.runtime_version = "1.11.240";
    options.capabilities = {"dialogue.text", "npc.object.v1"};
    options.protocol_version = 2;
    client::SynthClient synth_client{wire, std::move(options)};
    CHECK(synth_client.initialize(1, false).status == client::RequestStatus::complete);

    tasks::TaskLanes lanes{{tasks::LaneConfig{"network", 8, 1, 3}}, 1};
    std::atomic_bool terminal{};
    core::CancellationSource session{RuntimeGeneration::initial()};
    core::ObjectNpcStore store;
    std::vector<std::string> notices;
    std::vector<std::pair<std::uint32_t, std::string>> created_calls;
    ObjectNpcs object_npcs{{synth_client, lanes, terminal, session.token(),
        [&](std::string msg) { notices.push_back(std::move(msg)); },
        &store,
        [&](std::uint32_t ref_id, const std::string& name, std::string*) { created_calls.emplace_back(ref_id, name); }}};

    const auto wait_idle = [&] {
        std::atomic_bool done{};
        CHECK(lanes.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{5}, session.token(),
            [&](const core::CancellationToken&) { done.store(true, std::memory_order_release); }) ==
            tasks::SubmitResult::accepted);
        for (int i = 0; i < 400 && !done.load(std::memory_order_acquire); ++i)
            std::this_thread::sleep_for(5ms);
        CHECK(done.load(std::memory_order_acquire));
    };

    // 3. Registration invokes creation hook on pump() and stores record.
    const auto initial_world = make_snapshot({}, {
        make_world_item(0x0001F2A3U, "Fallout4.esm", 0x00059B02U, "Skull", 85.0, true)});
    const auto cmd = ObjectNpcs::menu_command("Skully", "A talkative skull", false, "");
    CHECK(cmd && !cmd->malformed);
    object_npcs.make(initial_world, *cmd, {});
    wait_idle();
    object_npcs.pump("save:travel-test");
    wait_idle();
    CHECK(created_calls.size() == 1 && created_calls[0].first == 0x0001F2A3U && created_calls[0].second == "Skully");
    CHECK(store.size() == 1);

    const context::ActorIdentity skully_identity{
        context::FormIdentity{0x0001F2A3U, "Fallout4.esm"},
        context::PlaythroughIdentity{"save:travel-test"}};

    // 4. Carried base+name match (count == 1) alongside ordinary un-renamed item of same base.
    //    aimed() stays empty for carried items (never hijacking human NPC targeting); carried() returns the item.
    {
        const auto snap = make_snapshot({
            make_inv_item(0x00059B02U, "Skull", 1),
            make_inv_item(0x00059B02U, "Skully", 1),
        }, {});
        CHECK(!object_npcs.aimed(*snap).has_value());
        bool is_priv = true;
        const auto target = object_npcs.carried(*snap, &is_priv);
        CHECK(target.has_value() && !is_priv);
        CHECK(target->identity().form().form_id() == 0x0001F2A3U);
        CHECK(target->identity().form().plugin() == "Fallout4.esm");
        CHECK(target->name() == "Skully");
        CHECK(target->distance() == 0.0);
        const auto located = object_npcs.locate(*snap, skully_identity, &is_priv);
        CHECK(located.has_value() && located->identity().form().form_id() == 0x0001F2A3U);
    }

    // 5. Carried count != 1 refused, and duplicate carried count == 1 entries refused.
    {
        const auto stacked = make_snapshot({make_inv_item(0x00059B02U, "Skully", 2)}, {});
        CHECK(!object_npcs.carried(*stacked).has_value());
        CHECK(!object_npcs.locate(*stacked, skully_identity).has_value());

        const auto dup = make_snapshot({
            make_inv_item(0x00059B02U, "Skully", 1),
            make_inv_item(0x00059B02U, "Skully", 1),
        }, {});
        CHECK(!object_npcs.carried(*dup).has_value());
        CHECK(!object_npcs.locate(*dup, skully_identity).has_value());
    }

    // 6. Live settings refresh (talk_while_carried=false, private=true) hides carried item immediately.
    const int calls_before = wire.list_calls.load();
    wire.skully_private.store(true);
    wire.skully_talk_while_carried.store(false);
    object_npcs.request_refresh();
    object_npcs.pump("save:travel-test");
    wait_idle();
    CHECK(wire.list_calls.load() == calls_before + 1);
    CHECK(object_npcs.is_private_actor({"0x0001F2A3", "Fallout4.esm", "save:travel-test", "Skully", ""}));
    {
        const auto carried = make_snapshot({make_inv_item(0x00059B02U, "Skully", 1)}, {});
        CHECK(!object_npcs.carried(*carried).has_value());
        CHECK(!object_npcs.locate(*carried, skully_identity).has_value());
    }

    // 7. Dropped to 0xFF world ref: succeeds even when passed a stale cached actor_events snapshot still holding
    //    the prior original ref 0x0001F2A3, allowed even with talk_while_carried=false, preserves original server
    //    identity, persists moved in ONPC store, and rejects recycled 0xFF FormID with mismatched display_name!
    const protocol_native::NarratorObjectRef skully_binding{"Fallout4.esm", "0x0001F2A3", "Fallout4.esm", "0x00059B02"};
    const auto stale_cached_snap = make_snapshot(
        {},
        {make_world_item(0x0001F2A3U, "Fallout4.esm", 0x00059B02U, "Skully", 90.0, false)},
        "cached");
    const auto empty_snap = make_snapshot({}, {});
    CHECK(object_npcs.on_dropped(0x00059B02U, plugins, {{0xFF001234U, 0x00059B02U, "Skully"}}, stale_cached_snap.get()));
    CHECK(object_npcs.moved_for(skully_binding) == 0xFF001234U);
    CHECK(store.moved_for({"Fallout4.esm", 0x0001F2A3U, "Fallout4.esm", 0x00059B02U}) == 0xFF001234U);

    {
        const auto dropped_snap = make_snapshot({}, {
            make_world_item(0xFF001234U, std::nullopt, 0x00059B02U, "Skully", 90.0, true, 1, {44.0, 55.0, 66.0})});
        bool is_priv = false;
        const auto target = object_npcs.aimed(*dropped_snap, &is_priv);
        CHECK(target.has_value() && is_priv);
        // Server identity MUST remain the original binding (0x0001F2A3), NEVER the moved 0xFF001234!
        CHECK(target->identity().form().form_id() == 0x0001F2A3U);
        CHECK(target->identity().form().plugin() == "Fallout4.esm");
        CHECK(target->distance() == 90.0);
        CHECK(target->position().x == 44.0 && target->position().y == 55.0 && target->position().z == 66.0);

        const auto located = object_npcs.locate(*dropped_snap, skully_identity, &is_priv);
        CHECK(located.has_value() && is_priv && located->identity().form().form_id() == 0x0001F2A3U);

        // Recycled 0xFF FormID carrying a different display name is refused!
        const auto recycled_snap = make_snapshot({}, {
            make_world_item(0xFF001234U, std::nullopt, 0x00059B02U, "Ordinary Skull", 90.0, true, 1)});
        CHECK(!object_npcs.aimed(*recycled_snap).has_value());
        CHECK(!object_npcs.locate(*recycled_snap, skully_identity).has_value());
    }

    // 8. Refresh preserves moved 0xFF and aimed world item takes priority over carried item.
    wire.skully_talk_while_carried.store(true);
    wire.include_desk_fan.store(true);
    object_npcs.request_refresh();
    object_npcs.pump("save:travel-test");
    wait_idle();
    CHECK(object_npcs.moved_for(skully_binding) == 0xFF001234U);
    {
        const auto both_snap = make_snapshot(
            {make_inv_item(0x00059B02U, "Skully", 1)},
            {make_world_item(0x0001F2A4U, "Fallout4.esm", 0x0001F905U, "Desk Fan", 80.0, true)});
        const auto target = object_npcs.aimed(*both_snap);
        CHECK(target.has_value() && target->identity().form().form_id() == 0x0001F2A4U && target->name() == "Desk Fan");
    }

    // 9. Dropping back onto the original reference clears moved in both memory and store.
    CHECK(object_npcs.on_dropped(0x00059B02U, plugins, {{0x0001F2A3U, 0x00059B02U, "Skully"}}, empty_snap.get()));
    CHECK(!object_npcs.moved_for(skully_binding).has_value());
    CHECK(!store.moved_for({"Fallout4.esm", 0x0001F2A3U, "Fallout4.esm", 0x00059B02U}).has_value());

    lanes.shutdown(tasks::ShutdownMode::drain);
}


void test_voice_types_reporting() {
    using namespace synth::voice;
    using namespace synth;

    SampleIndex::Samples samples;
    samples.emplace("npcmpiper", Sample{"npcmpiper", "sound/voice/fallout4.esm/npcmpiper/a.fuz", {}, 0, 0, 80'000, false, true});
    samples.emplace("npcmpaladindanse", Sample{"npcmpaladindanse", "sound/voice/fallout4.esm/npcmpaladindanse/a.fuz", {}, 0, 0, 80'000, false, true});
    samples.emplace("../unsafe", Sample{"../unsafe", "bad", {}, 0, 0, 80'000, false, true});

    const auto ids = collect_voice_ids(samples);
    CHECK(ids.size() == 2);
    CHECK(ids[0] == "npcmpaladindanse");
    CHECK(ids[1] == "npcmpiper");

    // Request encoding for initial (final=false) and completion (final=true, unavailable=N).
    const auto initial_body = json::parse(encode_voice_types_request(ids, false));
    CHECK(initial_body.is_object());
    CHECK(initial_body.find("type") && initial_body.find("type")->as_string() == "tts.voice_types");
    CHECK(initial_body.find("voice_types") && initial_body.find("voice_types")->as_array().size() == 2);
    CHECK(initial_body.find("voice_ids") && initial_body.find("voice_ids")->as_array().size() == 2);
    CHECK(initial_body.find("final") && !initial_body.find("final")->as_bool());
    CHECK(initial_body.find("unavailable") == nullptr);

    const auto final_body = json::parse(encode_voice_types_request(ids, true, 3));
    CHECK(final_body.find("final") && final_body.find("final")->as_bool());
    CHECK(final_body.find("unavailable") && final_body.find("unavailable")->as_uint64() == 3);

    const auto voice_types_only = json::parse(encode_voice_types_request(ids, true, 0, VoiceTypesWireStyle::voice_types));
    CHECK(voice_types_only.find("type") == nullptr);
    CHECK(voice_types_only.find("voice_ids") == nullptr);
    CHECK(voice_types_only.find("voice_types") && voice_types_only.find("voice_types")->as_array().size() == 2);
    CHECK(voice_types_only.find("final") && voice_types_only.find("final")->as_bool());
    CHECK(voice_types_only.find("unavailable") && voice_types_only.find("unavailable")->as_uint64() == 0);

    // Missing list parsing: normalizes case and rejects malformed/non-array bodies cleanly.
    const auto parsed_missing = parse_missing_voice_types(R"({"type":"tts.voice_types","missing":["NPCMPiper","../bad",123]})");
    CHECK(parsed_missing.has_value() && parsed_missing->size() == 1 && parsed_missing->contains("npcmpiper"));
    CHECK(!parse_missing_voice_types("not json").has_value());
    CHECK(!parse_missing_voice_types(R"({"missing":"not-an-array"})").has_value());

    struct RecordingTransport final : client::IHttpTransport {
        std::vector<client::HttpRequest> seen;
        std::function<client::HttpResult(const client::HttpRequest&)> handler;
        client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
            seen.push_back(request);
            return handler(request);
        }
        void cancel_all() noexcept override {}
    };

    const auto never_cancelled = [] { return false; };

    // Supported server: initial final=false returns missing subset, skips ready voices, final=true on clean finish.
    {
        RecordingTransport transport;
        transport.handler = [](const client::HttpRequest& req) -> client::HttpResult {
            CHECK(req.method == client::HttpMethod::post);
            CHECK(req.target == "/api/v1/tts/voice-types");
            CHECK(req.content_type == "application/json");
            const auto doc = json::parse(req.body);
            const bool is_final = doc.find("final") && doc.find("final")->as_bool();
            return {client::TransportFailure::none, {200, "application/json",
                is_final ? R"({"type":"tts.voice_types","voice_types":2,"missing":[]})"
                         : R"({"type":"tts.voice_types","voice_types":2,"missing":["npcmpiper"]})"}};
        };
        const auto init = post_voice_types(transport, ids, false, 0, never_cancelled);
        CHECK(init.supported && init.style == VoiceTypesWireStyle::combined);
        CHECK(init.missing.has_value() && init.missing->size() == 1 && init.missing->contains("npcmpiper"));
        CHECK(voice_sync_action(true, "npcmpaladindanse", init) == VoiceSyncAction::skip_ready);
        CHECK(voice_sync_action(true, "npcmpiper", init) == VoiceSyncAction::import_direct);
        CHECK(voice_sync_action(false, "npcmpaladindanse", init) == VoiceSyncAction::probe_then_import);
        CHECK(should_finalize_voice_types(true, init, 0, false));
        CHECK(!should_finalize_voice_types(true, init, 1, false));
        CHECK(!should_finalize_voice_types(true, init, 0, true));
        CHECK(!should_finalize_voice_types(false, init, 0, false));
        const auto done = post_voice_types(transport, ids, true, 0, never_cancelled, init.style);
        CHECK(done.supported && transport.seen.size() == 2);
        const auto second = json::parse(transport.seen[1].body);
        CHECK(second.find("final") && second.find("final")->as_bool());
        CHECK(second.find("unavailable") && second.find("unavailable")->as_uint64() == 0);
    }

    // Strict server rejecting extra keys (400 on combined, 200 on voice_types-only): degrades cleanly and remembers style.
    {
        RecordingTransport transport;
        transport.handler = [](const client::HttpRequest& req) -> client::HttpResult {
            const auto doc = json::parse(req.body);
            if (doc.find("voice_ids") != nullptr) {
                return {client::TransportFailure::none, {400, "application/json", R"({"error":"unknown key"})"}};
            }
            return {client::TransportFailure::none, {200, "application/json", R"({"missing":["npcmpiper"]})"}};
        };
        const auto init = post_voice_types(transport, ids, false, 0, never_cancelled);
        CHECK(init.supported && init.style == VoiceTypesWireStyle::voice_types);
        CHECK(transport.seen.size() == 2);
        const auto done = post_voice_types(transport, ids, true, 0, never_cancelled, init.style);
        CHECK(done.supported && transport.seen.size() == 3);
    }

    // Older server (404): zero retries, falls back cleanly to /vsx.php probe+import, never finalizes.
    {
        RecordingTransport transport;
        transport.handler = [](const client::HttpRequest&) -> client::HttpResult {
            return {client::TransportFailure::none, {404, "application/json", R"({"error":"Route not found"})"}};
        };
        const auto init = post_voice_types(transport, ids, false, 0, never_cancelled);
        CHECK(!init.supported && !init.missing.has_value());
        CHECK(transport.seen.size() == 1);
        CHECK(voice_sync_action(true, "npcmpiper", init) == VoiceSyncAction::probe_then_import);
        CHECK(!should_finalize_voice_types(true, init, 0, false));
    }

    // Unavailable / transport failure or pre-cancelled: zero exceptions, falls back cleanly.
    {
        RecordingTransport transport;
        transport.handler = [](const client::HttpRequest&) -> client::HttpResult {
            return {client::TransportFailure::server_unavailable, {}};
        };
        const auto init = post_voice_types(transport, ids, false, 0, never_cancelled);
        CHECK(!init.supported && transport.seen.size() == 1);
        const auto cancelled_init = post_voice_types(transport, ids, false, 0, [] { return true; });
        CHECK(!cancelled_init.supported && transport.seen.size() == 1);
    }
}


void test_musician_performance_probe_and_runtime_seams() {
    using namespace synth::fallout::music;

    const auto baseline_safe = []() {
        return SafetyInput{
            .non_player = true,
            .loaded_3d = true,
            .not_deleted = true,
            .not_disabled = true,
            .same_cell = true,
            .actor_alive = true,
            .player_alive = true,
            .actor_not_bleeding_out = true,
            .player_not_bleeding_out = true,
            .actor_not_in_combat = true,
            .player_not_in_combat = true,
            .non_hostile = true,
            .weapon_sheathed = true,
            .not_swimming = true,
            .not_sprinting = true,
            .not_knocked_down = true,
            .not_staggered = true,
            .not_in_kill_move = true,
            .not_in_power_armor = true,
            .life_state_alive = true,
            .normal_posture = true,
            .occupying_ordinary_furniture = false,
            .occupying_stage_furniture = false,
        };
    };

    // Baseline safe ordinary NPC resolves to "other".
    CHECK(is_physically_safe(baseline_safe()));
    CHECK(classify_performer(baseline_safe(), {}) == PerformerRole::other);
    CHECK(performer_role_wire(PerformerRole::other) == std::optional<std::string>{"other"});
    CHECK(performer_role_wire(PerformerRole::musician) == std::optional<std::string>{"musician"});
    CHECK(!performer_role_wire(PerformerRole::none).has_value());

    // Every single hard physical safety gate failure yields PerformerRole::none.
    for (int gate = 0; gate < 21; ++gate) {
        auto unsafe = baseline_safe();
        if (gate == 0) unsafe.non_player = false;
        if (gate == 1) unsafe.loaded_3d = false;
        if (gate == 2) unsafe.not_deleted = false;
        if (gate == 3) unsafe.not_disabled = false;
        if (gate == 4) unsafe.same_cell = false;
        if (gate == 5) unsafe.actor_alive = false;
        if (gate == 6) unsafe.player_alive = false;
        if (gate == 7) unsafe.actor_not_bleeding_out = false;
        if (gate == 8) unsafe.player_not_bleeding_out = false;
        if (gate == 9) unsafe.actor_not_in_combat = false;
        if (gate == 10) unsafe.player_not_in_combat = false;
        if (gate == 11) unsafe.non_hostile = false;
        if (gate == 12) unsafe.weapon_sheathed = false;
        if (gate == 13) unsafe.not_swimming = false;
        if (gate == 14) unsafe.not_sprinting = false;
        if (gate == 15) unsafe.not_knocked_down = false;
        if (gate == 16) unsafe.not_staggered = false;
        if (gate == 17) unsafe.not_in_kill_move = false;
        if (gate == 18) unsafe.not_in_power_armor = false;
        if (gate == 19) unsafe.life_state_alive = false;
        if (gate == 20) unsafe.normal_posture = false;
        CHECK(!is_physically_safe(unsafe));
        CHECK(classify_performer(unsafe, {true, true}) == PerformerRole::none);
    }

    // Ordinary furniture fails safety, while Option B Flat stage/mic furniture grants both posture exemption and musician role.
    {
        auto ordinary_seat = baseline_safe();
        ordinary_seat.occupying_ordinary_furniture = true;
        CHECK(!is_physically_safe(ordinary_seat));
        CHECK(classify_performer(ordinary_seat, {true, true}) == PerformerRole::none);

        auto stage_mic = baseline_safe();
        stage_mic.normal_posture = false;
        stage_mic.occupying_stage_furniture = true;
        CHECK(is_physically_safe(stage_mic));
        CHECK(classify_performer(stage_mic, {}) == PerformerRole::musician);

        // Combat still overrides even stage furniture.
        stage_mic.actor_not_in_combat = false;
        CHECK(!is_physically_safe(stage_mic));
        CHECK(classify_performer(stage_mic, {}) == PerformerRole::none);
    }

    // Layer 3a: class / faction / keyword editor-ID matching (positive, mod-compat, and false-positive rejection).
    for (const std::string_view token : {
             "SynthMusicianClass", "ThirdRailSingerFaction", "CommonwealthVocalist",
             "WastelandSongwriter", "StagePerformerKW",
             // Internal mod-compat token coverage only.
             "ModBardClass", "NPC_Bard_Faction"}) {
        CHECK(is_class_faction_keyword_musician(token));
    }
    for (const std::string_view non_match : {
             "", "SettlerClass", "MinutemenFaction", "BombardierClass", "StarboardGuard", "Halberdier"}) {
        CHECK(!is_class_faction_keyword_musician(non_match));
    }
    CHECK(classify_performer(baseline_safe(), {.class_faction_keyword_match = true}) == PerformerRole::musician);

    // Layer 3b: carried Fallout 4 musical instruments (positive + all explicit junk/weapon exclusions + keyword override).
    for (const auto& [ed, name] : std::vector<std::pair<std::string_view, std::string_view>>{
             {"MiscHarmonica", "Harmonica"},
             {"ModAcousticGuitar", "Acoustic Guitar"},
             {"WEAP_Guitar", "Guitar"},
             {"MiscBanjo", "Banjo"},
             {"MiscViolin", "Violin"},
             {"MiscFiddle", "Fiddle"},
             {"MiscTrumpet", "Trumpet"},
             {"MiscSaxophone", "Saxophone"},
             {"MiscFlute", "Flute"},
             {"MiscAccordion", "Accordion"},
             {"MiscUkulele", "Ukulele"},
             {"MiscMandolin", "Mandolin"},
             {"CustomMusicalInstrument", "Musical Instrument"},
             {"Instrument_Music_01", "Wasteland Horn"}}) {
        CHECK(is_musical_instrument_item(ed, name));
    }
    for (const auto& [ed, name] : std::vector<std::pair<std::string_view, std::string_view>>{
             {"JunkMicroscope", "Microscope"},
             {"MedicalInstrumentTray", "Medical Instrument"},
             {"SurgicalInstrument01", "Surgical Cutter"},
             {"MiscEarExaminer", "Ear Examiner"},
             {"ModDrumMagazine", "Drum Magazine"},
             {"KeyDrumlinDiner", "Drumlin Diner Key"},
             {"SubmachineGunDrum", "Submachine Gun"},
             {"ToyGuitar01", "Toy Guitar"},
             {"BrokenHarmonica01", "Broken Harmonica"}}) {
        CHECK(!is_musical_instrument_item(ed, name));
    }
    // Explicit music keyword overrides junk/broken naming.
    const std::array<std::string_view, 1> music_kw{"SynthInstrument"};
    CHECK(is_musical_instrument_item("BrokenHarmonica01", "Broken Harmonica", music_kw));
    const std::array<std::string_view, 1> music_kw2{"MusicInstrument"};
    CHECK(is_musical_instrument_item("ToyGuitar01", "Toy Guitar", music_kw2));
    CHECK(classify_performer(baseline_safe(), {.carried_instrument_match = true}) == PerformerRole::musician);

    // Layer 3c: Flat stage / microphone / instrument furniture matching.
    for (const auto& [ed, name] : std::vector<std::pair<std::string_view, std::string_view>>{
             {"ThirdRailMicStand", "Microphone Stand"},
             {"Furn_Mic_Stand", "Mic Stand"},
             {"SingingStageMarker", "Stage"},
             {"GuitarStoolFurn", "Guitar Stool"},
             {"PianoBenchFurn", "Piano"},
             {"Jukebox_Stage_01", "Jukebox"},
             {"ThirdRailPerformerSpot", "Third Rail"}}) {
        CHECK(is_stage_furniture(ed, name));
    }
    for (const auto& [ed, name] : std::vector<std::pair<std::string_view, std::string_view>>{
             {"ChairWood01", "Wooden Chair"},
             {"BedMattress01", "Mattress"},
             {"SurgicalInstrumentTable", "Surgical Table"},
             {"MedicalScanner", "Medical Pod"}}) {
        CHECK(!is_stage_furniture(ed, name));
    }

    // Continuous live playback safety check.
    const ContinueSafetyInput cont_ok{true, true, true, true, true, true, true, true, true, true, true, true, true, true, true};
    CHECK(can_continue_performance(cont_ok));
    for (int fail_case = 0; fail_case < 15; ++fail_case) {
        auto bad = cont_ok;
        if (fail_case == 0) bad.non_player = false;
        if (fail_case == 1) bad.loaded_3d = false;
        if (fail_case == 2) bad.not_deleted = false;
        if (fail_case == 3) bad.not_disabled = false;
        if (fail_case == 4) bad.same_cell = false;
        if (fail_case == 5) bad.actor_alive = false;
        if (fail_case == 6) bad.player_alive = false;
        if (fail_case == 7) bad.actor_not_bleeding_out = false;
        if (fail_case == 8) bad.player_not_bleeding_out = false;
        if (fail_case == 9) bad.actor_not_in_combat = false;
        if (fail_case == 10) bad.player_not_in_combat = false;
        if (fail_case == 11) bad.non_hostile = false;
        if (fail_case == 12) bad.weapon_sheathed = false;
        if (fail_case == 13) bad.not_in_power_armor = false;
        if (fail_case == 14) bad.not_knocked_down = false;
        CHECK(!can_continue_performance(bad));
    }

    // FakeFalloutRuntime seam checks (both flat and VR).
    for (const auto variant : {RuntimeVariant::flat, RuntimeVariant::vr}) {
        synth::runtime::FakeFalloutRuntime rt{variant};
        CHECK(!rt.probe_performer_role(0x0001A4D7).has_value());
        CHECK(rt.can_continue_performance(0x0001A4D7));
        rt.set_performer_role(0x0001A4D7, "musician");
        CHECK(rt.probe_performer_role(0x0001A4D7) == std::optional<std::string>{"musician"});
        rt.set_can_continue_performance(0x0001A4D7, false);
        CHECK(!rt.can_continue_performance(0x0001A4D7));
        CHECK(!rt.music_ducked());
        rt.duck_music(true);
        CHECK(rt.music_ducked());
        rt.restore_music_safely();
        CHECK(!rt.music_ducked());
    }
}


void test_music_performance_client_round_trip_and_timeout_protection() {
    using namespace synth;
    // PR #476 pending song timeout protection helper.
    CHECK(client::SynthClient::effective_turn_timeout_ms(30'000U, false) == 30'000U);
    CHECK(client::SynthClient::effective_turn_timeout_ms(30'000U, true) == 180'000U);
    CHECK(client::SynthClient::effective_turn_timeout_ms(240'000U, true) == 240'000U);

    struct MusicTransport final : client::IHttpTransport {
        std::vector<client::HttpRequest> requests;
        client::HttpResult send(const client::HttpRequest& req, const client::Cancelled& cancelled) override {
            if (cancelled && cancelled()) return {client::TransportFailure::cancelled, {}};
            requests.push_back(req);
            const auto ev = json::parse(req.body);
            const auto type = protocol_native::text(ev, "type");
            const auto req_id = protocol_native::text(ev, "request_id");
            const auto turn_id = protocol_native::text(ev, "turn_id");
            const auto gen = protocol_native::integer(ev, "generation");
            const auto seq = protocol_native::integer(ev, "context_sequence");
            const auto variant = protocol_native::text(ev, "runtime_variant");
            const auto make = [&](std::string ltype, std::string lid, json::Value payload) {
                return json::write(json::Value{protocol_native::object({
                    {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                    {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                    {"request_id", req_id}, {"turn_id", turn_id}, {"generation", gen},
                    {"game", "fo4"}, {"runtime_variant", variant}, {"context_sequence", seq},
                    {"payload", std::move(payload)}})}) + "\n";
            };
            std::string body = make("response_start", req_id + ":start",
                json::Value{protocol_native::object({{"server_version", "0.1.0"}, {"music_performance", true}})});
            if (type == "init") {
                body += make("status", req_id + ":status",
                    json::Value{protocol_native::object({{"code", "init_accepted"}, {"music_performance", true}})});
            } else if (type == "context") {
                body += make("status", req_id + ":status",
                    json::Value{protocol_native::object({{"code", "context_accepted"}})});
            } else {
                const auto speaker = protocol_native::object({
                    {"form_id", "0x0001A4D7"}, {"origin_plugin", "Fallout4.esm"},
                    {"playthrough_id", "save:music"}, {"display_name", "Magnolia"}});
                const std::string sha(64, 'c');
                const auto speech = protocol_native::object({
                    {"schema", "synth.speech.v1"}, {"utterance_id", req_id + ":song"},
                    {"cache_key", "0123456789abcdef0123456789abcdef"}, {"status", "ready"},
                    {"deadline_ms", std::uint64_t{120000}},
                    {"media", json::Value{protocol_native::object({
                        {"schema", "synth.media.v1"}, {"media_id", "media/" + sha},
                        {"content_type", "audio/wav"}, {"sha256", sha}, {"size", std::uint64_t{4400}}})}}});
                body += make("dialogue", req_id + ":d1", json::Value{protocol_native::object({
                    {"speaker", json::Value{speaker}}, {"text", "Let me tune up."}, {"music_song_intro", true}})});
                body += make("dialogue", req_id + ":d2", json::Value{protocol_native::object({
                    {"speaker", json::Value{speaker}}, {"text", "Goodneighbor rain..."},
                    {"speech", json::Value{speech}}, {"music_song", true}})});
            }
            body += make("response_end", req_id + ":end",
                json::Value{protocol_native::object({{"status", "complete"}})});
            return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
        }
        void cancel_all() noexcept override {}
    };

    for (const auto& [variant, ver] : std::vector<std::pair<std::string, std::string>>{{"flat", "1.11.240"}, {"vr", "1.2.72"}}) {
        MusicTransport transport;
        client::SynthClient sc{transport, {
            .runtime_session_id = "session:" + variant + ":music-e2e",
            .runtime_variant = variant,
            .client_version = "0.1.0",
            .runtime_version = ver,
            .capabilities = {"dialogue.text", "dialogue.audio", "dialogue.turn_ownership",
                             "dialogue.rechat.ownership", "music.performance.v1"},
            .request_timeout_ms = 30'000,
            .protocol_version = 2,
        }};
        const auto gen = RuntimeGeneration::initial();
        CHECK(sc.initialize(gen.value(), "en-US").status == client::RequestStatus::complete);
        CHECK(sc.uses_music_performance_contract());
        CHECK(sc.music_performance_acknowledged());

        const protocol_native::Identity player{"0x00000014", "Fallout4.esm", "save:music", "Sole Survivor"};
        const protocol_native::Identity npc{"0x0001A4D7", "Fallout4.esm", "save:music", "Magnolia"};
        const auto ctx = sc.publish_context(1, "save:music", player, npc, {npc}, {}, std::nullopt, {}, {}, {});
        CHECK(ctx.status == client::RequestStatus::complete);

        protocol_native::ControlSelection sel;
        sel.performer_role = "musician";
        bool saw_intro{}, saw_song{};
        const auto text_out = sc.send_text("Play a song.", [&](const protocol_native::Line& line) {
            if (const auto* d = std::get_if<protocol_native::Dialogue>(&line.payload)) {
                if (d->music_song_intro) saw_intro = true;
                if (d->music_song) saw_song = true;
            }
        }, ctx.context_binding, sel);
        CHECK(text_out.status == client::RequestStatus::complete && saw_intro && saw_song);
        CHECK(transport.requests.back().timeout_ms >= 180'000U);
        CHECK(protocol_native::text(protocol_native::required(json::parse(transport.requests.back().body), "payload"), "performer_role") == "musician");

        const protocol_native::Media wav{"media/" + std::string(64, 'a'), "audio/wav", std::string(64, 'a'), 44};
        CHECK(sc.send_audio(wav, {}, ctx.context_binding, {}, {}, "other").status == client::RequestStatus::complete);
        CHECK(transport.requests.back().timeout_ms >= 180'000U);
        CHECK(protocol_native::text(protocol_native::required(json::parse(transport.requests.back().body), "payload"), "performer_role") == "other");

        CHECK(sc.trigger("bored", npc, {}, std::nullopt, std::nullopt, ctx.context_binding,
            std::nullopt, std::nullopt, std::nullopt, std::nullopt, {}, "musician").status == client::RequestStatus::complete);
        CHECK(protocol_native::text(protocol_native::required(json::parse(transport.requests.back().body), "payload"), "performer_role") == "musician");

        CHECK(sc.trigger("rechat", npc, {}, std::nullopt, std::nullopt, ctx.context_binding,
            std::nullopt, std::nullopt, std::nullopt, protocol_native::RechatParent{"req-prev-1", "line-1"}, {}, "other").status == client::RequestStatus::complete);
        CHECK(protocol_native::text(protocol_native::required(json::parse(transport.requests.back().body), "payload"), "performer_role") == "other");

        // Explicit cancel still aborts immediately despite extended timeout protection.
        core::CancellationSource cancel_src{gen};
        cancel_src.cancel();
        auto cancelled_binding = ctx.context_binding;
        cancelled_binding.cancellation = cancel_src.token();
        CHECK(sc.send_text("Cancelled line", {}, cancelled_binding, sel).status == client::RequestStatus::cancelled);
    }
}


void test_object_npc_all_kinds_presence_lifecycle_and_cancel() {
    using namespace synth;
    using synth::client::ObjectNpcs;

    // 1. ONPC store backward compatibility + previous_name encode/decode/remove.
    {
        const core::ObjectNpcBinding b1{"Fallout4.esm", 0x0001F2A3U, "Fallout4.esm", 0x00059B02U};
        const core::ObjectNpcBinding b2{"Fallout4.esm", 0x0001F2A4U, "Fallout4.esm", 0x00059B03U};
        const std::vector<core::ObjectNpcRecord> recs{
            {b1, 0xFF004321U, "Skully", "Desk Fan"},
            {b2, std::nullopt, "Console Nine", ""},
        };
        const auto bytes = core::encode_object_npc_records(recs);
        CHECK(bytes.has_value());
        const auto decoded = core::decode_object_npc_records(*bytes);
        CHECK(decoded.has_value() && decoded->size() == 2);
        CHECK((*decoded)[0].previous_name == "Desk Fan");
        CHECK((*decoded)[0].moved == 0xFF004321U);
        CHECK((*decoded)[1].previous_name.empty());

        core::ObjectNpcStore store;
        store.restore(*decoded);
        CHECK(store.previous_name_for(b1) == "Desk Fan");
        CHECK(!store.previous_name_for(b2).has_value());
        CHECK(store.set_previous_name(b2, "Vault-Tec Terminal"));
        CHECK(store.previous_name_for(b2) == "Vault-Tec Terminal");
        CHECK(store.remove(b1));
        CHECK(store.size() == 1 && !store.previous_name_for(b1).has_value());
    }

    // 2. All Fallout 4 object kinds (terminal, activator/radio, container, furniture, flora, loose item) + 1024u look ray.
    const auto gen = core::RuntimeGeneration::initial();
    const core::WorldPose pose{{0, 0, 0}, core::UnitVector3::from({1, 0, 0}),
                               core::UnitVector3::from({0, 0, 1})};
    const std::vector<core::LoadedPlugin> plugins{{"Fallout4.esm", false, 0, 0, 0, "00"}};


    const core::NearbyItemSnapshot fan_item{0x0001F2A3U, 0x00059B02U, 0x00001000U, std::string{"Fallout4.esm"},
        "Fallout4.esm", "Fallout4.esm", "Desk Fan", {180, 0, 0}, 180.0, 2.0, 1, 10, 0x23, false, false, false};
    const core::PointOfInterestSnapshot term_poi{0x0002A001U, 0x0003A001U, 0x00001000U, std::string{"Fallout4.esm"},
        "Fallout4.esm", "Fallout4.esm", "Vault-Tec Terminal", "terminal", {500, 0, 0}, 500.0, false, true};
    const core::PointOfInterestSnapshot radio_poi{0x0002A002U, 0x0003A002U, 0x00001000U, std::string{"Fallout4.esm"},
        "Fallout4.esm", "Fallout4.esm", "Diamond City Radio", "activator", {260, 0, 0}, 260.0, false, false};
    const core::PointOfInterestSnapshot chest_poi{0x0002A003U, 0x0003A003U, 0x00001000U, std::string{"Fallout4.esm"},
        "Fallout4.esm", "Fallout4.esm", "Steamer Trunk", "container", {310, 0, 0}, 310.0, false, false};
    const core::PointOfInterestSnapshot chair_poi{0x0002A004U, 0x0003A004U, 0x00001000U, std::string{"Fallout4.esm"},
        "Fallout4.esm", "Fallout4.esm", "Patio Chair", "furniture", {340, 0, 0}, 340.0, false, false};
    const core::PointOfInterestSnapshot flora_poi{0x0002A005U, 0x0003A005U, 0x00001000U, std::string{"Fallout4.esm"},
        "Fallout4.esm", "Fallout4.esm", "Mutfruit Plant", "flora", {380, 0, 0}, 380.0, false, false};
    const core::PointOfInterestSnapshot door_poi{0x0002A006U, 0x0003A006U, 0x00001000U, std::string{"Fallout4.esm"},
        "Fallout4.esm", "Fallout4.esm", "Vault Door", "door", {120, 0, 0}, 120.0, false, false};

    auto make_snap = [&](std::vector<core::NearbyItemSnapshot> items,
                         std::vector<core::PointOfInterestSnapshot> pois,
                         std::vector<core::InventoryItemSnapshot> inv = {}) {
        core::ActorSnapshot pl{0x14, "Sole Survivor", {0, 0, 0}, "Fallout4.esm", "save:obj-all"};
        if (!inv.empty()) pl = pl.with_inventory(std::move(inv), "complete");
        return std::make_shared<const core::RuntimeSnapshot>(
            core::Game::fallout4, core::RuntimeVariant::flat, gen, 1, core::SnapshotClock::now(), pose,
            std::nullopt, std::nullopt, std::nullopt, std::move(pl), std::vector<core::ActorSnapshot>{},
            100, std::nullopt, plugins, std::vector<core::QuestSnapshot>{},
            std::move(items), std::move(pois), std::string{}, std::string{"complete"}, std::string{"complete"});
    };

    // aimed_bound_object finds the 500u terminal via 1024u look ray; door is excluded from candidates.
    const auto all_snap = make_snap({fan_item}, {term_poi, radio_poi, chest_poi, chair_poi, flora_poi, door_poi});
    const auto all_candidates = core::talking_object_candidates(*all_snap);
    CHECK(all_candidates.size() == 6);  // item + terminal + activator + container + furniture + flora (no door)
    const auto ray_hit = core::aimed_bound_object(*all_snap, [](const core::TalkingObjectIdentity& id) {
        return id.ref_id == 0x0002A001U;
    });
    CHECK(ray_hit.has_value() && ray_hit->kind == core::TalkingObjectKind::terminal);

    // 3. Full ObjectNpcs workflow: register terminal + list (public terminal + private radio) -> delete -> refresh_world_names restore.
    struct ObjLifecycleWire final : client::IHttpTransport {
        std::atomic_int list_stage{0};
        client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
            const auto event = json::parse(request.body);
            const auto type = protocol_native::text(event, "type");
            const auto req_id = protocol_native::text(event, "request_id");
            const auto turn_id = protocol_native::text(event, "turn_id");
            const auto g = protocol_native::integer(event, "generation");
            auto mk = [&](std::string ltype, std::string lid, json::Value payload) {
                return json::write(json::Value{protocol_native::object({
                    {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                    {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                    {"request_id", req_id}, {"turn_id", turn_id}, {"generation", g},
                    {"game", "fo4"}, {"runtime_variant", "flat"}, {"context_sequence", std::uint64_t{0}},
                    {"payload", std::move(payload)}})}) + "\n";
            };
            std::string body = mk("response_start", req_id + ":s",
                json::Value{protocol_native::object({{"server_version", "0.1.0"}})});
            if (type == "init") {
                body += mk("status", req_id + ":st",
                    json::Value{protocol_native::object({{"code", "init_accepted"}, {"object_npcs", true}})});
            } else if (type == "npc_add") {
                const auto& payload = protocol_native::required(event, "payload");
                const auto op = protocol_native::text(payload, "action");
                if (op == "register") {
                    const auto actor = protocol_native::required(payload, "actor");
                    const auto binding = protocol_native::required(payload, "binding");
                    const auto d = json::write(json::Value{protocol_native::object({
                        {"character_id", std::uint64_t{801}},
                        {"binding", binding},
                        {"name", protocol_native::text(actor, "display_name")},
                        {"private", false}, {"talk_while_carried", true}})});
                    body += mk("status", req_id + ":reg",
                        json::Value{protocol_native::object({{"code", "object_npc_registered"}, {"detail", d}})});
                } else if (op == "list") {
                    const auto stage = list_stage.load();
                    const auto term_detail = json::write(json::Value{protocol_native::object({
                        {"binding", json::Value{protocol_native::object({
                            {"ref_plugin", "Fallout4.esm"}, {"ref_id", "0x0002A001"},
                            {"base_plugin", "Fallout4.esm"}, {"base_id", "0x0003A001"}})}},
                        {"name", "Console Nine"}, {"private", false}, {"talk_while_carried", true}})});
                    const auto radio_detail = json::write(json::Value{protocol_native::object({
                        {"binding", json::Value{protocol_native::object({
                            {"ref_plugin", "Fallout4.esm"}, {"ref_id", "0x0002A002"},
                            {"base_plugin", "Fallout4.esm"}, {"base_id", "0x0003A002"}})}},
                        {"name", "Secret Radio"}, {"private", true}, {"talk_while_carried", true}})});
                    if (stage == 0) {
                        body += mk("status", req_id + ":l1",
                            json::Value{protocol_native::object({{"code", "object_npc_listed"}, {"detail", term_detail}})});
                        body += mk("status", req_id + ":l2",
                            json::Value{protocol_native::object({{"code", "object_npc_listed"}, {"detail", radio_detail}})});
                    } else if (stage == 1) {
                        // Stage 1: Console Nine deleted on server; only Secret Radio remains.
                        body += mk("status", req_id + ":l2",
                            json::Value{protocol_native::object({{"code", "object_npc_listed"}, {"detail", radio_detail}})});
                    }
                }
            }
            body += mk("response_end", req_id + ":e", json::Value{protocol_native::object({{"status", "complete"}})});
            return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
        }
        void cancel_all() noexcept override {}
    };

    ObjLifecycleWire wire;
    client::SynthClient synth_client{wire, client::SessionOptions{
        .runtime_session_id = "session:obj-all", .runtime_variant = "flat",
        .client_version = "0.1.0", .runtime_version = "1.11.240",
        .capabilities = {"npc.object.v1"}, .protocol_version = 2}};
    CHECK(synth_client.initialize(gen.value(), false).status == client::RequestStatus::complete);
    tasks::TaskLanes lanes{{tasks::LaneConfig{"network", 8, 1, 3}}, 1};
    std::atomic_bool terminal{false};
    core::CancellationSource session{gen};
    core::ObjectNpcStore store;
    std::vector<std::string> notices;
    ObjectNpcs object_npcs{{synth_client, lanes, terminal, session.token(),
        [&](std::string msg) { notices.push_back(std::move(msg)); }, &store}};

    // Before listing, menu_items offers all 6 eligible non-door objects, aimed 500u terminal FIRST!
    const auto menu = object_npcs.menu_items(*all_snap, {});
    CHECK(menu.size() == 6);
    CHECK(menu.front().identity.ref_id == 0x0002A001U && menu.front().kind == core::TalkingObjectKind::terminal);

    // Creation hook captures original display name and persists previous_name into ObjectNpcStore immediately.
    std::uint32_t created_ref{};
    object_npcs.set_created_hook([&](std::uint32_t ref_id, const std::string&, std::string* prev_out) {
        created_ref = ref_id;
        if (prev_out && prev_out->empty()) *prev_out = "Vault-Tec Terminal";
    });
    // Direct Item NPC creation works on the 500u aimed terminal (not rejected as non-item!).
    const auto make_cmd = ObjectNpcs::menu_command("Console Nine", "Helpful vault computer", false, "");
    CHECK(make_cmd && !make_cmd->malformed);
    object_npcs.make(all_snap, *make_cmd, {});
    for (int i = 0; i < 40 && notices.empty(); ++i) std::this_thread::sleep_for(std::chrono::milliseconds{5});
    CHECK(!notices.empty() && notices.back().find("Console Nine") != std::string::npos);
    object_npcs.drain_created();
    CHECK(created_ref == 0x0002A001U);
    CHECK(store.previous_name_for(core::ObjectNpcBinding{"Fallout4.esm", 0x0002A001U, "Fallout4.esm", 0x0003A001U}) ==
          "Vault-Tec Terminal");

    // locate() respects caller-supplied SHOUT/exterior hearing range (> 1024u) and refuses beyond it.
    const core::PointOfInterestSnapshot far_term{0x0002A001U, 0x0003A001U, 0x00001000U, std::string{"Fallout4.esm"},
        "Fallout4.esm", "Fallout4.esm", "Console Nine", "terminal", {1500, 0, 0}, 1500.0, false, false};
    const auto far_snap = make_snap({}, {far_term});
    const context::ActorIdentity term_actor_id{
        context::FormIdentity{0x0002A001U, "Fallout4.esm"}, context::PlaythroughIdentity{"save:obj-all"}};
    CHECK(!object_npcs.locate(*far_snap, term_actor_id, nullptr, core::talking_object_look_ray_range).has_value());
    CHECK(object_npcs.locate(*far_snap, term_actor_id, nullptr, 1750.0).has_value());
    CHECK(!object_npcs.locate(*far_snap, term_actor_id, nullptr, 1400.0).has_value());

    // Pump list stage 0 (Console Nine public + Secret Radio private).
    object_npcs.request_refresh();
    object_npcs.pump("save:obj-all");
    for (int i = 0; i < 60 && object_npcs.around(*all_snap, 1024.0, true).size() < 2; ++i)
        std::this_thread::sleep_for(std::chrono::milliseconds{5});

    const auto all_around = object_npcs.around(*all_snap, 1024.0, true);
    const auto public_around = object_npcs.around(*all_snap, 1024.0, false);
    CHECK(all_around.size() == 2);
    CHECK(public_around.size() == 1 && public_around[0].speaker_form_id == 0x0002A001U);

    // Nearest fallback picks closest world Item NPC (Secret Radio at 260u < Console Nine at 500u) even when not aimed.
    bool nearest_priv{};
    const auto nearest_world = object_npcs.nearest(*all_snap, 1024.0, &nearest_priv);
    CHECK(nearest_world.has_value() && nearest_world->name() == "Secret Radio" && nearest_priv);

    // find_speaker resolves both; public_rechat_speaker admits Console Nine and strictly blocks Secret Radio.
    const protocol_native::Identity term_id{"0x0002A001", "Fallout4.esm", "save:obj-all", "Console Nine", ""};
    const protocol_native::Identity radio_id{"0x0002A002", "Fallout4.esm", "save:obj-all", "Secret Radio", ""};
    const auto found_term = object_npcs.find_speaker(*all_snap, term_id);
    CHECK(found_term.has_value() && found_term->location_form_id == 0x0002A001U && !found_term->carried);
    CHECK(object_npcs.public_rechat_speaker(*all_snap, term_id).has_value());
    CHECK(!object_npcs.public_rechat_speaker(*all_snap, radio_id).has_value());

    // refresh_world_names applies custom names and captures previous_name into store.
    std::vector<std::pair<std::uint32_t, std::string>> applied_names;
    object_npcs.refresh_world_names(*all_snap, [&](std::uint32_t ref_id, std::string_view wanted, std::string* prev_out) {
        if (prev_out && prev_out->empty()) {
            *prev_out = (ref_id == 0x0002A001U) ? "Vault-Tec Terminal" : "Diamond City Radio";
        }
        applied_names.emplace_back(ref_id, std::string{wanted});
        return true;
    });
    CHECK(applied_names.size() == 2);
    const core::ObjectNpcBinding term_store_binding{"Fallout4.esm", 0x0002A001U, "Fallout4.esm", 0x0003A001U};
    CHECK(store.previous_name_for(term_store_binding) == "Vault-Tec Terminal");

    // Stage 1: Console Nine deleted on server -> refresh_world_names restores "Vault-Tec Terminal" & removes from store!
    wire.list_stage.store(1);
    object_npcs.request_refresh();
    object_npcs.pump("save:obj-all");
    for (int i = 0; i < 60 && object_npcs.around(*all_snap, 1024.0, true).size() != 1; ++i)
        std::this_thread::sleep_for(std::chrono::milliseconds{5});
    CHECK(object_npcs.around(*all_snap, 1024.0, true).size() == 1);

    applied_names.clear();
    object_npcs.refresh_world_names(*all_snap, [&](std::uint32_t ref_id, std::string_view wanted, std::string*) {
        applied_names.emplace_back(ref_id, std::string{wanted});
        return true;
    });
    CHECK(std::ranges::any_of(applied_names, [](const auto& pair) {
        return pair.first == 0x0002A001U && pair.second == "Vault-Tec Terminal";
    }));
    CHECK(!store.previous_name_for(term_store_binding).has_value());

    // 4. 120s watch_reply + on_object_changed cancellation (ref match, moved 0xFF match, base match, expiry, line end).
    std::uint32_t hook_cancelled_speaker{};
    object_npcs.set_cancel_reply_hook([&](std::uint32_t spk) { hook_cancelled_speaker = spk; });
    const auto t0 = core::SnapshotClock::now();
    object_npcs.watch_reply(0x0001F2A3U, 0x00059B02U, 0xFF001234U, gen, t0);
    CHECK(object_npcs.has_active_reply_watch());
    // Unrelated ID does not cancel.
    CHECK(!object_npcs.on_object_changed(0x00099999U, 0x00088888U, gen, t0 + std::chrono::seconds{5}).matched);
    CHECK(object_npcs.has_active_reply_watch());
    // Moved 0xFF reference unload cancels within 120s and fires hook.
    const auto cancel_hit = object_npcs.on_object_changed(0xFF001234U, 0U, gen, t0 + std::chrono::seconds{30});
    CHECK(cancel_hit.matched && cancel_hit.speaker_form_id == 0x0001F2A3U && hook_cancelled_speaker == 0x0001F2A3U);
    CHECK(!object_npcs.has_active_reply_watch());

    // Container change of base form cancels too.
    hook_cancelled_speaker = 0;
    object_npcs.watch_reply(0x0001F2A3U, 0x00059B02U, 0U, gen, t0);
    const auto base_hit = object_npcs.on_object_changed(0U, 0x00059B02U, gen, t0 + std::chrono::seconds{119});
    CHECK(base_hit.matched && base_hit.speaker_form_id == 0x0001F2A3U && hook_cancelled_speaker == 0x0001F2A3U);

    // Expired (>= 120s) watch clears silently without cancelling.
    hook_cancelled_speaker = 0;
    object_npcs.watch_reply(0x0001F2A3U, 0x00059B02U, 0U, gen, t0);
    CHECK(!object_npcs.on_object_changed(0x0001F2A3U, 0U, gen, t0 + std::chrono::seconds{120}).matched);
    CHECK(hook_cancelled_speaker == 0 && !object_npcs.has_active_reply_watch());

    // on_line_ended clears active watch cleanly.
    object_npcs.watch_reply(0x0001F2A3U, 0x00059B02U, 0U, gen, t0);
    object_npcs.on_line_ended(0x0001F2A3U);
    CHECK(!object_npcs.has_active_reply_watch());

    lanes.shutdown();
}

void test_a107_5_parity_pack() {
    using namespace synth;
    using namespace std::chrono_literals;

    // 1. External API V1-V4 ABI backward compat + ActorLocks + SceneAdmission speech-lock gate.
    {
        const auto* v1 = SYNTH_GetExternalAPI(SYNTH_EXTERNAL_API_VERSION_1);
        const auto* v2 = SYNTH_GetExternalAPI(SYNTH_EXTERNAL_API_VERSION_2);
        const auto* v3 = SYNTH_GetExternalAPI(SYNTH_EXTERNAL_API_VERSION_3);
        const auto* v4_raw = SYNTH_GetExternalAPI(SYNTH_EXTERNAL_API_VERSION_4);
        CHECK(v1 && v1->version == 1 && v1->size == sizeof(SynthExternalAPIV1));
        CHECK(v2 && v2->version == 2 && v2->size == sizeof(SynthExternalAPIV2));
        CHECK(v3 && v3->version == 3 && v3->size == sizeof(SynthExternalAPIV3));
        CHECK(v4_raw && v4_raw->version == 4 && v4_raw->size == sizeof(SynthExternalAPIV4));
        CHECK(SYNTH_GetExternalAPI(0) == nullptr && SYNTH_GetExternalAPI(6) == nullptr);
        const auto* v4 = reinterpret_cast<const SynthExternalAPIV4*>(v4_raw);
        CHECK(v4->get_epoch == v1->get_epoch && v4->submit == v1->submit);

        auto& locks = client::ActorLocks::get();
        const auto gen10 = core::RuntimeGeneration::from_value(10);
        const auto gen11 = core::RuntimeGeneration::from_value(11);
        locks.open(gen10.value());
        // Rejects 0 and player (0x14).
        CHECK(v4->set_animation_busy(0, 1) == SYNTH_EXTERNAL_INVALID);
        CHECK(v4->set_animation_busy(0x14, 1) == SYNTH_EXTERNAL_INVALID);
        CHECK(v4->set_locked(0, 1) == SYNTH_EXTERNAL_INVALID);
        CHECK(v4->set_locked(0x14, 1) == SYNTH_EXTERNAL_INVALID);
        CHECK(v4->is_animation_busy(0x14) == 0 && v4->is_locked(0x14) == 0);

        CHECK(v4->set_animation_busy(0x0001A4D7U, 1) == SYNTH_EXTERNAL_ACCEPTED);
        CHECK(v4->is_animation_busy(0x0001A4D7U) == 1);
        CHECK(locks.animation_busy_or_contended(0x0001A4D7U, gen10.value()));
        CHECK(v4->set_locked(0x00002F1FU, 1) == SYNTH_EXTERNAL_ACCEPTED);
        CHECK(v4->is_locked(0x00002F1FU) == 1);
        const auto locked_list = locks.speech_locked_actors(gen10.value());
        CHECK(locked_list.size() == 1 && locked_list.front() == 0x00002F1FU);

        // SceneAdmission rejects a speech-locked speaker BEFORE the line starts.
        const auto now = core::SnapshotClock::now();
        core::WorldState world{"Diamond City", "DiamondCityExt", "Commonwealth", "Clear", false, 100};
        world.scene = core::SceneIdentity{0x00000D74U, 0x0000003CU, "Fallout4.esm", "Fallout4.esm"};
        core::ActorSnapshot player{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:lock"};
        core::ActorSnapshot piper{0x2F1F, "Piper", {100, 0, 0}, "Fallout4.esm", "save:lock"};
        core::ActorSnapshot preston{0x1A4D7, "Preston", {120, 0, 0}, "Fallout4.esm", "save:lock"};
        const auto snap = std::make_shared<const core::RuntimeSnapshot>(
            core::Game::fallout4, core::RuntimeVariant::flat, gen10, 1, now, pose(),
            std::nullopt, std::nullopt, std::nullopt, player, std::vector{piper, preston}, 100, world);
        core::CancellationSource sess{gen10};
        presentation::SceneAdmission admission;
        admission.original = snap;
        admission.actors = {
            integration::PromptTarget{sess.token(), piper.form_id(), piper.base_form_id(), piper.origin_plugin(),
                                      piper.base_origin_plugin(), "save:lock", "Piper", false},
            integration::PromptTarget{sess.token(), preston.form_id(), preston.base_form_id(), preston.origin_plugin(),
                                      preston.base_origin_plugin(), "save:lock", "Preston", false},
        };
        admission.speaker_form_id = 0x00002F1FU;
        CHECK(admission.rejection_reason(snap.get(), now) == diagnostics::ConversationStage::presentation_actor_unavailable);
        // Unlocked speaker passes.
        admission.speaker_form_id = 0x0001A4D7U;
        CHECK(!admission.rejection_reason(snap.get(), now).has_value());

        // Generation change clears all locks; teardown open(0) also clears all locks.
        locks.open(gen11.value());
        CHECK(v4->is_animation_busy(0x0001A4D7U) == 0 && v4->is_locked(0x00002F1FU) == 0);
        CHECK(v4->set_locked(0x00002F1FU, 1) == SYNTH_EXTERNAL_ACCEPTED);
        CHECK(v4->set_animation_busy(0x0001A4D7U, 1) == SYNTH_EXTERNAL_ACCEPTED);
        locks.open(0);
        CHECK(!locks.is_speech_locked(0x00002F1FU, gen11.value()) && !locks.is_animation_busy(0x0001A4D7U, gen11.value()));
        locks.open(gen11.value());

        // Capacity bound: 256 per kind, 257th rejected with SYNTH_EXTERNAL_BUSY.
        for (std::uint32_t i = 0; i < 256; ++i) {
            CHECK(v4->set_locked(0x00020000U + i, 1) == SYNTH_EXTERNAL_ACCEPTED);
        }
        CHECK(v4->set_locked(0x00030000U, 1) == SYNTH_EXTERNAL_BUSY);
        locks.clear();
    }

    // 2. Profile Slots removal (#707 client): NativeProfiles rejects slot writes & decodes unslotted model groups.
    {
        client::NativeProfiles models_read{1, 10, 1, {}, {}, 0, false, {}, true};
        const json::Value::Object owner = {
            {"type", "settings.models.v1"}, {"opening", "1"}, {"generation", "10"}, {"request", std::uint64_t{1}}
        };
        const std::string models_reply = R"({
            "type": "settings.models.v1",
            "opening": "1",
            "generation": "10",
            "request": 1,
            "ok": true,
            "edit": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
            "values": {
                "llm": [[1, "Primary LLM"], [2, "Secondary LLM"]],
                "tts": [[3, "Voice TTS"]],
                "stt": [[4, "Speech STT"]],
                "itt": [[5, "Vision ITT"]],
                "modes": [],
                "groups": [
                    {"id": 0, "label": "Global", "enabled": true, "fields": {"speech": 4, "player": 3, "life": 1, "vision": 5}},
                    {"id": 1, "label": "Default", "enabled": true, "fields": {"voice": 3, "primary": 1, "secondary": 0, "tertiary": 0, "fourth": 0, "fallback": 0, "second": 0, "third": 0, "vision": 5}}
                ]
            }
        })";
        const auto decoded = models_read.decode(models_reply, owner);
        CHECK(decoded.find("\"ok\":true") != std::string::npos);

        // Reject legacy "slot" field edit.
        client::NativeProfiles slot_write{1, 10, 2};
        const std::string bad_slot_cmd =
            R"({"type":"settings.profiles.v1","opening":"1","generation":"10","request":2,"models":true,"base":1,"profile":1,"field":"slot","choice":1})";
        CHECK(!slot_write.accept(bad_slot_cmd, &models_read));

        // Accept valid "primary" model edit.
        client::NativeProfiles good_write{1, 10, 2};
        const std::string good_cmd =
            R"({"type":"settings.profiles.v1","opening":"1","generation":"10","request":2,"models":true,"base":1,"profile":1,"field":"primary","choice":2})";
        CHECK(good_write.accept(good_cmd, &models_read));
    }

    // 3. Return Greetings queue, silent player subtitle hold, and 120s LLM reply timeout (#724).
    {
        client::ReturnGreetingQueue queue;
        const auto t0 = core::SnapshotClock::now();
        const auto gen_rg = core::RuntimeGeneration::from_value(5);
        const protocol_native::Identity piper_id{"0x00002F1F", "Fallout4.esm", "save:rg", "Piper"};
        core::ActorSnapshot player{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:rg"};
        core::ActorSnapshot piper{0x2F1F, "Piper", {100, 0, 0}, "Fallout4.esm", "save:rg",
            true, false, false, false, false, 1, {}, {}, {}, false, 100.0, 100.0, {}, std::optional<bool>{false}};
        const core::RuntimeSnapshot snap{core::Game::fallout4, core::RuntimeVariant::flat,
            gen_rg, 1, t0, pose(), std::nullopt, std::nullopt, std::nullopt,
            player, std::vector{piper}};
        const auto key_of = [](const core::ActorSnapshot& a) { return a.origin_plugin() + ":" + std::to_string(a.form_id()); };
        const auto key = key_of(piper);
        CHECK(queue.enqueue(piper_id, key, gen_rg.value(), t0));
        CHECK(queue.size() == 1);
        // Load grace (5s) holds back immediate firing.
        CHECK(!queue.take_ready(snap, t0 + 2s, 1000.0, false, key_of, [](const auto&) { return true; },
                                [](const auto&) { return true; }).has_value());
        // After load grace, LOS failure holds.
        CHECK(!queue.take_ready(snap, t0 + 6s, 1000.0, false, key_of, [](const auto&) { return true; },
                                [](const auto&) { return false; }).has_value());
        CHECK(queue.size() == 1);
        // Bidirectional LOS (player sees NPC even when NPC doesn't see player) delivers!
        const auto ready = queue.take_ready(snap, t0 + 6s, 1000.0, false, key_of, [](const auto&) { return true; },
                                            [](const auto&) { return true; });
        CHECK(ready.has_value() && ready->key == key && ready->attempts == 1);
        CHECK(queue.empty());
        // Dialogue menu clears queue; capacity capped at max_queued (16).
        for (std::uint32_t i = 0; i < 20; ++i) {
            (void)queue.enqueue(piper_id, "Fallout4.esm:" + std::to_string(0x1000U + i), gen_rg.value(), t0);
        }
        CHECK(queue.size() == client::ReturnGreetingQueue::max_queued);
        const auto dropped = queue.clear_for_dialogue_menu();
        CHECK(dropped.size() == client::ReturnGreetingQueue::max_queued && queue.empty());

        // LineTiming silent player subtitle reading-time hold & 2000ms short echo (atomic cross-thread safe).
        LineTiming timing;
        const auto rt = LineTiming::readingTime("Hello Commonwealth, how is everyone doing today?");
        CHECK(rt >= std::chrono::milliseconds{1500});
        CHECK(LineTiming::SILENT_ECHO_SHORT == std::chrono::milliseconds{2000});
        timing.holdPlayerEcho(t0 + rt);
        CHECK(timing.playerEchoActive(t0 + 500ms));
        CHECK(!timing.ready(t0 + 500ms));
        CHECK(timing.ready(t0 + rt + 10ms));
        // Smaller deadline does not shorten an active hold.
        timing.holdPlayerEcho(t0 + 100ms);
        CHECK(timing.playerEchoActive(t0 + 500ms));
        timing.clearPlayerEcho();
        CHECK(!timing.playerEchoActive(t0));
        CHECK(timing.ready(t0));

        // DialogueCaptions: hide_subtitle (Cheat Mode) completes without displaying (text & spoken frame);
        // silent_player_echo uses 2000ms when !echo_holds_reply.
        presentation::DialogueCaptions captions;
        const auto gen = core::RuntimeGeneration::initial();
        core::CancellationSource cancel{gen};
        auto hidden = std::make_shared<presentation::DialogueCaption>();
        hidden->generation = gen.value();
        hidden->cancellation = cancel.token();
        hidden->speaker = "Player";
        hidden->text = "Secret cheat direction";
        hidden->hide_subtitle = true;
        captions.enqueue(hidden);
        CHECK(hidden->delivered());
        CHECK(captions.idle());
        CHECK(!captions.frame(gen.value(), hidden, false, presentation::DialogueCaptions::Clock::now()));

        auto silent_echo = std::make_shared<presentation::DialogueCaption>();
        silent_echo->generation = gen.value();
        silent_echo->cancellation = cancel.token();
        silent_echo->speaker = "Player";
        silent_echo->text = "A very long spoken player line that would normally take many seconds to read aloud";
        silent_echo->silent_player_echo = true;
        silent_echo->echo_holds_reply = false;
        captions.enqueue(silent_echo);
        const auto f0 = presentation::DialogueCaptions::Clock::now();
        CHECK(captions.frame(gen.value(), {}, false, f0) == silent_echo);
        CHECK(captions.frame(gen.value(), {}, false, f0 + 1900ms) == silent_echo);
        CHECK(!captions.frame(gen.value(), {}, false, f0 + 2100ms));
        CHECK(silent_echo->delivered());

        // #724: 120s LLM reply timeout default + SessionOptions default + helper while keeping 30s turn helper compatible.
        config::Config cfg;
        client::SessionOptions default_opts;
        CHECK(cfg.server.request_timeout_ms == 120'000U);
        CHECK(cfg.behavior.ai_response_timeout_seconds == 120U);
        CHECK(default_opts.request_timeout_ms == 120'000U);
        CHECK(client::SynthClient::llm_reply_timeout_ms == 120'000U);
        CHECK(client::SynthClient::effective_llm_reply_timeout_ms(30'000U) == 120'000U);
        CHECK(client::SynthClient::effective_llm_reply_timeout_ms(180'000U) == 180'000U);
        CHECK(client::SynthClient::effective_turn_timeout_ms(30'000U, false) == 30'000U);
    }

    // 4. Orders (end_order, go_through, travel_to, wordless end_order) & aimed direct line open Rechat.
    {
        const auto gen = core::RuntimeGeneration::initial();
        core::CancellationSource turn{gen};
        const auto now = core::SnapshotClock::now();
        core::ActorSnapshot player{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:ord"};
        core::ActorSnapshot piper{0x2F1F, "Piper", {100, 0, 0}, "Fallout4.esm", "save:ord"};
        const core::RuntimeSnapshot flat_snap{core::Game::fallout4, core::RuntimeVariant::flat, gen, 5, now, pose(),
            std::nullopt, std::nullopt, std::nullopt, player, {piper}};
        const core::RuntimeSnapshot vr_snap{core::Game::fallout4, core::RuntimeVariant::vr, gen, 5, now, pose(),
            std::nullopt, std::nullopt, std::nullopt, player, {piper}};
        const protocol_native::Identity piper_id{"0x00002F1F", "Fallout4.esm", "save:ord", "Piper"};

        protocol_native::Action end_act;
        end_act.action_id = "act:end";
        end_act.idempotency_key = "idem:end";
        end_act.name = "end_order";
        end_act.capability = "action.end_order";
        end_act.actor = piper_id;
        end_act.arguments = json::Value{json::Value::Object{}};
        end_act.deadline_ms = 5000;
        end_act.reply_line_id = "line:wordless";
        end_act.group = true;
        const auto end_req = client::prepare_order_action(flat_snap, end_act, turn.token(), now + 5s);
        CHECK(end_req.name == runtime::RuntimeActionName::end_order);
        CHECK(client::prepare_order_action(vr_snap, end_act, turn.token(), now + 5s).name == runtime::RuntimeActionName::end_order);

        client::OrderReplyBinding binding;
        binding.note_wordless_reply(gen.value(), "req:1", "turn:1", "line:wordless", piper_id, turn.token());
        protocol_native::Line action_line;
        action_line.line_id = "line:act";
        action_line.request_id = "req:1";
        action_line.turn_id = "turn:1";
        action_line.runtime_variant = "flat";
        action_line.generation = gen.value();
        action_line.payload = end_act;
        action_line.protocol_version = 2;
        action_line.context_sequence = 1;
        CHECK(binding.claim(action_line, end_act, turn.token()));
        CHECK(!binding.claim(action_line, end_act, turn.token())); // Once per member.

        // 20-slot order local FormID mapping matches build_gameplay.py (0..3 -> 0xC00, 4..19 -> 0xE00).
        CHECK(client::kTotalOrderSlots == 20U);
        for (std::size_t s = 0; s < 4; ++s) {
            CHECK(client::order_quest_local_id(s) == 0xC00U);
            CHECK(client::order_follow_local_id(s, 0) == 0xC10U + s);
            CHECK(client::order_sit_local_id(s) == 0xC20U + s);
            CHECK(client::order_follow_local_id(s, 1) == 0xC30U + s);
            CHECK(client::order_follow_local_id(s, 2) == 0xC34U + s);
            CHECK(client::order_follow_local_id(s, 3) == 0xC38U + s);
            CHECK(client::order_follow_actor_local_id(s) == 0xC40U + s);
        }
        for (std::size_t s = 4; s < 20; ++s) {
            const auto local = s - 4;
            CHECK(client::order_quest_local_id(s) == 0xE00U);
            CHECK(client::order_follow_local_id(s, 0) == 0xE10U + local);
            CHECK(client::order_sit_local_id(s) == 0xE20U + local);
            CHECK(client::order_follow_local_id(s, 1) == 0xE30U + local);
            CHECK(client::order_follow_local_id(s, 2) == 0xE40U + local);
            CHECK(client::order_follow_local_id(s, 3) == 0xE50U + local);
            CHECK(client::order_follow_actor_local_id(s) == 0xE60U + local);
        }
        CHECK(client::order_quest_local_id(20) == 0U);
        CHECK(client::order_follow_local_id(20, 0) == 0U);

        // Extended order capabilities: Flat advertises end_order + go_through + travel_to; VR advertises end_order only.
        std::vector<std::string> flat_caps;
        client::append_extended_order_capabilities(flat_caps, core::RuntimeVariant::flat, true, true, true, 256);
        CHECK(std::ranges::contains(flat_caps, "action.end_order"));
        CHECK(std::ranges::contains(flat_caps, "action.go_through"));
        CHECK(std::ranges::contains(flat_caps, "action.travel_to"));
        std::vector<std::string> vr_caps;
        client::append_extended_order_capabilities(vr_caps, core::RuntimeVariant::vr, true, true, true, 256);
        CHECK(std::ranges::contains(vr_caps, "action.end_order"));
        CHECK(!std::ranges::contains(vr_caps, "action.go_through"));
        CHECK(!std::ranges::contains(vr_caps, "action.travel_to"));

        protocol_native::Action door_act;
        door_act.action_id = "act:door";
        door_act.idempotency_key = "idem:door";
        door_act.name = "go_through";
        door_act.capability = "action.go_through";
        door_act.actor = piper_id;
        door_act.arguments = json::parse(
            R"({"door":"Outside, Commonwealth","door_ref":{"form_id":"0x000165AB","origin_plugin":"Fallout4.esm"}})");
        door_act.deadline_ms = 5000;
        door_act.reply_line_id = "line:1";
        const auto door_req = client::prepare_order_action(flat_snap, door_act, turn.token(), now + 5s);
        CHECK(door_req.name == runtime::RuntimeActionName::go_through && door_req.form == 0x000165ABU &&
              door_req.form_plugin == "Fallout4.esm" && door_req.target_name == "Outside, Commonwealth");
        // String door_ref must be rejected (object {form_id, origin_plugin} required to match v1_codec).
        auto bad_door_act = door_act;
        bad_door_act.arguments = json::parse(R"({"door":"Outside, Commonwealth","door_ref":"0x000165AB"})");
        bool string_ref_rejected = false;
        try { (void)client::prepare_order_action(flat_snap, bad_door_act, turn.token(), now + 5s); }
        catch (const std::invalid_argument&) { string_ref_rejected = true; }
        CHECK(string_ref_rejected);
        // VR refuses Flat-only go_through & travel_to (both in prepare_order_action and v1_codec).
        bool vr_refused = false;
        try { (void)client::prepare_order_action(vr_snap, door_act, turn.token(), now + 5s); }
        catch (const std::invalid_argument&) { vr_refused = true; }
        CHECK(vr_refused);
        bool vr_codec_refused = false;
        try {
            (void)protocol_native::decode_line(
                R"({"schema":"synth.response.line.v2","protocol_version":2,"type":"action","line_id":"l:1","request_id":"r:1","turn_id":"t:1","generation":1,"game":"fo4","runtime_variant":"vr","context_sequence":1,"payload":{"action":{"schema":"synth.action.v1","action_id":"a:1","idempotency_key":"k:1","name":"go_through","capability":"action.go_through","actor":{"form_id":"0x00002F1F","origin_plugin":"Fallout4.esm","playthrough_id":"save:ord","display_name":"Piper"},"arguments":{"door":"Outside"},"deadline_ms":5000,"reply_line_id":"l:0"}}})");
        } catch (const std::invalid_argument&) { vr_codec_refused = true; }
        CHECK(vr_codec_refused);
        // Flat accepts go_through with object door_ref in v1_codec.
        const auto decoded_door = protocol_native::decode_line(
            R"({"schema":"synth.response.line.v2","protocol_version":2,"type":"action","line_id":"l:1","request_id":"r:1","turn_id":"t:1","generation":1,"game":"fo4","runtime_variant":"flat","context_sequence":1,"payload":{"action":{"schema":"synth.action.v1","action_id":"a:1","idempotency_key":"k:1","name":"go_through","capability":"action.go_through","actor":{"form_id":"0x00002F1F","origin_plugin":"Fallout4.esm","playthrough_id":"save:ord","display_name":"Piper"},"arguments":{"door":"Outside","door_ref":{"form_id":"0x000165AB","origin_plugin":"Fallout4.esm"}},"deadline_ms":5000,"reply_line_id":"l:0"}}})");
        CHECK(std::holds_alternative<protocol_native::Action>(decoded_door.payload));

        protocol_native::Action travel_act;
        travel_act.action_id = "act:trav";
        travel_act.idempotency_key = "idem:trav";
        travel_act.name = "travel_to";
        travel_act.capability = "action.travel_to";
        travel_act.actor = piper_id;
        travel_act.arguments = json::parse(
            R"({"destination":"Diamond City","location_form_id":"0x00002CF0","location_origin_plugin":"Fallout4.esm","anywhere":true})");
        travel_act.deadline_ms = 5000;
        travel_act.reply_line_id = "line:2";
        const auto travel_req = client::prepare_order_action(flat_snap, travel_act, turn.token(), now + 5s);
        CHECK(travel_req.name == runtime::RuntimeActionName::travel_to && travel_req.anywhere &&
              travel_req.form == 0x00002CF0U && travel_req.form_plugin == "Fallout4.esm");

        // Aimed direct line (non-WHISPER, non-private-object) does NOT block Rechat.
        struct DirectWire final : client::IHttpTransport {
            std::string last_turn;
            client::HttpResult send(const client::HttpRequest& req, const client::Cancelled&) override {
                const auto ev = json::parse(req.body);
                const auto type = protocol_native::text(ev, "type");
                const auto req_id = protocol_native::text(ev, "request_id");
                const auto turn_id = protocol_native::text(ev, "turn_id");
                const auto g = protocol_native::integer(ev, "generation");
                const auto seq = protocol_native::integer(ev, "context_sequence");
                if (type == "input_text") last_turn = turn_id;
                auto mk = [&](std::string lt, std::string lid, json::Value p) {
                    return json::write(json::Value{protocol_native::object({
                        {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                        {"type", std::move(lt)}, {"line_id", std::move(lid)},
                        {"request_id", req_id}, {"turn_id", turn_id}, {"generation", g},
                        {"game", "fo4"}, {"runtime_variant", "flat"}, {"context_sequence", seq},
                        {"payload", std::move(p)}})}) + "\n";
                };
                std::string body = mk("response_start", req_id + ":s",
                    json::Value{protocol_native::object({{"server_version", "0.1.0"}})});
                if (type == "init") {
                    body += mk("status", req_id + ":st", json::Value{protocol_native::object({
                        {"code", "init_accepted"}, {"speak_player_lines", true}, {"physical_diaries", true}})});
                } else if (type == "context") {
                    body += mk("status", req_id + ":st", json::Value{protocol_native::object({{"code", "context_accepted"}})});
                }
                body += mk("response_end", req_id + ":e", json::Value{protocol_native::object({{"status", "complete"}})});
                return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
            }
            void cancel_all() noexcept override {}
        };
        DirectWire dw;
        client::SynthClient sc{dw, {.runtime_session_id = "sess:direct", .runtime_variant = "flat",
            .client_version = "0.1.0", .runtime_version = "1.11.240",
            .capabilities = {"dialogue.text", "dialogue.turn_ownership", "control.menu"}, .protocol_version = 2}};
        CHECK(sc.initialize(gen.value(), false).status == client::RequestStatus::complete);
        CHECK(sc.speak_player_lines() && sc.physical_diaries_ready());
        const protocol_native::Identity pl{"0x00000014", "Fallout4.esm", "save:ord", "Player"};
        protocol_native::WayOut way;
        way.name = "Outside";
        way.door_ref = std::pair<std::string, std::string>{"0x000165AB", "Fallout4.esm"};
        way.destination_cell = "Commonwealth";
        way.destination_worldspace = "Commonwealth";
        const auto ctx = sc.publish_context(1, "save:ord", pl, piper_id, {piper_id}, {}, std::nullopt, {}, {}, {},
            {}, {}, std::nullopt, {}, {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt,
            {}, std::nullopt, {way}, true);
        CHECK(ctx.status == client::RequestStatus::complete);
        protocol_native::ControlSelection aimed{"STANDARD", 1};
        aimed.direct = true;
        CHECK(sc.send_text("Hey Piper.", {}, ctx.context_binding, aimed).status == client::RequestStatus::complete);
        CHECK(!sc.rechat_blocked(dw.last_turn)); // Aimed direct line opens Rechat!
        protocol_native::ControlSelection whisper{"WHISPER", 1};
        whisper.direct = true;
        CHECK(sc.send_text("Pssst.", {}, ctx.context_binding, whisper).status == client::RequestStatus::complete);
        CHECK(sc.rechat_blocked(dw.last_turn)); // WHISPER still blocks Rechat!
    }

    // 5. Physical Diaries (#708), BGL Merchant Restock (#720) & actors.positions restock RPC.
    {
        auto& diaries = PhysicalDiaries::get();
        diaries.reset();
        diaries.set_enabled(true);
        // Empty PhysicalDiaries omits 'DIAR' co-save bytes cleanly (never writes 1024 zero bytes).
        const auto [empty_ver, empty_bytes] = diaries.serialize();
        CHECK(empty_ver == PhysicalDiaries::RECORD_VERSION && empty_bytes.empty());
        CHECK(PhysicalDiaries::owns_local_form(0x000F00U, "SYNTH.esp"));
        CHECK(PhysicalDiaries::owns_local_form(0x01000F00U, "synth.esp"));
        CHECK(!PhysicalDiaries::owns_local_form(0x000F00U, "Fallout4.esm"));
        CHECK(!PhysicalDiaries::owns_local_form(0x000C00U, "SYNTH.esp"));
        CHECK(diaries.upsert_pages(42U, {"Piper's Diary", "Day 1 in Diamond City.", "Fallout4.esm", 0x2F1FU}));
        const auto slot = diaries.assign_slot(42U);
        CHECK(slot.has_value() && *slot == 0U && diaries.assign_slot(42U) == slot);
        const auto opened = diaries.open_slot(*slot);
        CHECK(opened.has_value() && opened->title == "Piper's Diary");
        const auto by_owner = diaries.open_book(0x2F1FU, {});
        CHECK(by_owner.has_value() && by_owner->body == "Day 1 in Diamond City.");
        const auto by_title = diaries.open_book(0U, "Piper's Diary");
        CHECK(by_title.has_value() && by_title->body == "Day 1 in Diamond City.");
        const auto [ver, bytes] = diaries.serialize();
        CHECK(ver == PhysicalDiaries::RECORD_VERSION && bytes.size() == PhysicalDiaries::CAPACITY * sizeof(std::uint32_t));
        diaries.reset();
        CHECK(diaries.deserialize(ver, bytes));
        CHECK(!diaries.invalid_save() && diaries.author_for_slot(0U) == 42U);
        // Reject duplicate author IDs in co-save AND omit 'DIAR' bytes while invalid_save() is true.
        auto bad = bytes;
        bad[4] = bad[0]; bad[5] = bad[1]; bad[6] = bad[2]; bad[7] = bad[3];
        CHECK(!diaries.deserialize(ver, bad) && diaries.invalid_save());
        const auto [inv_ver, inv_bytes] = diaries.serialize();
        CHECK(inv_ver == 0U && inv_bytes.empty());
        diaries.reset();

        auto& restock = BglMerchantRestock::get();
        restock.reset();
        CHECK(restock.evaluate(0x100U, 10.0F, false, false, false) == BglMerchantRestock::Outcome::no_respawn);
        CHECK(restock.evaluate(0x200U, 10.0F, true, true, false) == BglMerchantRestock::Outcome::loaded);
        // First unloaded read records day and returns not_due (no premature refill!).
        CHECK(restock.evaluate(0x300U, 10.0F, true, false, false) == BglMerchantRestock::Outcome::not_due);
        CHECK(restock.evaluate(0x300U, 11.5F, true, false, false) == BglMerchantRestock::Outcome::not_due);
        // Menu open defers restock when due.
        CHECK(restock.evaluate(0x300U, 12.5F, true, false, true) == BglMerchantRestock::Outcome::menu_open);
        // Once due and menu closed -> restocked!
        CHECK(restock.evaluate(0x300U, 12.5F, true, false, false) == BglMerchantRestock::Outcome::restocked);
        // BGLM co-save round-trip.
        const auto bglm = restock.serialize();
        CHECK(!bglm.empty());
        restock.reset();
        CHECK(restock.deserialize(BglMerchantRestock::RECORD_VERSION, bglm));
        CHECK(restock.last_refill_day(0x300U).has_value() && *restock.last_refill_day(0x300U) == 12.5F);
        restock.reset();

        // actors.positions RPC restock flag validation + encoding.
        transport::GameRpcReads reads;
        reads.session_id = "sess:rpc";
        reads.positions = [](std::vector<BglPositions::Target> targets, std::chrono::milliseconds) {
            CHECK(targets.size() == 1 && targets.front().restock);
            BglPositions::Read r;
            r.playthroughId = "save:rpc";
            r.restock = true;
            BglPositions::Sample s;
            s.formId = targets.front().formId;
            s.originPlugin = targets.front().originPlugin;
            s.loaded = false;
            s.restock = true;
            r.samples.push_back(s);
            return transport::PositionsOutcome{transport::GameReadStatus::ok, std::move(r)};
        };
        const auto table = transport::game_rpc_methods({"0.1.0", "flat", "1.11.240"}, std::move(reads));
        // restock without merchant_generation must be rejected.
        const auto bad_rpc = table.handle("actors.positions", json::parse(R"({
            "actors": [{"form_id": "0x00002F1F", "origin_plugin": "Fallout4.esm"}],
            "playthrough_id": "save:rpc", "restock": true
        })"), 1000ms);
        CHECK(!bad_rpc.ok);
        // restock with merchant_generation succeeds and emits restock: true.
        const auto ok_rpc = table.handle("actors.positions", json::parse(R"({
            "actors": [{"form_id": "0x00002F1F", "origin_plugin": "Fallout4.esm"}],
            "playthrough_id": "save:rpc", "request_id": "req:1",
            "merchant_generation": 1, "session_id": "sess:rpc", "restock": true
        })"), 1000ms);
        CHECK(ok_rpc.ok && ok_rpc.result.find("restock") && ok_rpc.result.find("restock")->as_bool());
    }

    // 6. Trade events, Caps pickup-tag tolerance, split-stack consume & Fallout 4 drink detection.
    {
        actions::CapsStackObservation stack;
        stack.readable = true;
        stack.total = 4812;
        stack.lists.push_back({0U, 14, false, {actions::kCapsExtraReferenceHandle, actions::kCapsExtraCount}});
        CHECK(stack.plain_count() == 4798);
        CHECK(actions::can_give_caps_with_pickup_tags(stack, 100));
        CHECK(!actions::can_give_caps_with_pickup_tags(stack, 4800)); // exceeds plain count
        // Owned or unknown extra type is refused.
        auto bad_stack = stack;
        bad_stack.lists.front().extra_types.push_back(0x99U);
        CHECK(!actions::can_give_caps_with_pickup_tags(bad_stack, 10));
        CHECK(actions::describe_caps_stack(stack).find("plain=4798") != std::string::npos);

        // Multi-stack pickup-tagged donor Caps passes transfer_postcondition cleanly.
        core::InventoryItemSnapshot caps_plain{0x0000000FU, "Fallout4.esm", "Bottlecap", 100, 1, 0.0, 0x23, false};
        core::InventoryItemSnapshot caps_pickup{0x0000000FU, "Fallout4.esm", "Bottlecap", 14, 1, 0.0, 0x23, false};
        core::InventoryItemSnapshot caps_plain_after{0x0000000FU, "Fallout4.esm", "Bottlecap", 80, 1, 0.0, 0x23, false};
        core::InventoryItemSnapshot caps_rcpt_before{0x0000000FU, "Fallout4.esm", "Bottlecap", 5, 1, 0.0, 0x23, false};
        core::InventoryItemSnapshot caps_rcpt_after{0x0000000FU, "Fallout4.esm", "Bottlecap", 25, 1, 0.0, 0x23, false};
        CHECK(actions::transfer_postcondition(
            std::vector{caps_plain, caps_pickup}, std::vector{caps_plain_after, caps_pickup},
            std::vector{caps_rcpt_before}, std::vector{caps_rcpt_after}, caps_plain, 20));
        // Wrong conserved total still fails for multi-stack Caps.
        CHECK(!actions::transfer_postcondition(
            std::vector{caps_plain, caps_pickup}, std::vector{caps_plain_after},
            std::vector{caps_rcpt_before}, std::vector{caps_rcpt_after}, caps_plain, 20));

        // Split-stack ALCH consume.
        core::InventoryItemSnapshot bottle_plain{0x0004835DU, "Fallout4.esm", "Nuka-Cola", 2, 20, 1.0, 0x30, false};
        core::InventoryItemSnapshot bottle_owned{0x0004835DU, "Fallout4.esm", "Nuka-Cola", 1, 20, 1.0, 0x30, false};
        const auto picked = client::select_split_stack_consumable(
            std::vector{bottle_plain, bottle_owned}, "complete", "Nuka-Cola");
        CHECK(picked.has_value() && picked->count == 3);
        core::InventoryItemSnapshot bottle_after{0x0004835DU, "Fallout4.esm", "Nuka-Cola", 1, 20, 1.0, 0x30, false};
        CHECK(actions::consumption_postcondition(std::vector{bottle_plain, bottle_owned},
                                                 std::vector{bottle_after, bottle_owned}, *picked));

        // Fallout 4 drink detection.
        const std::array<std::string_view, 1> drink_kw{"ObjectTypeDrink"};
        const std::array<std::string_view, 1> food_kw{"ObjectTypeFood"};
        CHECK(client::is_fallout_drink(drink_kw, ""));
        CHECK(!client::is_fallout_drink(food_kw, "NPCHumanEat"));
        CHECK(client::is_fallout_drink(food_kw, "NPCHumanDrinkNukaCola"));
        CHECK(client::classify_consumable_kind(true, true, false) == "drink");

        // Confirmed purchase & BarterMenu trade event wire encoding.
        trade::TradeOffer offer;
        offer.seller = {0x2F1FU, "Fallout4.esm", "save:t"};
        offer.seller_name = "Arturo";
        offer.item = {0x0001F66AU, "Fallout4.esm", "Laser Musket", 1, 57, 8.0, 0x2B, false};
        offer.count = 1;
        offer.price = 120;
        auto trade_ev = trade::make_confirmed_purchase_event(offer, core::SnapshotClock::now());
        trade_ev.serial = 1;
        CHECK(trade_ev.valid() && trade_ev.kind == core::WorldEventKind::items_transferred && trade_ev.trade == true);
        protocol_native::EventContext ev_ctx;
        ev_ctx.session_id = "sess:t";
        ev_ctx.request_id = "req:t";
        ev_ctx.turn_id = "turn:t";
        ev_ctx.runtime_variant = "flat";
        ev_ctx.client_version = "0.1.0";
        ev_ctx.runtime_version = "1.11.240";
        ev_ctx.generation = 1;
        ev_ctx.capabilities = {"context.world_events"};
        ev_ctx.protocol_version = 2;
        const protocol_native::Identity pl_id{"0x00000014", "Fallout4.esm", "save:t", "Player"};
        const auto encoded_ev = protocol_native::world_events_value({{trade_ev, 5}}, ev_ctx, pl_id);
        const auto& ev_obj = encoded_ev.as_array().front();
        CHECK(protocol_native::text(ev_obj, "kind") == "items_transferred");
        CHECK(ev_obj.find("trade") && ev_obj.find("trade")->as_bool());
        // trade flag on non-transfer event is invalid.
        core::WorldEvent bad_ev;
        bad_ev.serial = 2;
        bad_ev.kind = core::WorldEventKind::fast_travel;
        bad_ev.game_hours = 1.0;
        bad_ev.trade = true;
        CHECK(!bad_ev.valid());
    }
}

void test_a108_4_vr_talking_objects_and_diary_audio() {
    using namespace synth;

    // 1. P0-4 / A107-OBJ-5: Flat always advertises npc.object.v1; VR advertises it only when VR object hooks are active.
    // Neither flat nor VR advertises retired narrator.object.v1.
#if defined(_WIN32)
    const auto flat_caps = client::ContextPublication::capabilities(core::RuntimeVariant::flat, false, false, false);
    const auto vr_caps_unwired = client::ContextPublication::capabilities(core::RuntimeVariant::vr, false, false, false);
    const auto vr_caps_wired = client::ContextPublication::capabilities(
        core::RuntimeVariant::vr, false, false, false, false, false, false, false, false, false,
        true, true, true, true, false, false, false, false, false, false, false, false, false, false,
        128, false, false, false, false, false, false, false, false, false, false, false, false, false,
        false, false, false, false, false, true);
    CHECK(std::ranges::find(flat_caps, "npc.object.v1") != flat_caps.end());
    CHECK(std::ranges::find(vr_caps_unwired, "npc.object.v1") == vr_caps_unwired.end());
    CHECK(std::ranges::find(vr_caps_wired, "npc.object.v1") != vr_caps_wired.end());
    CHECK(std::ranges::find(flat_caps, "narrator.object.v1") == flat_caps.end());
    CHECK(std::ranges::find(vr_caps_unwired, "narrator.object.v1") == vr_caps_unwired.end());
    CHECK(std::ranges::find(vr_caps_wired, "narrator.object.v1") == vr_caps_wired.end());

    // P0-1: Inbound WebSocket RPC frame limit must match maximum_rpc_frame_bytes (16384 B).
    static_assert(client::WinHttpNotifyConnection::maximum_message_bytes == transport::maximum_rpc_frame_bytes);
    static_assert(client::WinHttpNotifyConnection::maximum_message_bytes == 16'384);
    {
        std::string assembled;
        const std::string chunk(1024, 'a');
        for (int i = 0; i < 16; ++i) {
            CHECK(client::WinHttpNotifyConnection::accept_fragment(assembled, chunk));
        }
        CHECK(assembled.size() == 16'384);
        CHECK(!client::WinHttpNotifyConnection::accept_fragment(assembled, "x"));
        CHECK(assembled.size() == 16'384);

        // Verify a >1024 B inbound rpc.game frame (e.g. bgl.letter.deliver) is accepted and parsed up to 16384 B.
        const std::string body(2400, 'L');
        const std::string rpc_frame = R"({"schema":"synth.rpc.v1","type":"request","id":42,"method":"bgl.letter.deliver","params":{"body":")" +
            body + R"("},"deadline_ms":2000})";
        CHECK(rpc_frame.size() > 1024 && rpc_frame.size() <= client::WinHttpNotifyConnection::maximum_message_bytes);
        std::string reassembled;
        for (std::size_t off = 0; off < rpc_frame.size(); off += 512) {
            CHECK(client::WinHttpNotifyConnection::accept_fragment(
                reassembled, std::string_view{rpc_frame}.substr(off, std::min<std::size_t>(512, rpc_frame.size() - off))));
        }
        CHECK(reassembled == rpc_frame);
        const auto parsed_rpc = transport::parse_rpc_frame(reassembled);
        CHECK(parsed_rpc.has_value());
        CHECK(std::holds_alternative<transport::RpcRequest>(*parsed_rpc));
        CHECK(std::get<transport::RpcRequest>(*parsed_rpc).method == "bgl.letter.deliver");

        // Oversized (>16384 B) frames still fail safely.
        const std::string oversized_body(16'400, 'Z');
        const std::string oversized_frame = R"({"schema":"synth.rpc.v1","type":"request","id":43,"method":"bgl.letter.deliver","params":{"body":")" +
            oversized_body + R"("},"deadline_ms":2000})";
        CHECK(oversized_frame.size() > client::WinHttpNotifyConnection::maximum_message_bytes);
        std::string rejected;
        CHECK(!client::WinHttpNotifyConnection::accept_fragment(rejected, oversized_frame));
        CHECK(!transport::parse_rpc_frame(oversized_frame).has_value());
    }
#endif

    // 2. VR SynthClient negotiates object_npcs_ready() cleanly on v2 init ack.
    struct VrObjWire final : client::IHttpTransport {
        client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
            const auto req = json::parse(request.body);
            const auto req_id = protocol_native::text(req, "request_id");
            const auto turn_id = protocol_native::text(req, "turn_id");
            const auto g = protocol_native::integer(req, "generation");
            auto mk = [&](std::string type, std::string id, json::Value payload) {
                return json::write(json::Value{protocol_native::object({
                    {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                    {"type", std::move(type)}, {"line_id", std::move(id)},
                    {"request_id", req_id}, {"turn_id", turn_id},
                    {"generation", g}, {"game", "fo4"}, {"runtime_variant", "vr"},
                    {"payload", std::move(payload)}, {"context_sequence", std::uint64_t{0}}
                })}) + "\n";
            };
            std::string resp = mk("response_start", req_id + ":s",
                json::Value{protocol_native::object({{"server_version", "0.1.0"}})});
            resp += mk("status", req_id + ":st", json::Value{protocol_native::object({
                {"code", "init_accepted"}, {"object_npcs", true}
            })});
            resp += mk("response_end", req_id + ":e", json::Value{protocol_native::object({{"status", "complete"}})});
            return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(resp)}};
        }
        void cancel_all() noexcept override {}
    };
    VrObjWire vr_wire;
    client::SynthClient vr_client{vr_wire, client::SessionOptions{
        .runtime_session_id = "session:vr:obj",
        .runtime_variant = "vr",
        .client_version = "0.1.0",
        .runtime_version = "1.2.72",
        .capabilities = {"dialogue.text", "npc.object.v1"},
        .protocol_version = 2}};
    CHECK(vr_client.uses_object_npc_contract());
    CHECK(vr_client.initialize(2, false).status == client::RequestStatus::complete);
    CHECK(vr_client.object_npcs_ready());

    // 2b. VR wire codec accepts npc_add list and register events on unbound v2 VR context.
    {
        protocol_native::EventContext vr_ctx{
            "session:vr:objectnpc", "npc-add-vr-1", "turn-npc-add-vr-1", "vr",
            "0.1.0", "1.2.72", 2, {"dialogue.text", "npc.object.v1"}, 2, 0};
        const auto vr_list = protocol_native::encode_npc_add_list(vr_ctx, "playthrough-objectnpc");
        const auto parsed_list = json::parse(vr_list);
        CHECK(protocol_native::text(parsed_list, "runtime_variant") == "vr");
        CHECK(protocol_native::text(parsed_list, "type") == "npc_add");
        protocol_native::Identity vr_obj{
            "0x0001F25D", "Fallout4.esm", "playthrough-objectnpc", "Radio", "fo4:vr_obj"};
        protocol_native::NarratorObjectRef vr_bind{
            "Fallout4.esm", "0x0001F25D", "Fallout4.esm", "0x0001F25D"};
        const auto vr_reg = protocol_native::encode_npc_add_register(
            vr_ctx, "playthrough-objectnpc", vr_obj, vr_bind, "A crackly tabletop radio.", false, {});
        const auto parsed_reg = json::parse(vr_reg);
        CHECK(protocol_native::text(parsed_reg, "runtime_variant") == "vr");
        CHECK(protocol_native::text(parsed_reg, "type") == "npc_add");
    }

    // 3. PrivateNarrator: direct native methods (object_command guides player to Item NPCs without slash parsing).
    {
        tasks::TaskLanes lanes{{tasks::LaneConfig{"network", 4, 1, 2}}, 1};
        std::atomic_bool terminal{false};
        client::ConversationHolds holds;
        client::DialogueRequests requests{{
            vr_client, lanes, terminal, holds,
            [](const client::DialogueRequests::Snapshot&, const std::optional<protocol_native::Identity>&,
               core::CancellationToken, const protocol_native::ControlSelection&) { return client::RequestOutcome{}; },
            [](const protocol_native::Line&, const client::DialogueRequests::Snapshot&, const core::CancellationToken&) {},
            [](const client::RequestOutcome&) { return false; },
            [](std::string) {},
            [](const client::RequestOutcome&) {},
            {}
        }};
        core::CancellationSource cancel{RuntimeGeneration::initial()};
        std::vector<std::string> notices;
        client::PrivateNarrator narrator{{
            vr_client, lanes, requests, terminal, cancel.token(),
            [](const client::PrivateNarrator::Snapshot&, core::CancellationToken) {
                return client::RequestOutcome{};
            },
            [](const protocol_native::Line&, const protocol_native::Dialogue&, const client::PrivateNarrator::Snapshot&,
               const core::CancellationToken&, client::PrivateNarrator::TerminalHook) {},
            [](std::uint64_t, const core::CancellationToken&) {},
            [&](std::string text) { notices.push_back(std::move(text)); },
            30'000,
            {}
        }};
        const auto empty_snap = std::make_shared<core::RuntimeSnapshot>(
            core::Game::fallout4, RuntimeVariant::vr, RuntimeGeneration::initial(), 1, SnapshotClock::now(),
            WorldPose{Vec3{0, 0, 0}, UnitVector3::from(Vec3{1, 0, 0}), UnitVector3::from(Vec3{0, 0, 1})},
            std::nullopt, std::nullopt, std::nullopt,
            core::ActorSnapshot{0x14, "Player", {}, "Fallout4.esm", "save:vr"}, std::vector<core::ActorSnapshot>{});
        narrator.object_command(empty_snap, {});
        CHECK(!notices.empty() && notices.back().find("Item NPC") != std::string::npos);
        lanes.shutdown();
    }

    // 4. #712 DiaryAudioPlayer: request encoding, multi-part WAV playback, cancellation, bounds & HTTP error mapping.
    {
        using synth::diary::DiaryAudioPlayer;
        DiaryAudioPlayer::PlayRequest npc_req{
            .generation = 2, .opening = 1, .request = 7,
            .playthrough_id = "save:diary", .session_id = "sess:diary",
            .author_kind = "npc", .character_id = 42, .definition_id = {}, .entry_id = 101};
        const auto npc_json = json::parse(DiaryAudioPlayer::encode_request_body(npc_req, 0));
        CHECK(protocol_native::text(npc_json, "author_kind") == "npc");
        CHECK(npc_json.find("character_id")->as_uint64() == 42U);
        CHECK(npc_json.find("entry_id")->as_uint64() == 101U);
        CHECK(npc_json.find("part")->as_uint64() == 0U);

        DiaryAudioPlayer::PlayRequest nar_req{
            .generation = 2, .opening = 1, .request = 8,
            .playthrough_id = "save:diary", .session_id = "sess:diary",
            .author_kind = "narrator", .character_id = 0, .definition_id = "nd-1", .entry_id = 202};
        const auto nar_json = json::parse(DiaryAudioPlayer::encode_request_body(nar_req, 31));
        CHECK(protocol_native::text(nar_json, "definition_id") == "nd-1");
        CHECK(nar_json.find("part")->as_uint64() == 31U);

        bool bad_part_rejected = false;
        try { (void)DiaryAudioPlayer::encode_request_body(npc_req, DiaryAudioPlayer::max_parts); }
        catch (const std::invalid_argument&) { bad_part_rejected = true; }
        CHECK(bad_part_rejected);

        CHECK(DiaryAudioPlayer::is_wav_content_type("audio/wav"));
        CHECK(DiaryAudioPlayer::is_wav_content_type("AUDIO/WAV; charset=binary"));
        CHECK(!DiaryAudioPlayer::is_wav_content_type("application/json"));

        // Multi-part playback (part 0 -> has_more=true, part 1 -> has_more=false).
        std::atomic<int> played_parts{0};
        std::atomic<int> stopped_calls{0};
        std::atomic<bool> playing_flag{false};
        DiaryAudioPlayer player({
            .fetch = [](const DiaryAudioPlayer::PlayRequest&, std::uint32_t part, std::stop_token) {
                DiaryAudioPlayer::FetchResult res;
                res.ok = true;
                res.http_status = 200;
                res.content_type = "audio/wav";
                res.has_more = (part == 0);
                res.wav_bytes = {std::byte{'R'}, std::byte{'I'}, std::byte{'F'}, std::byte{'F'}};
                return res;
            },
            .play_wav = [&](std::shared_ptr<const std::vector<std::byte>>) {
                played_parts.fetch_add(1, std::memory_order_relaxed);
                playing_flag.store(false, std::memory_order_release);
                return true;
            },
            .is_playing = [&] { return playing_flag.load(std::memory_order_acquire); },
            .stop_wav = [&] {
                playing_flag.store(false, std::memory_order_release);
                stopped_calls.fetch_add(1, std::memory_order_relaxed);
            },
        });
        CHECK(player.play(npc_req));
        for (int i = 0; i < 100 && player.active(); ++i) std::this_thread::sleep_for(5ms);
        CHECK(!player.active());
        CHECK(played_parts.load() == 2);
        const auto final_status = player.poll_status();
        CHECK(final_status.has_value() && final_status->state == "ready" && final_status->entry_id == 101);

        // Immediate stop() cancels a slow fetch via std::stop_token.
        std::atomic<bool> fetch_entered{false};
        std::atomic<bool> fetch_saw_stop{false};
        DiaryAudioPlayer cancel_player({
            .fetch = [&](const DiaryAudioPlayer::PlayRequest&, std::uint32_t, std::stop_token tok) {
                fetch_entered.store(true, std::memory_order_release);
                for (int i = 0; i < 200 && !tok.stop_requested(); ++i) std::this_thread::sleep_for(5ms);
                fetch_saw_stop.store(tok.stop_requested(), std::memory_order_release);
                return DiaryAudioPlayer::FetchResult{};
            },
            .play_wav = [](auto) { return true; },
            .is_playing = [] { return false; },
            .stop_wav = [&] { stopped_calls.fetch_add(1, std::memory_order_relaxed); },
        });
        CHECK(cancel_player.play(npc_req));
        for (int i = 0; i < 100 && !fetch_entered.load(std::memory_order_acquire); ++i) std::this_thread::sleep_for(5ms);
        CHECK(fetch_entered.load(std::memory_order_acquire));
        cancel_player.stop();
        CHECK(fetch_saw_stop.load(std::memory_order_acquire));
        CHECK(!cancel_player.active());

        // HTTP 429 -> busy, non-WAV content-type -> error.
        DiaryAudioPlayer busy_player({
            .fetch = [](const DiaryAudioPlayer::PlayRequest&, std::uint32_t, std::stop_token) {
                return DiaryAudioPlayer::FetchResult{false, 429, "voice_busy", "application/json", false, {}};
            },
            .play_wav = [](auto) { return true; },
            .is_playing = [] { return false; },
            .stop_wav = [] {},
        });
        CHECK(busy_player.play(npc_req));
        for (int i = 0; i < 100 && busy_player.active(); ++i) std::this_thread::sleep_for(5ms);
        const auto busy_st = busy_player.poll_status();
        CHECK(busy_st.has_value() && busy_st->state == "busy");

        DiaryAudioPlayer bad_ct_player({
            .fetch = [](const DiaryAudioPlayer::PlayRequest&, std::uint32_t, std::stop_token) {
                return DiaryAudioPlayer::FetchResult{true, 200, {}, "text/plain", false, {std::byte{'x'}}};
            },
            .play_wav = [](auto) { return true; },
            .is_playing = [] { return false; },
            .stop_wav = [] {},
        });
        CHECK(bad_ct_player.play(npc_req));
        for (int i = 0; i < 100 && bad_ct_player.active(); ++i) std::this_thread::sleep_for(5ms);
        const auto err_st = bad_ct_player.poll_status();
        CHECK(err_st.has_value() && err_st->state == "error");
    }
}

struct StubPrismaSettingsStore {
    synth::config::Config current{};
    struct AddressSave { bool saved{}; std::string notice; };
    std::vector<synth::ui::PrismaSettings::Device> devices() const { return {}; }
    int lock() const noexcept { return 0; }
    synth::config::Config load() const { return current; }
    synth::config::Config defaults() const { return {}; }
    AddressSave save_address(const std::string&) { return {false, {}}; }
    template<class Live>
    std::string commit(const synth::ui::Setting&, const std::string&, const synth::ui::HotkeyBinding*, Live, synth::config::Config&) {
        return {};
    }
};

void test_p2_c1_prisma_settings_version_and_catalog_order() {
    using namespace synth::ui;
    namespace json = synth::json;

    // CL-02: PrismaSettings status.build emits plain "1.0.0" (not a git commit hash).
    const PrismaSettings::PageToken page{1, 1};
    PrismaSettings settings{page, true};
    StubPrismaSettingsStore store{};
    const auto raw = settings.dispatch("", store, [&]() -> std::optional<PrismaSettings::PageToken> { return page; }, true);
    CHECK(!raw.empty());
    const auto parsed = json::parse(raw);
    const auto* status = parsed.find("status");
    CHECK(status != nullptr && status->is_object());
    const auto* build = status->find("build");
    CHECK(build != nullptr && build->is_string());
    CHECK(build->as_string() == "1.0.0");

    // CL-04 & CL-05: NPC Activation sits immediately above Status and uses "NPC Types"; fixed help endings removed.
    CHECK(pages.size() == 6);
    CHECK(std::string_view{pages[3].title} == "NPCs & World");
    CHECK(std::string_view{pages[4].title} == "NPC Activation");
    CHECK(std::string_view{pages[5].title} == "Status");
    CHECK(pages[4].right_heading == "NPC Types");

    bool saw_npc_types_section = false;
    for (const auto& entry : pages) {
        for (const auto& row : entry.settings) {
            const std::string_view label{row.label};
            const std::string_view help{row.help};
            CHECK(label != "Actor categories");
            if (row.kind == SettingKind::section && label == "NPC Types") saw_npc_types_section = true;
            CHECK(help.find("Applies on settings reload.") == std::string_view::npos);
            CHECK(help.find("Applies live.") == std::string_view::npos);
            CHECK(help.find("Not checked in game yet.") == std::string_view::npos);
            CHECK(help.find("Refresh to check again.") == std::string_view::npos);
        }
    }
    CHECK(saw_npc_types_section);
}

struct ExtendedStubPrismaSettingsStore {
    synth::config::Config current{};
    std::map<std::string, double> extended{};
    struct AddressSave { bool saved{}; std::string notice; };
    std::string last_server_target;
    std::string last_server_body;
    std::string server_response{R"({"ok":true,"presets":[{"id":1,"name":"Combat"}]})"};

    ExtendedStubPrismaSettingsStore() {
        for (const auto& row : synth::ui::extended_settings) {
            extended.emplace(std::string{row.section} + "." + std::string{row.key}, row.default_value);
        }
    }
    std::vector<synth::ui::PrismaSettings::Device> devices() const { return {}; }
    int lock() const noexcept { return 0; }
    synth::config::Config load() const { return current; }
    synth::config::Config defaults() const { return {}; }
    std::map<std::string, double> load_extended() const { return extended; }
    AddressSave save_address(const std::string&) { return {false, {}}; }
    template<class Live>
    std::string commit(const synth::ui::Setting& row, const std::string& text,
                       const synth::ui::HotkeyBinding*, Live, synth::config::Config& out) {
        synth::config::detail::apply(current, row.section, row.key, text);
        out = current;
        return {};
    }
    template<class Live>
    std::string commit_extended(const synth::ui::ExtendedSetting& row, double value, Live,
                                std::map<std::string, double>& out) {
        extended[std::string{row.section} + "." + std::string{row.key}] = value;
        out = extended;
        return {};
    }
    template<class Live>
    synth::ui::PrismaSettings::ServerReply server_call(std::string_view target, std::string_view body, Live) {
        last_server_target = std::string{target};
        last_server_body = std::string{body};
        return {true, 200, server_response};
    }
};

void test_p5_prisma_settings_extended_and_server_proxy() {
    using namespace synth::ui;
    namespace json = synth::json;

    const PrismaSettings::PageToken page{7, 2};
    PrismaSettings settings{page, true};
    ExtendedStubPrismaSettingsStore store{};
    auto live = [&]() -> std::optional<PrismaSettings::PageToken> { return page; };

    // 1. Initial snapshot includes all 22 extended settings.
    const auto initRaw = settings.dispatch("", store, live, true);
    CHECK(!initRaw.empty());
    const auto initDoc = json::parse(initRaw);
    CHECK(initDoc.find("outcome")->as_string() == "ok");
    const auto* extObj = initDoc.find("extended");
    CHECK(extObj != nullptr && extObj->is_object() && extObj->as_object().size() == extended_settings.size());
    CHECK(extObj->find("AutoActivate.Humanoids")->as_double() == 0.0);
    CHECK(extObj->find("Seat.SearchRadius")->as_double() == 1500.0);
    CHECK(extObj->find("Perception.Enabled")->as_bool() == true);

    // 2. setExt persists an extended MCM setting and increments revision.
    const auto setExtRaw = settings.dispatch(
        R"({"schema":1,"opening":"7","generation":"2","request":1,"revision":"1","op":"setExt","setting":"AutoActivate.Synths","value":1})",
        store, live, true);
    const auto setExtDoc = json::parse(setExtRaw);
    CHECK(setExtDoc.find("outcome")->as_string() == "ok");
    CHECK(setExtDoc.find("revision")->as_string() == "2");
    CHECK(setExtDoc.find("extended")->find("AutoActivate.Synths")->as_double() == 1.0);

    // 3. Cross-table hotkey conflict: bind core Hotkeys.TalkToNPC to scan 35 (H), then reject Hotkeys.ConfigureNpc = 35.
    const auto bindCoreRaw = settings.dispatch(
        R"({"schema":1,"opening":"7","generation":"2","request":2,"revision":"2","op":"set","setting":"Hotkeys.TalkToNPC","value":35})",
        store, live, true);
    CHECK(json::parse(bindCoreRaw).find("outcome")->as_string() == "ok");

    const auto conflictRaw = settings.dispatch(
        R"({"schema":1,"opening":"7","generation":"2","request":3,"revision":"3","op":"setExt","setting":"Hotkeys.ConfigureNpc","value":35})",
        store, live, true);
    const auto conflictDoc = json::parse(conflictRaw);
    CHECK(conflictDoc.find("outcome")->as_string() == "error");
    CHECK(conflictDoc.find("code")->as_string() == "conflict");

    // 4. defaultExt restores declared default.
    const auto resetExtRaw = settings.dispatch(
        R"({"schema":1,"opening":"7","generation":"2","request":4,"revision":"4","op":"defaultExt","setting":"AutoActivate.Synths"})",
        store, live, true);
    const auto resetExtDoc = json::parse(resetExtRaw);
    CHECK(resetExtDoc.find("outcome")->as_string() == "ok");
    CHECK(resetExtDoc.find("extended")->find("AutoActivate.Synths")->as_double() == 0.0);

    // 5. Server proxy op routes to /api/v1/settings/catalog, increments revision, and returns parsed serverData.
    const auto srvRaw = settings.dispatch(
        R"({"schema":1,"opening":"7","generation":"2","request":5,"revision":"5","op":"server","payload":{"op":"profile.presets"}})",
        store, live, true);
    const auto srvDoc = json::parse(srvRaw);
    CHECK(srvDoc.find("outcome")->as_string() == "ok");
    CHECK(srvDoc.find("revision")->as_string() == "6");
    CHECK(srvDoc.find("op")->as_string() == "server");
    CHECK(store.last_server_target == "/api/v1/settings/catalog");
    CHECK(srvDoc.find("serverData")->find("presets")->as_array().size() == 1);
}

void test_p2_c2_plugin_sync_external_api_v5_and_allowlist() {
    using namespace synth;

    // 1. PluginSync snapshot caching, diffing, 4 KiB key-boundary cap, and typed readers.
    auto& sync = PluginSync::get();
    sync.reset_for_test();

    const auto baseline = json::parse(R"({
        "ok": true,
        "status": {
            "sample-mod": {"enabled": true, "state": "enabled", "version": "1.2.0"},
            "off-mod": {"enabled": false, "state": "disabled", "version": "0.9.0"}
        },
        "settings": {
            "sample-mod": {
                "greeting": "Howdy",
                "max_lines": 5,
                "chance": 0.75,
                "active": true,
                "str_bool": "true"
            },
            "off-mod": {
                "mode": "quiet"
            }
        }
    })");
    // Baseline snapshot establishes cache without firing spurious SettingsChanged events.
    CHECK(sync.apply_sync_snapshot(baseline).empty());
    CHECK(sync.has_snapshot());
    CHECK(sync.plugin_version("sample-mod") == "1.2.0");
    CHECK(sync.plugin_version("SAMPLE-MOD") == "1.2.0");
    CHECK(sync.is_plugin_enabled("sample-mod"));
    CHECK(sync.is_plugin_enabled("sample-mod", "1.2.0"));
    CHECK(sync.is_plugin_enabled("sample-mod", "1.1.9"));
    CHECK(!sync.is_plugin_enabled("sample-mod", "1.3.0"));
    CHECK(!sync.is_plugin_enabled("off-mod"));
    CHECK(sync.plugin_setting("sample-mod", "greeting") == "Howdy");
    CHECK(sync.plugin_setting("sample-mod", "MAX_LINES") == "5");
    CHECK(sync.plugin_setting("sample-mod", "active") == "true");
    CHECK(sync.plugin_setting("sample-mod", "secret_key").empty());
    CHECK(sync.plugin_setting_int("sample-mod", "max_lines", -1) == 5);
    CHECK(sync.plugin_setting_int("sample-mod", "chance", -1) == -1);
    CHECK(sync.plugin_setting_int("sample-mod", "missing", 99) == 99);
    CHECK(sync.plugin_setting_float("sample-mod", "chance", 0.0f) == 0.75f);
    CHECK(sync.plugin_setting_float("sample-mod", "max_lines", 0.0f) == 5.0f);
    CHECK(sync.plugin_setting_float("sample-mod", "greeting", 1.5f) == 1.5f);
    CHECK(sync.plugin_setting_bool("sample-mod", "active", false) == true);
    CHECK(sync.plugin_setting_bool("sample-mod", "str_bool", false) == false);
    CHECK(sync.plugin_setting_bool("sample-mod", "max_lines", false) == false);

    // Second snapshot changes enabled plugin's settings AND disabled plugin's settings:
    // only the enabled plugin produces a SettingsChanged notification.
    const auto updated = json::parse(R"({
        "ok": true,
        "status": {
            "sample-mod": {"enabled": true, "state": "enabled", "version": "1.2.0"},
            "off-mod": {"enabled": false, "state": "disabled", "version": "0.9.0"}
        },
        "settings": {
            "sample-mod": {
                "greeting": "Hello",
                "max_lines": 8,
                "chance": 0.75,
                "active": false,
                "str_bool": "true"
            },
            "off-mod": {
                "mode": "loud"
            }
        }
    })");
    const auto notes = sync.apply_sync_snapshot(updated);
    CHECK(notes.size() == 1);
    CHECK(notes[0].plugin_id == "sample-mod");
    CHECK(notes[0].snake_id == "sample_mod");
    CHECK(notes[0].event_name == "SYNTH_Plugin_sample_mod_SettingsChanged");
    CHECK(notes[0].changed_count == 3);
    CHECK(notes[0].changed_csv == "active,greeting,max_lines");

    // 4 KiB comma-joined key boundary truncation check.
    {
        json::Value::Object many_settings;
        for (int i = 0; i < 120; ++i) {
            std::string key = "setting_key_with_long_name_for_cap_test_" + std::to_string(1000 + i);
            many_settings.emplace_back(std::move(key), std::int64_t{i});
        }
        json::Value::Object st_obj;
        json::Value::Object entry;
        entry.emplace_back("enabled", true);
        entry.emplace_back("state", std::string{"enabled"});
        entry.emplace_back("version", std::string{"1.2.0"});
        st_obj.emplace_back("sample-mod", json::Value{std::move(entry)});
        json::Value::Object settings_root;
        settings_root.emplace_back("sample-mod", json::Value{std::move(many_settings)});
        json::Value::Object snap;
        snap.emplace_back("status", json::Value{std::move(st_obj)});
        snap.emplace_back("settings", json::Value{std::move(settings_root)});
        const auto capped = sync.apply_sync_snapshot(json::Value{std::move(snap)});
        CHECK(capped.size() == 1);
        CHECK(capped[0].changed_count >= 120);
        CHECK(capped[0].changed_csv.size() <= PluginSync::kMaxSettingsChangedBytes);
        CHECK(!capped[0].changed_csv.empty() && capped[0].changed_csv.back() != ',');
    }

    // Restore clean baseline state for V5 API tests.
    sync.reset_for_test();
    CHECK(sync.apply_sync_snapshot(baseline).empty());

    // 2. SynthExternalAPIV5 ABI, getters, and listener registration/dispatch.
    const auto* v1 = SYNTH_GetExternalAPI(SYNTH_EXTERNAL_API_VERSION_1);
    const auto* v4 = reinterpret_cast<const SynthExternalAPIV4*>(SYNTH_GetExternalAPI(SYNTH_EXTERNAL_API_VERSION_4));
    const auto* v5_raw = SYNTH_GetExternalAPI(SYNTH_EXTERNAL_API_VERSION_5);
    CHECK(v5_raw && v5_raw->version == SYNTH_EXTERNAL_API_VERSION_5 && v5_raw->size == sizeof(SynthExternalAPIV5));
    const auto* v5 = reinterpret_cast<const SynthExternalAPIV5*>(v5_raw);
    CHECK(v5->get_epoch == v1->get_epoch && v5->submit == v1->submit);
    CHECK(v5->set_locked == v4->set_locked && v5->is_locked == v4->is_locked);

    char buf[64]{};
    CHECK(v5->get_plugin_version("sample-mod", buf, sizeof(buf)) == 5 && std::string_view{buf} == "1.2.0");
    CHECK(v5->get_plugin_version("sample-mod", buf, 3) == 0);
    CHECK(v5->is_plugin_enabled("sample-mod", "1.2.0") == 1u);
    CHECK(v5->is_plugin_enabled("sample-mod", "2.0.0") == 0u);
    CHECK(v5->is_plugin_enabled("off-mod", nullptr) == 0u);
    CHECK(v5->get_plugin_setting("sample-mod", "greeting", buf, sizeof(buf)) == 5 && std::string_view{buf} == "Howdy");
    CHECK(v5->get_plugin_setting_int("sample-mod", "max_lines", -1) == 5);
    CHECK(v5->get_plugin_setting_float("sample-mod", "chance", 0.0f) == 0.75f);
    CHECK(v5->get_plugin_setting_bool("sample-mod", "active", 0u) == 1u);
    CHECK(v5->get_plugin_setting_bool("sample-mod", "str_bool", 0u) == 0u);

    struct ListenerCapture {
        int calls{0};
        std::string last_event;
        std::string last_csv;
        std::uint32_t last_count{0};
    } capture;
    auto cb = [](const SynthPluginSettingsChangedV5* ev, void* ctx) {
        auto* cap = static_cast<ListenerCapture*>(ctx);
        if (!ev || ev->size != sizeof(SynthPluginSettingsChangedV5)) return;
        ++cap->calls;
        cap->last_event = ev->event_name ? ev->event_name : "";
        cap->last_csv = ev->changed_csv ? ev->changed_csv : "";
        cap->last_count = ev->changed_count;
    };
    CHECK(v5->register_settings_listener("BAD ID", cb, &capture) == SYNTH_EXTERNAL_INVALID);
    CHECK(v5->register_settings_listener("sample-mod", cb, &capture) == SYNTH_EXTERNAL_ACCEPTED);
    CHECK(v5->register_settings_listener("sample-mod", cb, &capture) == SYNTH_EXTERNAL_INVALID);
    (void)sync.apply_sync_snapshot(updated);
    for (const auto& note : sync.take_pending_notifications()) sync.dispatch_listeners(note);
    CHECK(capture.calls == 1);
    CHECK(capture.last_event == "SYNTH_Plugin_sample_mod_SettingsChanged");
    CHECK(capture.last_csv == "active,greeting,max_lines");
    CHECK(capture.last_count == 3);
    CHECK(v5->unregister_settings_listener(cb, &capture) == SYNTH_EXTERNAL_ACCEPTED);
    CHECK(v5->unregister_settings_listener(cb, &capture) == SYNTH_EXTERNAL_INVALID);
    sync.reset_for_test();

    // 3. ModEvents anti-spoofing: SettingsChanged / settings_changed / settingschanged are rejected.
    auto& mod_events = ModEvents::get();
    mod_events.resetForTest();
    mod_events.open(1);
    CHECK(mod_events.submit("mymod", "SettingsChanged", "spoofed") == ModEvents::INVALID);
    CHECK(mod_events.submit("mymod", "settingschanged", "spoofed") == ModEvents::INVALID);
    CHECK(mod_events.submit("mymod", "settings_changed", "spoofed") == ModEvents::INVALID);
    CHECK(mod_events.submit("mymod", "normal_event", "valid context line") == ModEvents::ACCEPTED);
    mod_events.resetForTest();

    // 4. Flat server page URL allowlist: serverplugins removed, plugin web pages allowed, traversal rejected.
    CHECK(ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/"));
    CHECK(ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/configuration?tab=settings"));
    CHECK(!ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/configuration?tab=serverplugins"));
    CHECK(ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/plugin/my-mod/web/index.php?synth_embed=1"));
    CHECK(ui::is_frameable_server_page_url("https://synth.local:8443/synth/ui/extensions/my-mod/web/sub/page.html?synth_embed=1"));
    CHECK(!ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/plugin/my-mod/web/index.php"));
    CHECK(!ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/plugin/my-mod/web/../secret.php?synth_embed=1"));
    CHECK(!ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/plugin/BAD/web/index.php?synth_embed=1"));
    // Player and Player Diary in-game routes with optional playthrough query.
    CHECK(ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/configuration?tab=player#player-character"));
    CHECK(ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/configuration?tab=player&ingame=1"));
    CHECK(ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/configuration?tab=player&ingame=1&diary=1"));
    CHECK(ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/configuration?tab=player&ingame=1&playthrough=pt-1234"));
    CHECK(ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/configuration?tab=player&ingame=1&diary=1&playthrough=pt-1234"));
    CHECK(!ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/configuration?tab=player&ingame=1&playthrough=../bad"));
}

void test_p3_c1_client_polish_and_lifecycle() {
    using namespace synth;

    // 1. ConnectionNotice names BaseUrl (Server Address) and SYNTH_custom.ini / SYNTH.ini with zero upstream leakage.
    {
        const std::string_view unreachable{client::ConnectionNotice::unreachable};
        const std::string_view still_down{client::ConnectionNotice::still_down};
        for (const auto msg : {unreachable, still_down}) {
            CHECK(msg.find("BaseUrl") != std::string_view::npos);
            CHECK(msg.find("Server Address") != std::string_view::npos);
            CHECK(msg.find("SYNTH_custom.ini") != std::string_view::npos);
            CHECK(msg.find("SYNTH.ini") != std::string_view::npos);
            CHECK(msg.find("ApiUrl") == std::string_view::npos);
            CHECK(msg.find("chim.ini") == std::string_view::npos);
            CHECK(msg.find("SKSE") == std::string_view::npos);
        }
    }

    // 2. MenuBridgeCodec advertises and routes 'plugins' (not leftover 'serverPlugins').
    {
        using Codec = client::MenuBridgeCodec;
        using Host = Codec::HostAction;
        using core::ActorSnapshot;
        using core::Game;
        using core::RuntimeGeneration;
        using core::RuntimeSnapshot;
        using core::RuntimeVariant;
        using core::SceneIdentity;
        using core::UnitVector3;
        using core::WorldPose;
        using core::WorldState;

        const auto gen = RuntimeGeneration::from_value(77);
        core::CancellationSource owner{gen};
        ActorSnapshot player{0x14, "Nate", {0, 0, 0}, "Fallout4.esm", "save-p3"};
        ActorSnapshot npc{0x1A4D7, "Preston", {10, 0, 0}, "Fallout4.esm", "save-p3", true};
        WorldState world{"Sanctuary", "SanctuaryExt", "Commonwealth", "Clear", false, 100,
                         SceneIdentity{0x100, 0x3C, "Fallout4.esm", "Fallout4.esm"}};
        WorldPose pose{{0, 0, 0}, UnitVector3::from({0, 1, 0}), UnitVector3::from({0, 0, 1})};
        RuntimeSnapshot scene{Game::fallout4, RuntimeVariant::flat, gen, 1, core::SnapshotClock::now(),
                              pose, std::nullopt, std::nullopt, std::nullopt, std::move(player), {npc}, 100, world};
        const std::array<Codec::Row, 1> rows{{{0x1A4D7, "Preston", "Companion", true}}};

        Codec codec;
        CHECK(codec.ready(R"({"version":1,"page":"1-2-3-4","action":"ready","nonce":"n1"})", "n1"));
        Codec::Permissions perms{};
        perms.chat = true;
        perms.dashboard = true;
        const auto opened = codec.open(scene, owner.token(), "tok-p3", rows, perms, true);
        CHECK(!opened.empty());
        const auto parsed = json::parse(opened);
        const auto& caps = parsed.find("capabilities")->as_array();
        const auto has_cap = [&](std::string_view cap) {
            return std::ranges::any_of(caps, [&](const auto& v) { return v.is_string() && v.as_string() == cap; });
        };
        CHECK(has_cap("plugins"));
        CHECK(!has_cap("serverPlugins"));

        const auto serial = codec.opening().serial;
        const auto make_cmd = [&](std::string_view action, std::uint64_t req) {
            return std::string{R"({"version":1,"page":"1-2-3-4","token":"tok-p3","generation":"77","opening":")"} +
                std::to_string(serial) + R"(","request":)" + std::to_string(req) +
                R"(,"action":")" + std::string{action} + R"("})";
        };
        // Legacy 'serverPlugins' is refused without closing the opening.
        const auto legacy = codec.command(scene, make_cmd("serverPlugins", 1));
        CHECK(legacy.host == Host::none && !legacy.closed);
        // Renamed 'plugins' routes to HostAction::plugins and closes the opening.
        const auto renamed = codec.command(scene, make_cmd("plugins", 2));
        CHECK(renamed.host == Host::plugins && renamed.closed);
    }

    // 3. PluginSync::clear_cache() clears snapshot, settings, status, and pending notifications
    //    while preserving registered native listeners, and re-baselines cleanly on the next snapshot.
    {
        auto& sync = PluginSync::get();
        sync.reset_for_test();
        int listener_calls = 0;
        auto cb = [](const SynthPluginSettingsChangedV5*, void* ctx) {
            ++(*static_cast<int*>(ctx));
        };
        CHECK(sync.register_listener("sample-mod", cb, &listener_calls) == SYNTH_EXTERNAL_ACCEPTED);

        const auto snap1 = json::parse(R"({
            "ok": true,
            "status": {"sample-mod": {"enabled": true, "state": "enabled", "version": "1.0.0"}},
            "settings": {"sample-mod": {"greeting": "Hi"}}
        })");
        const auto snap2 = json::parse(R"({
            "ok": true,
            "status": {"sample-mod": {"enabled": true, "state": "enabled", "version": "1.0.0"}},
            "settings": {"sample-mod": {"greeting": "Bye"}}
        })");
        CHECK(sync.apply_sync_snapshot(snap1).empty());
        CHECK(sync.has_snapshot());
        CHECK(sync.apply_sync_snapshot(snap2).size() == 1);
        CHECK(sync.plugin_setting("sample-mod", "greeting") == "Bye");

        // Clear cache on session retirement / BaseUrl change / save load.
        const auto stale_epoch = sync.cache_epoch();
        sync.clear_cache();
        const auto fresh_epoch = sync.cache_epoch();
        CHECK(fresh_epoch > stale_epoch);
        CHECK(!sync.has_snapshot());
        CHECK(!sync.is_plugin_enabled("sample-mod"));
        CHECK(sync.plugin_version("sample-mod").empty());
        CHECK(sync.plugin_setting("sample-mod", "greeting").empty());
        CHECK(sync.take_pending_notifications().empty());

        // An in-flight worker from before clear_cache() cannot repopulate the cache with a stale epoch.
        CHECK(sync.apply_sync_snapshot(snap2, stale_epoch).empty());
        CHECK(!sync.has_snapshot());
        CHECK(!sync.is_plugin_enabled("sample-mod"));
        CHECK(sync.plugin_setting("sample-mod", "greeting").empty());

        // First snapshot with the current epoch establishes a fresh baseline (no spurious diff),
        // while the registered listener remains active for subsequent changes.
        CHECK(sync.apply_sync_snapshot(snap1, fresh_epoch).empty());
        CHECK(sync.has_snapshot());
        CHECK(sync.plugin_setting("sample-mod", "greeting") == "Hi");
        CHECK(sync.apply_sync_snapshot(snap2, fresh_epoch).size() == 1);
        for (const auto& note : sync.take_pending_notifications()) sync.dispatch_listeners(note);
        CHECK(listener_calls == 1);
        sync.reset_for_test();
    }
}

void test_fo11_merchant_stock() {
    using namespace synth;

    // 1. Capabilities: offered on Flat and VR only in the 256-capability tail.
#if defined(_WIN32)
    {
        const auto flat_128 = client::ContextPublication::capabilities(core::RuntimeVariant::flat, false, false, false);
        const auto vr_128 = client::ContextPublication::capabilities(core::RuntimeVariant::vr, false, false, false);
        CHECK(std::ranges::find(flat_128, "context.merchant_stock.v1") == flat_128.end());
        CHECK(std::ranges::find(vr_128, "context.merchant_stock.v1") == vr_128.end());

        const auto flat_256 = client::ContextPublication::capabilities(
            core::RuntimeVariant::flat, false, false, false, false, false, false, false, false, false,
            false, false, false, false, false, false, false, false, false, false, false, false, false, false, 256);
        const auto vr_256 = client::ContextPublication::capabilities(
            core::RuntimeVariant::vr, false, false, false, false, false, false, false, false, false,
            false, false, false, false, false, false, false, false, false, false, false, false, false, false, 256);
        CHECK(std::ranges::find(flat_256, "context.merchant_stock.v1") != flat_256.end());
        CHECK(std::ranges::find(vr_256, "context.merchant_stock.v1") != vr_256.end());
    }
#endif

    // 2. Normalization: Bottlecaps separation, deduplication, value*min(count,5) sorting, 24-item cap + partial flag.
    {
        std::vector<core::RawMerchantItem> raw;
        raw.push_back({0x0000000F, "Fallout4.esm", "Bottlecap", 35, 300, 1});
        raw.push_back({0x0000000F, "fallout4.esm", "Bottlecap", 35, 125, 1});
        // Duplicate Stimpak stacks merge into count=7, value=48.
        raw.push_back({0x00023736, "Fallout4.esm", "Stimpak", 48, 3, 40});
        raw.push_back({0x00023736, "Fallout4.esm", "Stimpak", 48, 4, 48});
        // High-value weapon: score = 200 * min(2, 5) = 400 (ranks ahead of Stimpak 48 * 5 = 240).
        raw.push_back({0x0009983B, "Fallout4.esm", "Laser Rifle", 43, 2, 200});
        // Add 25 more distinct low-value items to force truncation to 24.
        for (std::uint32_t i = 0; i < 25; ++i) {
            raw.push_back({0x00010000U + i, "Fallout4.esm", "Scrap " + std::to_string(i), 35, 1, 5});
        }
        const auto stock = core::build_merchant_stock(
            0x00002F06U, "Fallout4.esm", "save-a", "Arturo Rodriguez", raw, false);
        CHECK(stock.caps == 425U);
        CHECK(stock.observation == "partial");
        CHECK(stock.items.size() == 24U);
        CHECK(stock.items[0].display_name == "Laser Rifle");
        CHECK(stock.items[0].count == 2U);
        CHECK(stock.items[1].display_name == "Stimpak");
        CHECK(stock.items[1].count == 7U);
        CHECK(stock.items[1].value == 48U);
        // Bottlecaps must never appear in items.
        CHECK(std::ranges::none_of(stock.items, [](const auto& row) { return row.form_id == "0x0000000F"; }));
    }

    // 3. Bounds clamping: caps <= 10M, count <= 99999, value <= 1M, name <= 128 bytes.
    {
        std::vector<core::RawMerchantItem> raw;
        raw.push_back({0x0000000F, "Fallout4.esm", "Bottlecap", 35, 25'000'000U, 1});
        raw.push_back({0x00023736, "Fallout4.esm", std::string(180, 'X'), 48, 500'000U, 5'000'000U});
        const auto stock = core::build_merchant_stock(
            0x00002F06U, "Fallout4.esm", "save-a", "Arturo", raw, false);
        CHECK(stock.caps == 10'000'000U);
        CHECK(stock.observation == "complete");
        CHECK(stock.items.size() == 1U);
        CHECK(stock.items[0].display_name.size() == 128U);
        CHECK(stock.items[0].count == 99'999U);
        CHECK(stock.items[0].value == 1'000'000U);
    }

    // 4. Cache TTL, playthrough/lifetime isolation, and clear() across save loads.
    {
        core::MerchantStockCache<> cache;
        const auto t0 = std::chrono::steady_clock::now();
        const auto snap = core::build_merchant_stock(0x00002F06U, "Fallout4.esm", "save-a", "Arturo", {}, false);
        cache.store(snap, 1ULL, t0);
        CHECK(cache.is_fresh(0x00002F06U, "save-a", 1ULL, t0 + std::chrono::seconds{2}));
        CHECK(!cache.is_fresh(0x00002F06U, "save-a", 1ULL, t0 + std::chrono::seconds{6}));
        CHECK(!cache.is_fresh(0x00002F06U, "save-b", 1ULL, t0 + std::chrono::seconds{1}));
        CHECK(!cache.is_fresh(0x00002F06U, "save-a", 2ULL, t0 + std::chrono::seconds{1}));
        CHECK(cache.get_for_playthrough("save-a", 1ULL).has_value());
        CHECK(!cache.get_for_playthrough("save-b", 1ULL).has_value());
        CHECK(!cache.get_for_playthrough("save-a", 2ULL).has_value());
        cache.clear();
        CHECK(!cache.get_for_playthrough("save-a", 1ULL).has_value());
    }

    // 5. Codec round-trip and strict rejection cases.
    {
        const protocol_native::EventContext ctx{
            "session-ms-1", "req-ms-1", "turn-ms-1", "flat", "0.1.0", "1.11.240", 1,
            {"context.actor_identity", "context.merchant_stock.v1"}, 2, 0};
        const protocol_native::Identity player{"0x00000014", "Fallout4.esm", "save-001", "Sole Survivor"};
        const protocol_native::Identity arturo{"0x00002F06", "Fallout4.esm", "save-001", "Arturo Rodriguez"};
        protocol_native::MerchantStock ms;
        ms.actor = arturo;
        ms.caps = 310;
        ms.observation = "complete";
        ms.items.push_back({"0x0009983B", "Fallout4.esm", "Laser Rifle", 43, 2, 145});

        const auto wire = protocol_native::encode_context(
            ctx, "save-001", 1, player, arturo, {arturo}, {}, std::nullopt, {}, {}, {}, std::nullopt,
            {}, {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt, {},
            std::nullopt, {}, std::nullopt, std::nullopt, ms);
        const auto parsed = json::parse(wire);
        const auto& payload = protocol_native::required(parsed, "payload");
        const auto& block = protocol_native::required(payload, "merchant_stock");
        CHECK(protocol_native::integer(block, "caps") == 310ULL);
        CHECK(protocol_native::text(block, "observation") == "complete");
        CHECK(protocol_native::required(block, "items").as_array().size() == 1U);

        // Reject missing capability.
        auto no_cap = ctx;
        no_cap.capabilities = {"context.actor_identity"};
        bool threw = false;
        try {
            (void)protocol_native::encode_context(
                no_cap, "save-001", 1, player, arturo, {arturo}, {}, std::nullopt, {}, {}, {}, std::nullopt,
                {}, {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt, {},
                std::nullopt, {}, std::nullopt, std::nullopt, ms);
        } catch (const std::invalid_argument&) { threw = true; }
        CHECK(threw);

        // Reject unpresent merchant actor (not in audience or actor_states).
        threw = false;
        try {
            (void)protocol_native::encode_context(
                ctx, "save-001", 1, player, std::nullopt, {}, {}, std::nullopt, {}, {}, {}, std::nullopt,
                {}, {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt, {},
                std::nullopt, {}, std::nullopt, std::nullopt, ms);
        } catch (const std::invalid_argument&) { threw = true; }
        CHECK(threw);

        // Reject bottlecaps in items.
        auto bad_caps = ms;
        bad_caps.items.push_back({"0x0000000F", "Fallout4.esm", "Bottlecap", 35, 10, 1});
        threw = false;
        try {
            (void)protocol_native::encode_context(
                ctx, "save-001", 1, player, arturo, {arturo}, {}, std::nullopt, {}, {}, {}, std::nullopt,
                {}, {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt, {},
                std::nullopt, {}, std::nullopt, std::nullopt, bad_caps);
        } catch (const std::invalid_argument&) { threw = true; }
        CHECK(threw);

        // Reject duplicate item.
        auto dup = ms;
        dup.items.push_back(ms.items.front());
        threw = false;
        try {
            (void)protocol_native::encode_context(
                ctx, "save-001", 1, player, arturo, {arturo}, {}, std::nullopt, {}, {}, {}, std::nullopt,
                {}, {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt, {},
                std::nullopt, {}, std::nullopt, std::nullopt, dup);
        } catch (const std::invalid_argument&) { threw = true; }
        CHECK(threw);
    }

    // 6. SynthClient init grant negotiation for merchant_stock (Flat and VR).
    for (const auto& [variant, rt_ver] : {std::pair{"flat", "1.11.240"}, std::pair{"vr", "1.2.72"}}) {
        struct MsWire final : client::IHttpTransport {
            std::string variant;
            bool grant{};
            MsWire(std::string v, bool g) : variant{std::move(v)}, grant{g} {}
            client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
                const auto req = json::parse(request.body);
                const auto req_id = protocol_native::text(req, "request_id");
                const auto turn_id = protocol_native::text(req, "turn_id");
                const auto g = protocol_native::integer(req, "generation");
                auto mk = [&](std::string type, std::string id, json::Value payload) {
                    return json::write(json::Value{protocol_native::object({
                        {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                        {"type", std::move(type)}, {"line_id", std::move(id)},
                        {"request_id", req_id}, {"turn_id", turn_id},
                        {"generation", g}, {"game", "fo4"}, {"runtime_variant", variant},
                        {"payload", std::move(payload)}, {"context_sequence", std::uint64_t{0}}
                    })}) + "\n";
                };
                auto status = protocol_native::object({{"code", "init_accepted"}});
                if (grant) status.emplace_back("merchant_stock", true);
                std::string resp = mk("response_start", req_id + ":s",
                    json::Value{protocol_native::object({{"server_version", "0.1.0"}})});
                resp += mk("status", req_id + ":st", json::Value{std::move(status)});
                resp += mk("response_end", req_id + ":e", json::Value{protocol_native::object({{"status", "complete"}})});
                return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(resp)}};
            }
            void cancel_all() noexcept override {}
        };
        MsWire wire_granted{variant, true};
        client::SynthClient granted_client{wire_granted, client::SessionOptions{
            .runtime_session_id = "session:ms:grant",
            .runtime_variant = variant,
            .client_version = "0.1.0",
            .runtime_version = rt_ver,
            .capabilities = {"dialogue.text", "context.merchant_stock.v1"},
            .protocol_version = 2}};
        CHECK(granted_client.initialize(1, false).status == client::RequestStatus::complete);
        CHECK(granted_client.merchant_stock_ready());

        MsWire wire_denied{variant, false};
        client::SynthClient denied_client{wire_denied, client::SessionOptions{
            .runtime_session_id = "session:ms:deny",
            .runtime_variant = variant,
            .client_version = "0.1.0",
            .runtime_version = rt_ver,
            .capabilities = {"dialogue.text", "context.merchant_stock.v1"},
            .protocol_version = 2}};
        CHECK(denied_client.initialize(1, false).status == client::RequestStatus::complete);
        CHECK(!denied_client.merchant_stock_ready());
    }
}

void test_fo12_power_armor_detail_and_player_stats() {
    using namespace synth;

    // 1. Capability advertisement gating: both in 256 tail; power_armor_detail on Flat+VR, player_stats Flat-only.
#if defined(_WIN32)
    {
        const auto flat_128 = client::ContextPublication::capabilities(
            core::RuntimeVariant::flat, false, false, false, false, false, false, false, false, false,
            false, false, false, false, false, false, false, false, false, false, false, false, false, false, 128);
        const auto vr_128 = client::ContextPublication::capabilities(
            core::RuntimeVariant::vr, false, false, false, false, false, false, false, false, false,
            false, false, false, false, false, false, false, false, false, false, false, false, false, false, 128);
        CHECK(std::ranges::find(flat_128, "context.power_armor_detail.v1") == flat_128.end());
        CHECK(std::ranges::find(vr_128, "context.power_armor_detail.v1") == vr_128.end());
        CHECK(std::ranges::find(flat_128, "context.player_stats.v1") == flat_128.end());
        CHECK(std::ranges::find(vr_128, "context.player_stats.v1") == vr_128.end());

        const auto flat_256 = client::ContextPublication::capabilities(
            core::RuntimeVariant::flat, false, false, false, false, false, false, false, false, false,
            false, false, false, false, false, false, false, false, false, false, false, false, false, false, 256);
        const auto vr_256 = client::ContextPublication::capabilities(
            core::RuntimeVariant::vr, false, false, false, false, false, false, false, false, false,
            false, false, false, false, false, false, false, false, false, false, false, false, false, false, 256);
        CHECK(std::ranges::find(flat_256, "context.power_armor_detail.v1") != flat_256.end());
        CHECK(std::ranges::find(vr_256, "context.power_armor_detail.v1") != vr_256.end());
        CHECK(std::ranges::find(flat_256, "context.player_stats.v1") != flat_256.end());
        // VR cleanly gates off context.player_stats.v1 until MiscStatManager/PipboyDataManager ABI is verified.
        CHECK(std::ranges::find(vr_256, "context.player_stats.v1") == vr_256.end());
    }
#endif

    // 2. Power Armor normalizer: full T-60 BoS suit with 1 broken, 1 damaged, low core, and frame exclusion.
    {
        std::vector<core::RawPowerArmorPiece> pieces{
            {0x0003E577U, (1U << 3), "Power Armor Frame", "Armor_Power_Frame", std::nullopt, {}},
            {0x00140C4AU, (1U << 0), "T-60b Helm", "PA_T60_Helm", 1.0F, {"mod_PA_Material_BoS_Paladin"}},
            {0x00140C42U, (1U << 11), "T-60b Torso", "PA_T60_Torso", 0.35F, {"Brotherhood of Steel Paladin Paint"}},
            {0x00140C3DU, (1U << 12), "T-60b Left Arm", "PA_T60_ArmLeft", std::nullopt, {"Brotherhood of Steel Paladin Paint"}},
            {0x00140C45U, (1U << 13), "T-60b Right Arm", "PA_T60_ArmRight", 0.9F, {}},
            {0x00140C49U, (1U << 14), "T-60b Left Leg", "PA_T60_LegLeft", 0.0F, {}},
            {0x00140C3FU, (1U << 15), "T-60b Right Leg", "PA_T60_LegRight", 0.75F, {}},
        };
        const auto pa = core::build_power_armor_detail("save-a", pieces, 14.2, 3U, false);
        CHECK(pa.observation == "complete");
        CHECK(pa.suit_model == std::optional<std::string>{"T-60"});
        CHECK(pa.paint == std::optional<std::string>{"Brotherhood of Steel"});
        CHECK(pa.fusion_core_percent == std::optional<std::uint8_t>{14});
        CHECK(pa.fusion_cores_carried == std::optional<std::uint16_t>{3});
        CHECK(pa.equipped_pieces == 5U);
        CHECK(pa.broken_pieces == (std::vector<std::string>{"left_leg"}));
        CHECK(pa.damaged_pieces == (std::vector<std::string>{"torso"}));
    }

    // 3. Power Armor bare frame, mixed models, partial degradation, and cache isolation.
    {
        const auto bare = core::build_power_armor_detail("save-a", {}, std::nullopt, std::nullopt, false);
        CHECK(bare.observation == "partial");
        CHECK(bare.suit_model == std::optional<std::string>{"Power Armor Frame"});
        CHECK(!bare.paint.has_value());
        CHECK(!bare.fusion_core_percent.has_value());
        CHECK(!bare.fusion_cores_carried.has_value());
        CHECK(bare.equipped_pieces == 0U);

        std::vector<core::RawPowerArmorPiece> mixed{
            {0x00140C42U, (1U << 11), "T-60 Torso", "PA_T60_Torso", 1.0F, {"Atom Cats Paint"}},
            {0x00140C3DU, (1U << 12), "T-60 Left Arm", "PA_T60_ArmLeft", 1.0F, {}},
            {0x00154AC5U, (1U << 14), "X-01 Left Leg", "PA_X01_LegLeft", 0.25F, {}},
        };
        const auto mix = core::build_power_armor_detail("save-a", mixed, 120.0, 50000U, false);
        CHECK(mix.suit_model == std::optional<std::string>{"T-60 (mixed)"});
        CHECK(mix.paint == std::optional<std::string>{"Atom Cats"});
        CHECK(mix.fusion_core_percent == std::optional<std::uint8_t>{100});
        CHECK(mix.fusion_cores_carried == std::optional<std::uint16_t>{9999});
        CHECK(mix.equipped_pieces == 3U);
        CHECK(mix.damaged_pieces == (std::vector<std::string>{"left_leg"}));

        core::PowerArmorDetailCache<> cache;
        const auto t0 = std::chrono::steady_clock::now();
        cache.store(mix, 1ULL, t0);
        CHECK(cache.is_fresh("save-a", 1ULL, t0 + std::chrono::seconds{1}));
        CHECK(!cache.is_fresh("save-a", 1ULL, t0 + std::chrono::seconds{4}));
        CHECK(!cache.get_for_playthrough("save-b", 1ULL).has_value());
        CHECK(!cache.get_for_playthrough("save-a", 2ULL).has_value());
        cache.clear();
        CHECK(!cache.get_for_playthrough("save-a", 1ULL).has_value());
    }

    // 4. Player Career Misc Stats normalizer, bounds, unknown/negative filtering, and 30s TTL cache.
    {
        std::vector<std::pair<std::string, std::int64_t>> raw{
            {"Locations Discovered", 142},
            {"Quests Completed", 28},
            {"Caravan Games Won", 99},          // dead FNV stat ignored
            {"Locks Picked", -5},               // negative rejected, marks partial
            {"Caps Found", 500'000'000LL},      // clamped to 100M
            {"RadAway Taken", 17},
        };
        const auto built = core::build_player_stats("save-a", raw, false);
        CHECK(built.has_value());
        CHECK(built->observation == "partial");
        CHECK(built->counters.size() == 4U);
        CHECK(built->counters[0] == (std::pair<std::string, std::uint32_t>{"locations_discovered", 142U}));
        CHECK(built->counters[1] == (std::pair<std::string, std::uint32_t>{"quests_completed", 28U}));
        CHECK(built->counters[2] == (std::pair<std::string, std::uint32_t>{"radaway_taken", 17U}));
        CHECK(built->counters[3] == (std::pair<std::string, std::uint32_t>{"caps_found", 100'000'000U}));

        // Empty / all-unknown returns nullopt.
        CHECK(!core::build_player_stats("save-a", {{"Caravan Games Won", 3}}, false).has_value());

        // Complete when all 23 canonical FO4 stats are supplied.
        std::vector<std::pair<std::string, std::int64_t>> all23;
        for (std::size_t i = 0; i < core::player_stat_descriptors.size(); ++i) {
            all23.emplace_back(std::string{core::player_stat_descriptors[i].fo4_name}, static_cast<std::int64_t>(i + 1));
        }
        const auto complete = core::build_player_stats("save-a", all23, false);
        CHECK(complete.has_value());
        CHECK(complete->observation == "complete");
        CHECK(complete->counters.size() == 23U);

        core::PlayerStatsCache<> cache;
        const auto t0 = std::chrono::steady_clock::now();
        cache.store(*complete, 1ULL, t0);
        CHECK(cache.is_fresh("save-a", 1ULL, t0 + std::chrono::seconds{15}));
        CHECK(!cache.is_fresh("save-a", 1ULL, t0 + std::chrono::seconds{31}));
        CHECK(!cache.get_for_playthrough("save-b", 1ULL).has_value());
        CHECK(!cache.get_for_playthrough("save-a", 2ULL).has_value());
        cache.clear();
        CHECK(!cache.get_for_playthrough("save-a", 1ULL).has_value());
    }

    // 5. Codec round-trip and strict rejection cases for power_armor_detail & player_stats.
    {
        const protocol_native::EventContext ctx{
            "session-fo12-1", "req-fo12-1", "turn-fo12-1", "flat", "0.1.0", "1.11.240", 1,
            {"context.actor_identity", "context.power_armor_detail.v1", "context.player_stats.v1"}, 2, 0};
        const protocol_native::Identity player{"0x00000014", "Fallout4.esm", "save-001", "Sole Survivor"};
        protocol_native::PowerArmorDetail pa;
        pa.observation = "complete";
        pa.suit_model = "T-60";
        pa.paint = "Brotherhood of Steel";
        pa.fusion_core_percent = 14;
        pa.fusion_cores_carried = 3;
        pa.equipped_pieces = 5;
        pa.broken_pieces = {"left_leg"};
        pa.damaged_pieces = {"torso"};

        protocol_native::PlayerStats ps;
        ps.observation = "partial";
        ps.counters = {{"locations_discovered", 142U}, {"quests_completed", 28U}};

        const auto wire = protocol_native::encode_context(
            ctx, "save-001", 1, player, std::nullopt, {}, {}, std::nullopt, {}, {}, {}, std::nullopt,
            {}, {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt, {},
            std::nullopt, {}, std::nullopt, std::nullopt, std::nullopt, {}, pa, ps);
        const auto parsed = json::parse(wire);
        const auto& payload = protocol_native::required(parsed, "payload");
        const auto& pa_json = protocol_native::required(payload, "power_armor_detail");
        CHECK(protocol_native::text(pa_json, "suit_model") == "T-60");
        CHECK(protocol_native::integer(pa_json, "fusion_core_percent") == 14ULL);
        const auto& ps_json = protocol_native::required(payload, "player_stats");
        CHECK(protocol_native::integer(protocol_native::required(ps_json, "counters"), "locations_discovered") == 142ULL);

        // Reject broken/damaged overlap.
        auto overlap = pa;
        overlap.damaged_pieces = {"left_leg"};
        bool threw = false;
        try {
            (void)protocol_native::encode_context(
                ctx, "save-001", 1, player, std::nullopt, {}, {}, std::nullopt, {}, {}, {}, std::nullopt,
                {}, {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt, {},
                std::nullopt, {}, std::nullopt, std::nullopt, std::nullopt, {}, overlap, std::nullopt);
        } catch (const std::invalid_argument&) { threw = true; }
        CHECK(threw);

        // Reject unknown player_stats counter.
        protocol_native::PlayerStats bad_ps;
        bad_ps.observation = "partial";
        bad_ps.counters = {{"caravan_games_won", 5U}};
        threw = false;
        try {
            (void)protocol_native::encode_context(
                ctx, "save-001", 1, player, std::nullopt, {}, {}, std::nullopt, {}, {}, {}, std::nullopt,
                {}, {}, {}, {}, std::nullopt, std::nullopt, std::nullopt, std::nullopt, std::nullopt, {},
                std::nullopt, {}, std::nullopt, std::nullopt, std::nullopt, {}, std::nullopt, bad_ps);
        } catch (const std::invalid_argument&) { threw = true; }
        CHECK(threw);
    }

    // 6. SynthClient init grant negotiation: power_armor_detail on Flat+VR, player_stats on Flat only.
    for (const auto& [variant, rt_ver] : {std::pair{"flat", "1.11.240"}, std::pair{"vr", "1.2.72"}}) {
        struct Fo12Wire final : client::IHttpTransport {
            std::string variant;
            Fo12Wire(std::string v) : variant{std::move(v)} {}
            client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
                const auto req = json::parse(request.body);
                const auto req_id = protocol_native::text(req, "request_id");
                const auto turn_id = protocol_native::text(req, "turn_id");
                const auto g = protocol_native::integer(req, "generation");
                auto mk = [&](std::string type, std::string id, json::Value payload) {
                    return json::write(json::Value{protocol_native::object({
                        {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                        {"type", std::move(type)}, {"line_id", std::move(id)},
                        {"request_id", req_id}, {"turn_id", turn_id},
                        {"generation", g}, {"game", "fo4"}, {"runtime_variant", variant},
                        {"payload", std::move(payload)}, {"context_sequence", std::uint64_t{0}}
                    })}) + "\n";
                };
                auto status = protocol_native::object({
                    {"code", "init_accepted"},
                    {"power_armor_detail", true},
                    {"player_stats", true}});
                std::string resp = mk("response_start", req_id + ":s",
                    json::Value{protocol_native::object({{"server_version", "0.1.0"}})});
                resp += mk("status", req_id + ":st", json::Value{std::move(status)});
                resp += mk("response_end", req_id + ":e", json::Value{protocol_native::object({{"status", "complete"}})});
                return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(resp)}};
            }
            void cancel_all() noexcept override {}
        };
        Fo12Wire wire{variant};
        client::SynthClient cli{wire, client::SessionOptions{
            .runtime_session_id = "session:fo12:grant",
            .runtime_variant = variant,
            .client_version = "0.1.0",
            .runtime_version = rt_ver,
            .capabilities = {"dialogue.text", "context.power_armor_detail.v1", "context.player_stats.v1"},
            .protocol_version = 2}};
        CHECK(cli.initialize(1, false).status == client::RequestStatus::complete);
        CHECK(cli.power_armor_detail_ready());
        CHECK(cli.player_stats_ready() == (std::string_view{variant} == "flat"));
    }
}

void test_p5_saves_popups_rollback_uuid_and_confirmation() {
    using namespace synth;
    using namespace synth::core;
    using Kind = synth::adapters::flat_confirmation_view::Kind;

    // 1. flat_confirmation_view::pauses_game(): true for warning kinds, false for gameplay kinds.
    CHECK(synth::adapters::flat_confirmation_view::pauses_game(Kind::version));
    CHECK(synth::adapters::flat_confirmation_view::pauses_game(Kind::incompatible));
    CHECK(synth::adapters::flat_confirmation_view::pauses_game(Kind::connection));
    CHECK(synth::adapters::flat_confirmation_view::pauses_game(Kind::plugin_issues));
    CHECK(!synth::adapters::flat_confirmation_view::pauses_game(Kind::trade));
    CHECK(!synth::adapters::flat_confirmation_view::pauses_game(Kind::payment));
    CHECK(!synth::adapters::flat_confirmation_view::pauses_game(Kind::action));
    CHECK(!synth::adapters::flat_confirmation_view::pauses_game(Kind::rollback));
    CHECK(!synth::adapters::flat_confirmation_view::pauses_game(Kind::rollback_delete));

    // 2. Deterministic legacy save UUID from normalized basename ("synth-save:" + basename) for unstamped saves.
    {
        const auto a1 = deterministic_legacy_save_uuid("Save1_A1B2C3_Sanctuary.fos");
        const auto a2 = deterministic_legacy_save_uuid("save1_a1b2c3_sanctuary.fos");
        const auto a3 = deterministic_legacy_save_uuid(R"(C:\Users\Player\Documents\My Games\Fallout4\Saves\Save1_A1B2C3_Sanctuary.fos)");
        const auto a4 = deterministic_legacy_save_uuid("Saves/Save1_A1B2C3_Sanctuary.fos");
        const auto b1 = deterministic_legacy_save_uuid("Save2_A1B2C3_Concord.fos");
        CHECK(valid_uuid_v4(a1));
        CHECK(valid_uuid_v4(b1));
        CHECK(a1 == a2);
        CHECK(a1 == a3);
        CHECK(a1 == a4);
        CHECK(a1 != b1);
        const char raw_name[] = "C:\\VeryLongDir\\Saves\\Save3_Test.fos\0garbage";
        CHECK(extract_save_filename(raw_name, sizeof(raw_name)) == "save3_test.fos");
        // Long path (>256 bytes) still extracts the final basename cleanly before bounding.
        const std::string deep_path = std::string(300, 'x') + "\\Save4_Deep.fos";
        CHECK(extract_save_filename(deep_path.data(), static_cast<std::uint32_t>(deep_path.size())) == "save4_deep.fos");
        CHECK(extract_save_filename(nullptr, 10).empty());
        CHECK(normalize_save_filename("Saves\\").empty());
        CHECK(normalize_save_filename("/").empty());
        CHECK(normalize_save_filename("   \t ").empty());

        SaveContextStore store1{RuntimeVariant::flat};
        SaveContextStore store2{RuntimeVariant::flat};
        int random_calls = 0;
        auto rng = [&]() -> std::optional<PlaythroughUuid> {
            ++random_calls;
            PlaythroughUuid out{};
            out[0] = static_cast<std::uint8_t>(random_calls);
            return out;
        };
        store1.begin_load(R"(C:\Users\Player\Saves\Save1_Unstamped.fos)");
        const auto res1 = store1.finish_load(true, rng);
        CHECK(res1.resolution == IdentityResolution::separated && res1.cause == LoadedIdentity::missing);
        CHECK(random_calls == 0);
        store2.begin_load("saves/save1_unstamped.fos");
        const auto res2 = store2.finish_load(true, rng);
        CHECK(res2.resolution == IdentityResolution::separated && res2.cause == LoadedIdentity::missing);
        CHECK(random_calls == 0);
        CHECK(store1.playthrough_id() == store2.playthrough_id());
        CHECK(store1.playthrough_id() == uuid_text(deterministic_legacy_save_uuid("Save1_Unstamped.fos")));

        // Without filename or with empty basename (trailing separator / whitespace), falls back to random UUID.
        store2.begin_load();
        const auto res3 = store2.finish_load(true, rng);
        CHECK(res3.resolution == IdentityResolution::separated && res3.cause == LoadedIdentity::missing);
        CHECK(random_calls == 1);
        store2.begin_load("Saves\\");
        const auto res4 = store2.finish_load(true, rng);
        CHECK(res4.resolution == IdentityResolution::separated && res4.cause == LoadedIdentity::missing);
        CHECK(random_calls == 2);
        store2.begin_load("   ");
        const auto res5 = store2.finish_load(true, rng);
        CHECK(res5.resolution == IdentityResolution::separated && res5.cause == LoadedIdentity::missing);
        CHECK(random_calls == 3);
    }

    // 3. save_rollback_offer parses days + memories alongside events + through (and remains backwards-compatible).
    {
        protocol_native::Status legacy{};
        legacy.code = "save_rollback_offered";
        legacy.detail = R"({"events":12,"through":500})";
        const auto parsed_legacy = protocol_native::save_rollback_offer(legacy);
        CHECK(parsed_legacy.has_value());
        CHECK(parsed_legacy->events == 12 && parsed_legacy->through == 500 && parsed_legacy->days == 0.0 && parsed_legacy->memories == 0);

        protocol_native::Status rich{};
        rich.code = "save_rollback_offered";
        rich.detail = R"({"events":41,"through":9001,"days":2.5,"memories":3})";
        const auto parsed_rich = protocol_native::save_rollback_offer(rich);
        CHECK(parsed_rich.has_value());
        CHECK(parsed_rich->events == 41 && parsed_rich->through == 9001 && std::abs(parsed_rich->days - 2.5) < 1e-6 && parsed_rich->memories == 3);

        protocol_native::Status bad_days{};
        bad_days.code = "save_rollback_offered";
        bad_days.detail = R"({"events":4,"through":90,"days":-1.0,"memories":0})";
        CHECK(!protocol_native::save_rollback_offer(bad_days).has_value());
    }

    // 4. RollbackPrompt copy, Stage machine, withdraw_busy (no retry spent + step-2 reset), MAX_OPENINGS = 3.
    {
        CHECK(RollbackPrompt::MAX_OPENINGS == 3);
        RollbackPrompt::Offer o1{7, 41, 900, false, 2.5, 3};
        CHECK(RollbackPrompt::title(o1) == "Timeline Warning");
        const auto msg1 = RollbackPrompt::message(o1);
        CHECK(msg1.find("You went back 2.5 in-game days.") != std::string::npos);
        CHECK(msg1.find("41 events") != std::string::npos);
        CHECK(msg1.find("3 memories") != std::string::npos);
        CHECK(msg1.find("NPCs follow your save either way.") != std::string::npos);

        RollbackPrompt::Offer o_short{7, 1, 901, false, 0.3, 1};
        const auto msg_short = RollbackPrompt::message(o_short);
        CHECK(msg_short.find("less than an in-game day") != std::string::npos);
        CHECK(msg_short.find("1 event") != std::string::npos);
        CHECK(msg_short.find("1 memory") != std::string::npos);

        RollbackPrompt::Offer o_confirm{7, 41, 900, true, 2.5, 3};
        CHECK(RollbackPrompt::title(o_confirm) == "Delete History?");
        CHECK(RollbackPrompt::message(o_confirm) == "This cannot be undone.\nYour game save is not affected.");

        RollbackPrompt prompt;
        const auto t0 = RollbackPrompt::Clock::now();
        prompt.offer(o1, t0);
        CHECK(prompt.stage() == RollbackPrompt::Stage::WAITING);
        // Settle timer requires SETTLE_TIME of clear world.
        CHECK(!prompt.poll(7, true, t0).has_value());
        CHECK(!prompt.poll(7, true, t0 + std::chrono::seconds(2)).has_value());
        const auto shown1 = prompt.poll(7, true, t0 + RollbackPrompt::SETTLE_TIME);
        CHECK(shown1.has_value() && !shown1->confirming);
        prompt.mark_shown(RollbackPrompt::Stage::IN_VIEW);
        CHECK(prompt.stage() == RollbackPrompt::Stage::IN_VIEW);
        CHECK(prompt.openings_count() == 1);

        // User clicks Delete History -> queues step-2 (confirming=true) immediately on next clear frame.
        prompt.answered(*shown1, RollbackPrompt::BUTTON_DELETE);
        CHECK(prompt.stage() == RollbackPrompt::Stage::WAITING);
        CHECK(!prompt.poll(7, true, t0 + std::chrono::seconds(4)).has_value()); // sets clearSince
        const auto shown2 = prompt.poll(7, true, t0 + std::chrono::seconds(4));
        CHECK(shown2.has_value() && shown2->confirming);
        prompt.mark_shown(RollbackPrompt::Stage::IN_VIEW);
        CHECK(prompt.openings_count() == 1); // step-2 does not spend an opening

        // Combat/death during step-2 withdraws cleanly WITHOUT spending an opening retry and resets to step-1!
        CHECK(prompt.withdraw_busy(7));
        CHECK(prompt.stage() == RollbackPrompt::Stage::WAITING);
        CHECK(prompt.openings_count() == 0);
        CHECK(!prompt.poll(7, true, t0 + std::chrono::seconds(5)).has_value());
        const auto re_asked = prompt.poll(7, true, t0 + std::chrono::seconds(5) + RollbackPrompt::SETTLE_TIME);
        CHECK(re_asked.has_value() && !re_asked->confirming);
        prompt.mark_shown(RollbackPrompt::Stage::IN_VIEW);
        CHECK(prompt.openings_count() == 1);

        // Interruption retries up to MAX_OPENINGS (3), then drops.
        prompt.interrupted(*re_asked); // openings=1 < 3 -> re-queued
        CHECK(prompt.stage() == RollbackPrompt::Stage::WAITING);
        CHECK(!prompt.poll(7, true, t0 + std::chrono::seconds(10)).has_value());
        const auto open2 = prompt.poll(7, true, t0 + std::chrono::seconds(10) + RollbackPrompt::SETTLE_TIME);
        CHECK(open2.has_value() && prompt.openings_count() == 2);
        prompt.mark_shown(RollbackPrompt::Stage::IN_VIEW);
        prompt.interrupted(*open2); // openings=2 < 3 -> re-queued
        CHECK(!prompt.poll(7, true, t0 + std::chrono::seconds(15)).has_value());
        const auto open3 = prompt.poll(7, true, t0 + std::chrono::seconds(15) + RollbackPrompt::SETTLE_TIME);
        CHECK(open3.has_value() && prompt.openings_count() == 3);
        prompt.mark_shown(RollbackPrompt::Stage::IN_VIEW);
        prompt.interrupted(*open3); // openings=3 >= MAX_OPENINGS -> dropped
        CHECK(!prompt.poll(7, true, t0 + std::chrono::seconds(20)).has_value());
        CHECK(!prompt.poll(7, true, t0 + std::chrono::seconds(25)).has_value());

        // Step-1 Keep -> Decision::keep
        prompt.offer(o1, t0);
        CHECK(!prompt.poll(7, true, t0).has_value());
        const auto keep_show = prompt.poll(7, true, t0 + RollbackPrompt::SETTLE_TIME);
        CHECK(keep_show.has_value());
        prompt.answered(*keep_show, RollbackPrompt::BUTTON_KEEP);
        const auto keep_ans = prompt.take_answer(7);
        CHECK(keep_ans.has_value() && keep_ans->decision == RollbackPrompt::Decision::keep);

        // Step-1 Delete -> Step-2 Delete -> Decision::discard
        prompt.offer(o1, t0);
        CHECK(!prompt.poll(7, true, t0).has_value());
        const auto del1 = prompt.poll(7, true, t0 + RollbackPrompt::SETTLE_TIME);
        CHECK(del1.has_value());
        prompt.answered(*del1, RollbackPrompt::BUTTON_DELETE);
        CHECK(!prompt.poll(7, true, t0 + std::chrono::seconds(5)).has_value());
        const auto del2 = prompt.poll(7, true, t0 + std::chrono::seconds(5));
        CHECK(del2.has_value() && del2->confirming);
        prompt.answered(*del2, RollbackPrompt::BUTTON_DELETE);
        const auto del_ans = prompt.take_answer(7);
        CHECK(del_ans.has_value() && del_ans->decision == RollbackPrompt::Decision::discard);
    }
}

void test_p5_convo_portraits_and_guards() {
    using namespace synth;
    using namespace std::chrono_literals;

    // 1. Afterglow AutoPortraits queue: nearby non-crosshair NPCs (e.g. Marcy Long) queued, standing-idle preferred,
    //    manual refresh prioritized, MAX_ATTEMPTS=3 enforced, on_face_changed invalidates player portrait, never raw screen capture.
    {
        client::AutoPortraits portraits;
        const auto t0 = core::SnapshotClock::now();
        portraits.enable(true, t0);
        CHECK(portraits.enabled());
        CHECK(!portraits.ready(t0 + 60s)); // Raw window capture is permanently disabled.

        core::CancellationSource session{core::RuntimeGeneration::initial()};
        core::WorldState world{"Sanctuary Hills", "SanctuaryExt", "Commonwealth", "Clear", false, 100};
        world.scene = core::SceneIdentity{0x0000DD77U, 0x0000003CU, "Fallout4.esm", "Fallout4.esm"};
        const core::ActorSnapshot player{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:p5"};
        const core::ActorSnapshot marcy_seated{
            0x0001A4DAU, "Marcy Long", {500, 0, 0}, "Fallout4.esm", "save:p5", true, false, false, false, false, 10,
            "HumanRace", "female", "FemaleBoston", false, 100.0, 100.0, {}, true, {}, "unavailable",
            "alive", "sitting", false, 0.0, false, false, false, std::nullopt, 0x0001A4D9U, "Fallout4.esm"};
        const core::ActorSnapshot sturges_standing{
            0x0001A4D8U, "Sturges", {900, 0, 0}, "Fallout4.esm", "save:p5", true, false, false, false, false, 10,
            "HumanRace", "male", "MaleBoston", false, 100.0, 100.0, {}, true, {}, "unavailable",
            "alive", "normal", false, 0.0, false, false, false, std::nullopt, 0x0001A4D7U, "Fallout4.esm"};
        const core::ActorSnapshot far_settler{
            0x0002B100U, "Far Settler", {5000, 0, 0}, "Fallout4.esm", "save:p5", true, false, false, false, false, 10,
            "HumanRace", "male", "MaleBoston", false, 100.0, 100.0, {}, true, {}, "unavailable",
            "alive", "normal", false, 0.0, false, false, false, std::nullopt, 0x0002B0FFU, "Fallout4.esm"};
        const core::RuntimeSnapshot snap{
            core::Game::fallout4, core::RuntimeVariant::flat, session.token().generation(), 1, t0,
            core::WorldPose{{0, 0, 0}, core::UnitVector3::from({1, 0, 0}), core::UnitVector3::from({0, 0, 1})},
            std::nullopt, std::nullopt, std::nullopt, player, {marcy_seated, sturges_standing, far_settler},
            100, world};

        // No crosshair pick required: both Marcy Long (500u) and Sturges (900u) are enrolled; far_settler (>4096u) is ignored.
        auto check1 = portraits.observe(snap, t0, session.token());
        CHECK(check1 && check1->actor.form == 0x0001A4DAU);
        CHECK(portraits.waiting_count() == 2);
        CHECK(!portraits.matches(snap, t0 + 60s));
        check1->missing.store(true, std::memory_order_release);

        // Second observe absorbs Marcy missing and checks Sturges next.
        auto check2 = portraits.observe(snap, t0 + 1s, session.token());
        CHECK(check2 && check2->actor.form == 0x0001A4D8U);
        check2->missing.store(true, std::memory_order_release);
        CHECK(!portraits.observe(snap, t0 + 2s, session.token()));

        // Without Afterglow installed, next_render_candidate cleanly no-ops.
        CHECK(!portraits.next_render_candidate(snap, t0 + 20s, session.token(), false).has_value());

        // With Afterglow installed, standing idle Sturges is preferred over seated Marcy Long!
        const auto cand1 = portraits.next_render_candidate(snap, t0 + 20s, session.token(), true);
        CHECK(cand1 && cand1->actor.form == 0x0001A4D8U && !cand1->refresh);
        portraits.finish_render(cand1->key, true, "img-sturges", t0 + 20s);
        CHECK(portraits.image_for(cand1->key) == "img-sturges");
        CHECK(portraits.waiting_count() == 1);

        // After AUTOMATIC_PAUSE (15s), Marcy Long is picked next; 3 failures exhaust MAX_ATTEMPTS.
        const auto cand2 = portraits.next_render_candidate(snap, t0 + 36s, session.token(), true);
        CHECK(cand2 && cand2->actor.form == 0x0001A4DAU);
        portraits.finish_render(cand2->key, false, {}, t0 + 36s);
        const auto cand3 = portraits.next_render_candidate(snap, t0 + 52s, session.token(), true);
        CHECK(cand3 && cand3->actor.form == 0x0001A4DAU);
        portraits.finish_render(cand3->key, false, {}, t0 + 52s);
        const auto cand4 = portraits.next_render_candidate(snap, t0 + 68s, session.token(), true);
        CHECK(cand4 && cand4->actor.form == 0x0001A4DAU);
        portraits.finish_render(cand4->key, false, {}, t0 + 68s);
        CHECK(!portraits.next_render_candidate(snap, t0 + 90s, session.token(), true).has_value());

        // Manual refresh runs immediately ahead of automatic throttle.
        const auto marcy_key = client::AutoPortraits::actor_key(marcy_seated);
        portraits.request_refresh(marcy_key, t0 + 92s);
        const auto refresh_cand = portraits.next_render_candidate(snap, t0 + 94s, session.token(), true);
        CHECK(refresh_cand && refresh_cand->actor.form == 0x0001A4DAU && refresh_cand->refresh);

        // on_managed queues empty image_id and marks non-empty image_id as present.
        portraits.on_managed("save:p5|Fallout4.esm|0x00012345", "sess-1", "", t0 + 100s);
        CHECK(portraits.image_for("save:p5|Fallout4.esm|0x00012345").empty());
        portraits.on_managed("save:p5|Fallout4.esm|0x00012345", "sess-1", "img-123", t0 + 101s);
        CHECK(portraits.image_for("save:p5|Fallout4.esm|0x00012345") == "img-123");

        // LooksMenu close invalidation flag (on_face_changed / consume_face_changed).
        CHECK(!portraits.face_changed());
        portraits.on_face_changed(t0 + 105s);
        CHECK(portraits.face_changed());
        CHECK(!portraits.consume_face_changed(t0 + 106s, true)); // Not settled yet when require_settle=true.
        CHECK(portraits.consume_face_changed(t0 + 116s, true));
        CHECK(!portraits.face_changed());
    }

    // 1b. P7 AutoPortraits: scene-less observe (no MenuPanels/context_sequence lockstep),
    //     unregistered 60s defer without burning attempts, mark_present with image_id + refresh,
    //     and SynthClient::query_npc_portrait_status() HTTP GET codec.
    {
        client::AutoPortraits portraits;
        const auto t0 = core::SnapshotClock::now();
        portraits.enable(true, t0);
        core::CancellationSource session{core::RuntimeGeneration::initial()};
        // World intentionally has NO SceneIdentity: AutoPortraits must still enroll and check nearby NPCs.
        core::WorldState world_no_scene{"Sanctuary Hills", "SanctuaryExt", "Commonwealth", "Clear", false, 100};
        const core::ActorSnapshot player{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:p7"};
        const core::ActorSnapshot marcy{
            0x0001A4DAU, "Marcy Long", {300, 0, 0}, "Fallout4.esm", "save:p7", true, false, false, false, false, 10,
            "HumanRace", "female", "FemaleBoston", false, 100.0, 100.0, {}, true, {}, "unavailable",
            "alive", "normal", false, 0.0, false, false, false, std::nullopt, 0x00019FD9U, "Fallout4.esm"};
        const core::ActorSnapshot sturges{
            0x0001A4D8U, "Sturges", {600, 0, 0}, "Fallout4.esm", "save:p7", true, false, false, false, false, 10,
            "HumanRace", "male", "MaleBoston", false, 100.0, 100.0, {}, true, {}, "unavailable",
            "alive", "normal", false, 0.0, false, false, false, std::nullopt, 0x00019FD6U, "Fallout4.esm"};
        const core::RuntimeSnapshot snap{
            core::Game::fallout4, core::RuntimeVariant::flat, session.token().generation(), 1, t0,
            core::WorldPose{{0, 0, 0}, core::UnitVector3::from({1, 0, 0}), core::UnitVector3::from({0, 0, 1})},
            std::nullopt, std::nullopt, std::nullopt, player, {marcy, sturges}, 100, world_no_scene};

        // First check: Marcy is unregistered -> deferred for 60s, not queued for Afterglow render.
        auto c1 = portraits.observe(snap, t0, session.token());
        CHECK(c1 && c1->actor.form == 0x0001A4DAU && c1->actor_name == "Marcy Long");
        c1->mark_unregistered();

        // Second check: Sturges is present with refresh=true -> image_id stored AND refresh queued.
        auto c2 = portraits.observe(snap, t0 + 1s, session.token());
        CHECK(c2 && c2->actor.form == 0x0001A4D8U && c2->actor_name == "Sturges");
        c2->mark_present("media/sturges123", true);

        // Absorb Sturges result; Marcy is still deferred (< 60s) so no new check yet.
        CHECK(!portraits.observe(snap, t0 + 2s, session.token()));
        CHECK(portraits.image_for(client::AutoPortraits::actor_key(sturges)) == "media/sturges123");
        const auto refresh_cand = portraits.next_render_candidate(snap, t0 + 3s, session.token(), true);
        CHECK(refresh_cand && refresh_cand->actor.form == 0x0001A4D8U && refresh_cand->refresh &&
              refresh_cand->actor_name == "Sturges");
        portraits.finish_render(refresh_cand->key, true, "media/sturges456", t0 + 3s);

        // After 61s, Marcy is rechecked and now registered + missing -> queued for Afterglow!
        auto c3 = portraits.observe(snap, t0 + 61s, session.token());
        CHECK(c3 && c3->actor.form == 0x0001A4DAU);
        c3->mark_missing(false);
        CHECK(!portraits.observe(snap, t0 + 62s, session.token()));
        const auto marcy_cand = portraits.next_render_candidate(snap, t0 + 62s, session.token(), true);
        CHECK(marcy_cand && marcy_cand->actor.form == 0x0001A4DAU && !marcy_cand->refresh &&
              marcy_cand->actor_name == "Marcy Long");

        // SynthClient::query_npc_portrait_status & query_player_portrait_needed over mock HTTP transport.
        struct PortraitStatusStub final : client::IHttpTransport {
            std::vector<std::string> targets;
            int next_status{200};
            std::string next_body;
            client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
                targets.push_back(request.target);
                if (request.method == client::HttpMethod::post) {
                    const auto event = json::parse(request.body);
                    const auto req_id = protocol_native::text(event, "request_id");
                    const auto turn_id = protocol_native::text(event, "turn_id");
                    const auto gen = protocol_native::integer(event, "generation");
                    auto line = [&](std::string ltype, std::string lid, json::Value payload) {
                        return json::write(json::Value{protocol_native::object({
                            {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                            {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                            {"request_id", req_id}, {"turn_id", turn_id}, {"generation", gen},
                            {"game", "fo4"}, {"runtime_variant", "flat"}, {"context_sequence", std::uint64_t{0}},
                            {"payload", std::move(payload)}})}) + "\n";
                    };
                    std::string body = line("response_start", req_id + ":start",
                        json::Value{protocol_native::object({{"server_version", "0.1.0"}})});
                    body += line("status", req_id + ":status",
                        json::Value{protocol_native::object({{"code", "init_accepted"}, {"isolated_render", true}})});
                    body += line("response_end", req_id + ":end",
                        json::Value{protocol_native::object({{"status", "complete"}})});
                    return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
                }
                return {client::TransportFailure::none, {next_status, "application/json", next_body}};
            }
            void cancel_all() noexcept override {}
        };

        PortraitStatusStub wire;
        client::SessionOptions options;
        options.runtime_session_id = "session:flat:p7-portrait";
        options.runtime_variant = "flat";
        options.client_version = "0.1.0";
        options.runtime_version = "1.11.240";
        options.protocol_version = 2;
        options.capabilities = {"dialogue.text", "synth.isolated_render.v1", "media.image.upload",
                                "visual_context.capture", "visual_context.portrait"};
        client::SynthClient synth_client{wire, std::move(options)};
        CHECK(synth_client.initialize(1, false).status == client::RequestStatus::complete);
        CHECK(synth_client.isolated_portrait_ready());

        int http_status = 0;
        wire.next_status = 200;
        wire.next_body = R"({"ok":true,"has_portrait":false,"image_id":"","refresh":false,"registered":true})";
        const auto s1 = synth_client.query_npc_portrait_status("save:p7", 0x0001A4DAU, "Fallout4.esm", {}, &http_status);
        CHECK(http_status == 200 && s1 && !s1->has_portrait && s1->image_id.empty() && !s1->refresh && s1->registered);
        CHECK(wire.targets.back() == "/api/v1/edit/npc/portrait/status?playthrough=save:p7&actor=0x0001A4DA&plugin=Fallout4.esm");

        wire.next_body = R"({"ok":true,"has_portrait":true,"image_id":"media/abc","refresh":true,"registered":true})";
        const auto s2 = synth_client.query_npc_portrait_status("save:p7", 0x0001A4D8U, "Fallout4.esm", {}, &http_status);
        CHECK(s2 && s2->has_portrait && s2->image_id == "media/abc" && s2->refresh && s2->registered);

        wire.next_body = R"({"ok":true,"has_portrait":false,"image_id":"","refresh":false,"registered":false})";
        const auto s3 = synth_client.query_npc_portrait_status("save:p7", 0x0001A4DAU, "Fallout4.esm", {}, &http_status);
        CHECK(s3 && !s3->has_portrait && !s3->registered);

        wire.next_status = 503;
        wire.next_body = R"({"ok":false,"error":"unavailable"})";
        CHECK(!synth_client.query_npc_portrait_status("save:p7", 0x0001A4DAU, "Fallout4.esm", {}, &http_status).has_value());
        CHECK(http_status == 503);

        wire.next_status = 200;
        wire.next_body = R"({"ok":true,"playthrough":"save:p7","needed":true,"refresh_requested":false})";
        CHECK(synth_client.query_player_portrait_needed("save:p7", {}, &http_status) && http_status == 200);
    }

#if defined(_WIN32)
    // 2. Player 0x14 IsolatedPortrait::player_model_ready() & player_unready_reason() diagnostics.
    {
        using State = client::IsolatedPortrait::PlayerModelState;
        const State valid{true, false, false, false, false, false, true, true, 64.0F};
        CHECK(client::IsolatedPortrait::player_model_ready(valid));
        CHECK(std::string_view{client::IsolatedPortrait::player_unready_reason(valid)} == "ok");
        auto s = valid; s.in_first_person = true;
        CHECK(!client::IsolatedPortrait::player_model_ready(s));
        CHECK(std::string_view{client::IsolatedPortrait::player_unready_reason(s)} == "in_first_person");
        s = valid; s.in_power_armor = true;
        CHECK(!client::IsolatedPortrait::player_model_ready(s));
        CHECK(std::string_view{client::IsolatedPortrait::player_unready_reason(s)} == "in_power_armor");
        s = valid; s.third_person_3d_loaded = false;
        CHECK(!client::IsolatedPortrait::player_model_ready(s));
        CHECK(std::string_view{client::IsolatedPortrait::player_unready_reason(s)} == "third_person_3d_missing");
        s = valid; s.active_3d_matches_third_person = false;
        CHECK(!client::IsolatedPortrait::player_model_ready(s));
        CHECK(std::string_view{client::IsolatedPortrait::player_unready_reason(s)} == "active_3d_mismatch");
        s = valid; s.bound_radius = 0.0F;
        CHECK(!client::IsolatedPortrait::player_model_ready(s));
        CHECK(std::string_view{client::IsolatedPortrait::player_unready_reason(s)} == "invalid_bound_radius");
        s = valid; s.bound_radius = 12.0F; CHECK(!client::IsolatedPortrait::player_model_ready(s));
        s = valid; s.bound_radius = 400.0F; CHECK(!client::IsolatedPortrait::player_model_ready(s));
        s = valid; s.bound_radius = std::numeric_limits<float>::quiet_NaN(); CHECK(!client::IsolatedPortrait::player_model_ready(s));
        s = valid; s.in_combat = true;
        CHECK(!client::IsolatedPortrait::player_model_ready(s));
        CHECK(std::string_view{client::IsolatedPortrait::player_unready_reason(s)} == "in_combat");
        s = valid; s.alive = false;
        CHECK(!client::IsolatedPortrait::player_model_ready(s));
        CHECK(std::string_view{client::IsolatedPortrait::player_unready_reason(s)} == "dead");
    }
#endif

    // 3. FillerAdmission enabled for both Flat and VR.
    CHECK(client::FillerAdmission::available(core::RuntimeVariant::flat));
    CHECK(client::FillerAdmission::available(core::RuntimeVariant::vr));

    // 4. ConversationHolds (hold_for_chat, hold_for_ptt, on_chat_closed, on_ptt_ended, walk-away, combat) & VoiceMuteHold.
    {
        client::ConversationHolds holds;
        const auto gen = core::RuntimeGeneration::initial();
        core::CancellationSource src{gen};
        const auto now = core::SnapshotClock::now();
        const runtime::RuntimeActorIdentity piper{0x00002F1FU, "Fallout4.esm", "save:p5"};

        holds.hold_for_chat(piper, src.token(), now);
        CHECK(holds.frame(false, gen, now).size() == 1); // Held while typing even when pipeline is idle.
        holds.on_chat_closed(false);
        CHECK(holds.frame(false, gen, now).empty()); // Released immediately when chat closes without sending.

        holds.hold_for_chat(piper, src.token(), now);
        holds.on_chat_closed(true);
        CHECK(holds.frame(true, gen, now).size() == 1); // Promoted to active reply hold when sent.
        holds.release_for_walk_away(piper, 512.0);
        CHECK(holds.frame(true, gen, now).size() == 1); // Within WALK_AWAY_DISTANCE (1024u).
        holds.release_for_walk_away(piper, 1200.0);
        CHECK(holds.frame(true, gen, now).empty()); // Released beyond 1024u.

        holds.hold_for_ptt(piper, src.token(), now);
        CHECK(holds.frame(false, gen, now).size() == 1);
        holds.release_for_combat();
        CHECK(holds.frame(false, gen, now).empty()); // Combat releases holds immediately.

        VoiceMuteHold mute;
        const auto mnow = VoiceMuteHold::Clock::now();
        mute.holdForReply(piper, mnow);
        CHECK(mute.active(mnow + 10s).size() == 1);
        CHECK(mute.active(mnow + 46s).empty()); // Expires after REPLY_WAIT (45s).
        mute.holdForReply(piper, mnow);
        mute.release(piper);
        CHECK(mute.active(mnow + 1s).empty());
        // Player (0x14) is never held.
        mute.holdForReply({0x14, "Fallout4.esm", "save:p5"}, mnow);
        CHECK(mute.active(mnow).empty());
    }

    // 5. PTT accidental-tap & silence-peak guards + Open Mic NPC_TAIL echo guard & loudnessSpeechMode.
    {
        auto make_wav = [](std::int16_t amp) {
            std::vector<std::byte> wav(44 + 320 * 2, std::byte{0});
            const std::uint16_t pcm_fmt = 1, ch = 1, bits = 16;
            std::memcpy(wav.data() + 20, &pcm_fmt, 2);
            std::memcpy(wav.data() + 22, &ch, 2);
            std::memcpy(wav.data() + 34, &bits, 2);
            for (std::size_t i = 0; i < 320; ++i) {
                const std::int16_t s = (i % 2 == 0) ? amp : static_cast<std::int16_t>(-amp);
                std::memcpy(wav.data() + 44 + i * 2, &s, 2);
            }
            return wav;
        };
        const auto quiet_wav = make_wav(100);
        const auto loud_wav = make_wav(12000);
#if defined(_WIN32)
        CHECK(client::PlayerDialogue::ptt_recording_too_short(299ms));
        CHECK(!client::PlayerDialogue::ptt_recording_too_short(300ms));
        CHECK(client::PlayerDialogue::wave_peak_amplitude(quiet_wav) == 100);
        CHECK(client::PlayerDialogue::wave_below_silence_peak(quiet_wav));
        CHECK(client::PlayerDialogue::wave_peak_amplitude(loud_wav) == 12000);
        CHECK(!client::PlayerDialogue::wave_below_silence_peak(loud_wav));
#endif

        // Open Mic loudness speech mode: +-8 dB vs calibrated speech level (-20 dBFS).
        CHECK(OpenMicRules::NPC_TAIL == 300ms);
        CHECK(OpenMicRules::classifyLoudnessSpeechMode(-30.0F, -20.0F, true) == "WHISPER");
        CHECK(OpenMicRules::classifyLoudnessSpeechMode(-10.0F, -20.0F, true) == "SHOUT");
        CHECK(OpenMicRules::classifyLoudnessSpeechMode(-20.0F, -20.0F, true).empty());
        CHECK(OpenMicRules::classifyLoudnessSpeechMode(-30.0F, -20.0F, false).empty());
        CHECK(OpenMicRules::waveRmsDbfs(loud_wav) > -12.0F);
        CHECK(OpenMicRules::waveRmsDbfs(quiet_wav) < -45.0F);
    }
}

void test_p6_client_dialogue_parity() {
    using namespace synth;

    // 1. Concurrent background HTTP call does not block dialogue turn (dialogue_turn_mutex_ split),
    //    cancel() preserves already-accepted published_context_, and TaskLanes reserved current_turn worker.
    {
        struct ConcurrentTransport final : client::IHttpTransport {
            std::promise<void> bg_entered;
            std::promise<void> bg_release;
            std::shared_future<void> bg_wait{bg_release.get_future().share()};
            std::atomic_bool bg_signaled{false};
            std::atomic_uint32_t dialogue_requests{0};

            client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
                const auto parsed = json::parse(request.body);
                const auto type = protocol_native::text(parsed, "type");
                const auto req_id = protocol_native::text(parsed, "request_id");
                const auto turn_id = protocol_native::text(parsed, "turn_id");
                const auto gen = protocol_native::integer(parsed, "generation");
                const auto seq = protocol_native::integer(parsed, "context_sequence");
                const auto line = [&](std::string ltype, json::Value payload) {
                    return json::write(json::Value{protocol_native::object({
                        {"schema", "synth.response.line.v2"},
                        {"protocol_version", std::uint64_t{2}},
                        {"type", std::move(ltype)},
                        {"line_id", req_id + ":" + type},
                        {"request_id", req_id},
                        {"turn_id", turn_id},
                        {"generation", gen},
                        {"game", "fo4"},
                        {"runtime_variant", "flat"},
                        {"context_sequence", seq},
                        {"payload", std::move(payload)},
                    })}) + "\n";
                };
                if (type == "control") {
                    if (!bg_signaled.exchange(true)) bg_entered.set_value();
                    bg_wait.wait();
                } else if (type == "input_text") {
                    dialogue_requests.fetch_add(1);
                }
                auto make_line = [&](std::string ltype, std::string lid, json::Value payload) {
                    return json::write(json::Value{protocol_native::object({
                        {"schema", "synth.response.line.v2"},
                        {"protocol_version", std::uint64_t{2}},
                        {"type", std::move(ltype)},
                        {"line_id", std::move(lid)},
                        {"request_id", req_id},
                        {"turn_id", turn_id},
                        {"generation", gen},
                        {"game", "fo4"},
                        {"runtime_variant", "flat"},
                        {"context_sequence", seq},
                        {"payload", std::move(payload)},
                    })}) + "\n";
                };
                std::string body = make_line("response_start", "start",
                    json::Value{protocol_native::object({{"server_version", "test"}})});
                if (type == "init") {
                    body += make_line("status", "st", json::Value{protocol_native::object({{"code", "init_accepted"}})});
                } else if (type == "context") {
                    body += make_line("status", "st", json::Value{protocol_native::object({{"code", "context_accepted"}})});
                } else if (type == "control" || type == "cancel") {
                    body += make_line("status", "st", json::Value{protocol_native::object({{"code", "ok"}})});
                }
                body += make_line("response_end", "end", json::Value{protocol_native::object({{"status", "complete"}})});
                (void)line;
                return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
            }
            void cancel_all() noexcept override {}
        } transport;

        client::SynthClient client{transport, client::SessionOptions{
            .runtime_session_id = "session:p6-lock",
            .runtime_variant = "flat",
            .client_version = "test",
            .runtime_version = "1.11.240",
            .capabilities = {"dialogue.text", "dialogue.turn_ownership", "dialogue.turn_cancel", "control.menu"},
            .protocol_version = 2,
        }};
        CHECK(client.initialize(1, false).status == client::RequestStatus::complete);

        auto bg_future = std::async(std::launch::async, [&] {
            return client.control("mode", "STANDARD");
        });
        transport.bg_entered.get_future().wait();

        // While background control() is blocked in HTTP I/O, dialogue context + send_text must complete immediately.
        const protocol_native::Identity player{"0x00000014", "Fallout4.esm", "save:p6", "Player"};
        const protocol_native::Identity piper{"0x00002F1F", "Fallout4.esm", "save:p6", "Piper"};
        core::CancellationSource turn_src{RuntimeGeneration::initial()};
        auto dialogue_future = std::async(std::launch::async, [&] {
            const auto turn_lock = client.begin_context_turn();
            const auto ctx = client.publish_context(0, "save:p6", player, piper, {}, {}, std::nullopt,
                {}, {}, {}, {}, turn_src.token());
            if (ctx.status != client::RequestStatus::complete) return ctx;
            return client.send_text("hello piper", {}, ctx.context_binding);
        });
        CHECK(dialogue_future.wait_for(1000ms) == std::future_status::ready);
        const auto turn_outcome = dialogue_future.get();
        CHECK(turn_outcome.status == client::RequestStatus::complete);
        CHECK(transport.dialogue_requests.load() == 1);

        // Release blocked background HTTP call.
        transport.bg_release.set_value();
        CHECK(bg_future.get().status == client::RequestStatus::complete);

        // cancel() on an anchor context request ID MUST revoke published_context_ and arm context refresh
        // because the server marks cancelled context rows state='cancelled'.
        const auto before_cancel = client.latest_context(RuntimeGeneration::initial());
        CHECK(before_cancel != nullptr && before_cancel->sequence == 1);
        CHECK(client.cancel(before_cancel->context_request_id, 1).status == client::RequestStatus::complete);
        CHECK(client.latest_context(RuntimeGeneration::initial()) == nullptr);
        CHECK(client.cancelled_context_refresh_due(1, false));

        // TaskLanes rejects reserving all workers (must keep at least 1 general worker for background work).
        bool rejected_all_reserved = false;
        try {
            tasks::TaskLanes bad({tasks::LaneConfig{"network", 4, 1, 3}}, 2,
                                 [] { return tasks::TaskLanes::Clock::now(); }, 2);
        } catch (const std::invalid_argument&) {
            rejected_all_reserved = true;
        }
        CHECK(rejected_all_reserved);

        // TaskLanes reserved current_turn worker must never be starved by 2 blocked background tasks.
        tasks::TaskLanes lanes({tasks::LaneConfig{"network", 8, 2, 3}}, 3,
                               [] { return tasks::TaskLanes::Clock::now(); }, 1);
        core::CancellationSource lane_src{RuntimeGeneration::initial()};
        std::atomic_int bg_running{0};
        std::promise<void> both_bg_entered;
        std::promise<void> release_bg;
        auto release_bg_future = release_bg.get_future().share();
        for (int i = 0; i < 2; ++i) {
            CHECK(lanes.try_submit("network", tasks::TaskClass::background,
                tasks::TaskLanes::Clock::now() + 5s, lane_src.token(),
                [&](const core::CancellationToken&) {
                    if (bg_running.fetch_add(1) + 1 == 2) both_bg_entered.set_value();
                    release_bg_future.wait();
                }) == tasks::SubmitResult::accepted);
        }
        both_bg_entered.get_future().wait();
        std::promise<void> turn_ran;
        auto turn_ran_future = turn_ran.get_future();
        CHECK(lanes.try_submit("network", tasks::TaskClass::current_turn,
            tasks::TaskLanes::Clock::now() + 5s, lane_src.token(),
            [&](const core::CancellationToken&) { turn_ran.set_value(); }) == tasks::SubmitResult::accepted);
        CHECK(turn_ran_future.wait_for(500ms) == std::future_status::ready);
        release_bg.set_value();
        lanes.shutdown(tasks::ShutdownMode::drain);
    }

    // 2. Immediate CancellationToken wakeup hook without 25ms poll stall.
    {
        const auto gen = RuntimeGeneration::initial();
        core::CancellationSource session_src{gen};
        core::CancellationSource turn_src{session_src.token()};

        std::mutex m;
        std::condition_variable cv;
        bool woken = false;
        auto reg = turn_src.token().on_cancel([&] {
            {
                std::scoped_lock lock{m};
                woken = true;
            }
            cv.notify_all();
        });

        std::promise<void> waiter_ready;
        auto waiter = std::async(std::launch::async, [&] {
            std::unique_lock lock{m};
            waiter_ready.set_value();
            return cv.wait_for(lock, 5s, [&] { return woken; });
        });
        waiter_ready.get_future().wait();
        const auto t0 = std::chrono::steady_clock::now();
        turn_src.cancel();
        CHECK(waiter.get());
        const auto elapsed = std::chrono::steady_clock::now() - t0;
        CHECK(elapsed < 20ms);

        // RAII unregistration prevents firing on later cancel.
        core::CancellationSource second_src{gen};
        bool fired_after_reset = false;
        {
            auto scoped = second_src.token().on_cancel([&] { fired_after_reset = true; });
        }
        second_src.cancel();
        CHECK(!fired_after_reset);
    }

    // 3. NotifyChannel rpc.game dispatch does not block message_available wake frames.
    {
        struct FakeNotifyConn final : transport::INotifyConnection {
            void push(std::string frame) {
                {
                    std::scoped_lock lock{m};
                    frames.push_back(std::move(frame));
                }
                cv.notify_all();
            }
            transport::ReceiveResult receive(std::string& frame) override {
                std::unique_lock lock{m};
                cv.wait(lock, [&] { return !frames.empty() || aborted; });
                if (aborted) return transport::ReceiveResult::failed;
                frame = std::move(frames.front());
                frames.pop_front();
                return transport::ReceiveResult::frame;
            }
            bool send(std::string_view frame) override {
                {
                    std::scoped_lock lock{m};
                    sent.emplace_back(frame);
                }
                sent_cv.notify_all();
                return true;
            }
            bool wait_sent_count(std::size_t count, std::chrono::milliseconds timeout) {
                std::unique_lock lock{m};
                return sent_cv.wait_for(lock, timeout, [&] { return sent.size() >= count; });
            }
            void abort() noexcept override {
                {
                    std::scoped_lock lock{m};
                    aborted = true;
                }
                cv.notify_all();
            }
            std::mutex m;
            std::condition_variable cv;
            std::condition_variable sent_cv;
            std::deque<std::string> frames;
            std::vector<std::string> sent;
            bool aborted{};
        };
        struct ForwardingConn final : transport::INotifyConnection {
            explicit ForwardingConn(std::shared_ptr<FakeNotifyConn> t) : target{std::move(t)} {}
            transport::ReceiveResult receive(std::string& f) override { return target->receive(f); }
            bool send(std::string_view f) override { return target->send(f); }
            void abort() noexcept override { target->abort(); }
            std::shared_ptr<FakeNotifyConn> target;
        };
        struct FakeNotifyTransport final : transport::INotifyTransport {
            std::shared_ptr<FakeNotifyConn> conn;
            bool served{};
            std::unique_ptr<transport::INotifyConnection> connect(std::string_view, std::uint16_t) override {
                if (served || !conn) return nullptr;
                served = true;
                return std::make_unique<ForwardingConn>(conn);
            }
        } notify_transport;
        auto conn = std::make_shared<FakeNotifyConn>();
        notify_transport.conn = conn;

        transport::WakeSignal signal;
        CHECK(signal.message_poll_interval() == 100ms);
        transport::NotifyChannel channel{notify_transport, signal};

        std::promise<void> rpc_entered;
        std::promise<void> rpc_release;
        auto rpc_release_future = rpc_release.get_future().share();
        channel.set_rpc(transport::RpcBinding{
            .session_id = "session:p6-rpc",
            .token = std::string(64, 'a'),
            .handler = [&](std::string_view, const json::Value&, std::chrono::milliseconds) {
                rpc_entered.set_value();
                rpc_release_future.wait();
                return transport::RpcResult::success(json::Value{json::Value::Object{{"ok", true}}});
            },
        });
        channel.start("127.0.0.1", 8111);

        const auto before_welcome = signal.epoch();
        conn->push(R"({"schema":"synth.notify.hint.v1","type":"welcome"})");
        CHECK(signal.wait_until(transport::WakeSignal::Clock::now() + 1s, before_welcome));
        CHECK(signal.connected());
        CHECK(signal.message_poll_interval() == 250ms);
        CHECK(conn->wait_sent_count(1, 1000ms)); // hello frame

        conn->push(R"({"schema":"synth.rpc.v1","type":"hello_ack"})");
        conn->push(R"({"schema":"synth.rpc.v1","type":"request","id":1,"method":"ping","params":{},"deadline_ms":5000})");
        rpc_entered.get_future().wait();

        // While rpc.game handler is blocked, a message_available frame MUST wake signal immediately!
        const auto before_msg = signal.epoch();
        const auto wake_t0 = std::chrono::steady_clock::now();
        conn->push(R"({"schema":"synth.notify.hint.v1","type":"message_available","message_id":42})");
        CHECK(signal.wait_until(transport::WakeSignal::Clock::now() + 500ms, before_msg));
        CHECK(std::chrono::steady_clock::now() - wake_t0 < 200ms);

        // Unblock RPC and verify response is sent + clean shutdown.
        rpc_release.set_value();
        CHECK(conn->wait_sent_count(2, 1000ms));
        channel.shutdown();
    }

    // 4. DialogueCaptions retires silent_player_echo on voiced NPC playback (unblocking captions_idle() / Rechat)
    //    and uses 2000ms lower clamp for echo_holds_reply.
    {
        presentation::DialogueCaptions captions;
        const auto gen = RuntimeGeneration::initial();
        core::CancellationSource cancel{gen};
        const auto t0 = presentation::DialogueCaptions::Clock::now();

        auto echo = std::make_shared<presentation::DialogueCaption>();
        echo->generation = gen.value();
        echo->cancellation = cancel.token();
        echo->speaker = "RANGROO";
        echo->text = "neat";
        echo->silent_player_echo = true;
        echo->echo_holds_reply = false;
        captions.enqueue(echo);
        CHECK(captions.frame(gen.value(), {}, false, t0) == echo);
        CHECK(!captions.idle());

        // Voiced NPC reply starts at +200ms: echo must retire immediately, unblocking captions.idle()!
        auto npc = std::make_shared<presentation::DialogueCaption>();
        npc->generation = gen.value();
        npc->cancellation = cancel.token();
        npc->speaker = "Piper";
        npc->text = "Right back at you, Blue.";
        CHECK(captions.frame(gen.value(), npc, false, t0 + 200ms) == npc);
        CHECK(echo->delivered());
        CHECK(captions.idle());

        // When NPC finishes at +600ms, echo must NOT re-flash as a ghost caption!
        CHECK(!captions.frame(gen.value(), {}, false, t0 + 600ms));
        CHECK(captions.idle());

        // echo_holds_reply short line ("hi") uses 2000ms floor (matching LineTiming::readingTime), NOT 3000ms.
        auto held_echo = std::make_shared<presentation::DialogueCaption>();
        held_echo->generation = gen.value();
        held_echo->cancellation = cancel.token();
        held_echo->speaker = "RANGROO";
        held_echo->text = "hi";
        held_echo->silent_player_echo = true;
        held_echo->echo_holds_reply = true;
        captions.enqueue(held_echo);
        const auto t1 = t0 + 1000ms;
        CHECK(captions.frame(gen.value(), {}, false, t1) == held_echo);
        CHECK(captions.frame(gen.value(), {}, false, t1 + 1900ms) == held_echo);
        CHECK(!captions.frame(gen.value(), {}, false, t1 + 2050ms));
        CHECK(held_echo->delivered());

        // P1-1: a pending echo_holds_reply immediately replaces a non-holding local echo and computes
        // expiration from started_at (Send time) instead of doubling the hold.
        auto local_preview = std::make_shared<presentation::DialogueCaption>();
        local_preview->generation = gen.value();
        local_preview->cancellation = cancel.token();
        local_preview->speaker = "RANGROO";
        local_preview->text = "Hold this echo properly.";
        local_preview->silent_player_echo = true;
        local_preview->echo_holds_reply = false;
        captions.enqueue(local_preview);
        const auto t_send = t0 + 5000ms;
        CHECK(captions.frame(gen.value(), {}, false, t_send) == local_preview);
        CHECK(captions.idle_for_filler());

        // Server echo_holds_reply arrives 1000ms after Send with started_at = t_send.
        // Reading time for 24 chars = 1500 + 24*55 = 2820ms from t_send -> expires at t_send + 2820ms.
        auto server_held = std::make_shared<presentation::DialogueCaption>();
        server_held->generation = gen.value();
        server_held->cancellation = cancel.token();
        server_held->speaker = "RANGROO";
        server_held->text = "Hold this echo properly.";
        server_held->silent_player_echo = true;
        server_held->echo_holds_reply = true;
        server_held->started_at = t_send;
        captions.enqueue(server_held);
        CHECK(captions.frame(gen.value(), {}, false, t_send + 1000ms) == server_held);
        CHECK(local_preview->delivered());
        CHECK(!captions.idle_for_filler());
        CHECK(captions.frame(gen.value(), {}, false, t_send + 2700ms) == server_held);
        CHECK(!captions.frame(gen.value(), {}, false, t_send + 2850ms));
        CHECK(server_held->delivered());
    }

    // 5. FillerTurn::prepare accepts "input_audio" (voice turns) as well as "input_text", rejects "input_voice",
    //    and coexists with an active instant local typed echo (captions.idle_for_filler()) without cancelling on frame 1.
    {
        const auto gen = RuntimeGeneration::initial();
        core::CancellationSource turn_src{gen};
        const auto make_wire = [&](std::string_view type) {
            return std::string{R"({"type":")"} + std::string{type} +
                R"(","protocol_version":2,"session_id":"sess:p6","request_id":"req:1","turn_id":"turn:1","generation":)" +
                std::to_string(gen.value()) +
                R"(,"context_sequence":1,"capabilities":["dialogue.native_turn","dialogue.turn_ownership","dialogue.filler.v1"],"payload":{"intent":"conversation","control":{"mode":"STANDARD","audience":"normal"}}})";
        };
        const auto text_filler = client::FillerTurn::prepare(
            make_wire("input_text"), "sess:p6", "req:1", "turn:1", 1, turn_src.token());
        CHECK(text_filler != nullptr);
        const auto audio_filler = client::FillerTurn::prepare(
            make_wire("input_audio"), "sess:p6", "req:1", "turn:1", 1, turn_src.token());
        CHECK(audio_filler != nullptr);
        const auto dead_voice_filler = client::FillerTurn::prepare(
            make_wire("input_voice"), "sess:p6", "req:1", "turn:1", 1, turn_src.token());
        CHECK(dead_voice_filler == nullptr);

        // P0-3: Instant local typed echo (both pending before frame() and active after frame()) must NOT cancel FillerTurn.
        presentation::DialogueCaptions filler_captions;
        auto typed_preview = std::make_shared<presentation::DialogueCaption>();
        typed_preview->generation = gen.value();
        typed_preview->cancellation = turn_src.token();
        typed_preview->speaker = "RANGROO";
        typed_preview->text = "How is Diamond City today?";
        typed_preview->silent_player_echo = true;
        typed_preview->echo_holds_reply = false;
        filler_captions.enqueue(typed_preview);
        struct StubPlayback final {
            bool start_filler(const core::CancellationToken&, std::uint64_t, audio::FillerSamples, float) noexcept {
                return true;
            }
        } stub_playback;
        // Frame N+1 host order: submit_filler_capture() runs BEFORE subtitle_frame() promotes typed_preview from pending_.
        CHECK(!filler_captions.idle());
        CHECK(filler_captions.idle_for_filler());
        CHECK(!text_filler->play(stub_playback, turn_src.token(), gen.value(), filler_captions.idle_for_filler(), 1.0F));
        CHECK(!text_filler->token.is_cancelled());
        // After subtitle_frame() promotes typed_preview to active_, it remains idle for filler too.
        CHECK(filler_captions.frame(gen.value(), {}, false, presentation::DialogueCaptions::Clock::now()) == typed_preview);
        CHECK(!filler_captions.idle());
        CHECK(filler_captions.idle_for_filler());
        CHECK(!text_filler->play(stub_playback, turn_src.token(), gen.value(), filler_captions.idle_for_filler(), 1.0F));
        CHECK(!text_filler->token.is_cancelled());
        // Pumping filler with ineligible (e.g. non-echo reply active -> idle_for_filler() == false) cancels it.
        auto npc_text = std::make_shared<presentation::DialogueCaption>();
        npc_text->generation = gen.value();
        npc_text->cancellation = turn_src.token();
        npc_text->speaker = "Piper";
        npc_text->text = "Busy as ever.";
        filler_captions.enqueue(npc_text);
        CHECK(!filler_captions.idle_for_filler());
        CHECK(!text_filler->play(stub_playback, turn_src.token(), gen.value(), filler_captions.idle_for_filler(), 1.0F));
        CHECK(text_filler->token.is_cancelled());
    }
}

void test_p7b_menu_pause_and_afterglow() {
    using namespace synth;
    using namespace std::chrono_literals;

    // 1. Untargeted Scene Note parity: MenuBridge + MenuBridgeCodec + MenuPanels allow
    //    standingNoteRead / standingNoteSave / standingNoteClear with empty group_ (rid=1 and rid=0),
    //    while preserving strict rid==1 enforcement when group_ is non-empty.
    {
        core::CancellationSource session{core::RuntimeGeneration::initial()};
        const auto t0 = core::SnapshotClock::now();
        core::WorldState world{"Sanctuary Hills", "SanctuaryExt", "Commonwealth", "Clear", false, 100};
        world.scene = core::SceneIdentity{0x0000DD77U, 0x0000003CU, "Fallout4.esm", "Fallout4.esm"};
        const core::ActorSnapshot player{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:p7b"};
        const core::ActorSnapshot marcy{
            0x0001A4DAU, "Marcy Long", {300, 0, 0}, "Fallout4.esm", "save:p7b", true, false, false, false, false, 10,
            "HumanRace", "female", "FemaleBoston", false, 100.0, 100.0, {}, true, {}, "unavailable",
            "alive", "normal", false, 0.0, false, false, false, std::nullopt, 0x00019FD9U, "Fallout4.esm"};
        auto snap = std::make_shared<core::RuntimeSnapshot>(
            core::Game::fallout4, core::RuntimeVariant::flat, session.token().generation(), 1, t0,
            core::WorldPose{{0, 0, 0}, core::UnitVector3::from({1, 0, 0}), core::UnitVector3::from({0, 0, 1})},
            std::nullopt, std::nullopt, std::nullopt, player, std::vector<core::ActorSnapshot>{marcy},
            100, world);

        struct FakeActorRow {
            std::string form_id, origin_plugin, base_form_id, base_origin_plugin, runtime_actor_id;
        };
        struct FakeReceipt {
            core::RuntimeGeneration generation{core::RuntimeGeneration::initial()};
            std::uint64_t sequence{1};
            std::string session_id{"sess:p7b"};
            std::string context_request_id{"ctx:1"};
            std::string playthrough_id{"save:p7b"};
            std::optional<core::SceneIdentity> scene;
            std::vector<FakeActorRow> actors;
        };
        auto receipt = std::make_shared<const FakeReceipt>(FakeReceipt{
            session.token().generation(), 1, "sess:p7b", "ctx:1", "save:p7b", world.scene, {}});

        // 1a. Untargeted chat (empty rows) grants Scene Note capabilities and accepts rid=1 (menu.js) and rid=0.
        client::MenuBridgeCodec codec;
        CHECK(codec.ready(R"({"version":1,"action":"ready","nonce":"n1","page":"1-2-3-4"})", "n1"));
        client::MenuBridgeCodec::Permissions perms{};
        perms.chat = perms.send = perms.controls = perms.advanced = true;
        perms.read_note = perms.save_note = perms.clear_note = true;
        const auto opened = codec.open(*snap, session.token(), "tok1", {}, perms, true);
        CHECK(!opened.empty());
        const auto wheel_opening = codec.opening();
        const auto make_cmd = [&](std::uint64_t opening_serial, std::uint64_t req, std::string_view action,
                                  std::string_view extra = {}) {
            std::string out = R"({"version":1,"page":"1-2-3-4","token":"tok1","generation":")" +
                std::to_string(session.token().generation().value()) +
                R"(","opening":")" + std::to_string(opening_serial) +
                R"(","request":)" + std::to_string(req) +
                R"(,"action":")" + std::string{action} + R"(")";
            if (!extra.empty()) {
                out.push_back(',');
                out.append(extra);
            }
            out.push_back('}');
            return out;
        };
        const auto to_chat = codec.command(*snap, make_cmd(wheel_opening.serial, 1, "chat"));
        CHECK(to_chat.receive.size() >= 2);
        CHECK(to_chat.receive[0].find("standingNoteRead") != std::string::npos);
        CHECK(to_chat.receive[0].find("standingNoteSave") != std::string::npos);
        CHECK(to_chat.receive[0].find("standingNoteClear") != std::string::npos);
        const auto chat_opening = codec.opening();

        // Out-of-range rid=2 or missing rid is rejected.
        CHECK(!codec.command(*snap, make_cmd(chat_opening.serial, 2, "standingNoteRead", R"("rid":2)")).dispatch.has_value());
        CHECK(!codec.command(*snap, make_cmd(chat_opening.serial, 3, "standingNoteRead")).dispatch.has_value());

        // rid=1 (as sent by menu.js) produces a valid row=0 ticket and dispatches through MenuPanels!
        const auto read_ev = codec.command(*snap, make_cmd(chat_opening.serial, 4, "standingNoteRead", R"("rid":1)"));
        CHECK(read_ev.dispatch.has_value());
        CHECK(read_ev.dispatch->command.action == core::MenuBridge::Action::read_note);
        CHECK(read_ev.dispatch->command.row == 0U);
        CHECK(read_ev.dispatch->actor.form == 0U);

        using Panels = client::MenuPanels<std::shared_ptr<const FakeReceipt>>;
        Panels panels;
        std::shared_ptr<Panels::Work> captured_work;
        const auto disp_reply = panels.dispatch(codec, snap, *read_ev.dispatch, session.token(), receipt,
            [&](std::shared_ptr<Panels::Work> work) {
                captured_work = std::move(work);
                return true;
            });
        CHECK(disp_reply.empty() && captured_work != nullptr);
        captured_work->run([&] { return receipt; },
            [](std::string_view, std::string) { return std::pair<int, std::string>{200, ""}; },
            [](std::string_view type, std::string_view, const auto&) {
                CHECK(type == "scene.note.read");
                return std::pair<int, std::string>{200, R"({"ok":true,"type":"scene.note","text":"Rainy night in Sanctuary","expires_in":3600})"};
            });
        CHECK(panels.due());
        const auto read_reply = panels.poll(codec, *snap, receipt);
        CHECK(read_reply.find("Rainy night in Sanctuary") != std::string::npos);

        // Save with rid=0 succeeds after read.
        const auto save_ev = codec.command(*snap, make_cmd(chat_opening.serial, 5, "standingNoteSave",
                                                           R"("rid":0,"text":"Radstorm rolling in")"));
        CHECK(save_ev.dispatch.has_value());
        CHECK(save_ev.dispatch->command.action == core::MenuBridge::Action::save_note);
        CHECK(save_ev.dispatch->command.row == 0U);
        captured_work.reset();
        CHECK(panels.dispatch(codec, snap, *save_ev.dispatch, session.token(), receipt,
            [&](std::shared_ptr<Panels::Work> work) {
                captured_work = std::move(work);
                return true;
            }).empty() && captured_work != nullptr);
        captured_work->run([&] { return receipt; },
            [](std::string_view, std::string) { return std::pair<int, std::string>{200, ""}; },
            [](std::string_view type, std::string_view text, const auto&) {
                CHECK(type == "scene.note.save" && text == "Radstorm rolling in");
                return std::pair<int, std::string>{200, R"({"ok":true,"type":"scene.note","text":"Radstorm rolling in","expires_in":3600})"};
            });
        const auto save_reply = panels.poll(codec, *snap, receipt);
        CHECK(save_reply.find("Radstorm rolling in") != std::string::npos);

        // Clear with rid=1 succeeds after save.
        const auto clear_ev = codec.command(*snap, make_cmd(chat_opening.serial, 6, "standingNoteClear", R"("rid":1)"));
        CHECK(clear_ev.dispatch.has_value());
        CHECK(clear_ev.dispatch->command.action == core::MenuBridge::Action::clear_note);
        CHECK(clear_ev.dispatch->command.row == 0U);
        captured_work.reset();
        CHECK(panels.dispatch(codec, snap, *clear_ev.dispatch, session.token(), receipt,
            [&](std::shared_ptr<Panels::Work> work) {
                captured_work = std::move(work);
                return true;
            }).empty() && captured_work != nullptr);
        captured_work->run([&] { return receipt; },
            [](std::string_view, std::string) { return std::pair<int, std::string>{200, ""}; },
            [](std::string_view type, std::string_view, const auto&) {
                CHECK(type == "scene.note.clear");
                return std::pair<int, std::string>{200, R"({"ok":true,"type":"scene.note","text":null,"expires_in":0})"};
            });
        const auto clear_reply = panels.poll(codec, *snap, receipt);
        CHECK(clear_reply.find(R"("status":"ready")") != std::string::npos);

        // 1b. Targeted chat (non-empty rows) still requires rid=1 and rejects rid=0.
        client::MenuBridgeCodec targeted_codec;
        CHECK(targeted_codec.ready(R"({"version":1,"action":"ready","nonce":"n2","page":"1-2-3-4"})", "n2"));
        const std::vector<client::MenuBridgeCodec::Row> rows{{0x0001A4DAU, "Marcy Long", "", true, 300}};
        CHECK(!targeted_codec.open(*snap, session.token(), "tok1", rows, perms, true).empty());
        const auto t_wheel = targeted_codec.opening();
        CHECK(!targeted_codec.command(*snap, make_cmd(t_wheel.serial, 1, "chat")).receive.empty());
        const auto t_chat = targeted_codec.opening();
        CHECK(!targeted_codec.command(*snap, make_cmd(t_chat.serial, 2, "standingNoteRead", R"("rid":0)")).dispatch.has_value());
        const auto t_read = targeted_codec.command(*snap, make_cmd(t_chat.serial, 3, "standingNoteRead", R"("rid":1)"));
        CHECK(t_read.dispatch.has_value() && t_read.dispatch->command.row == 1U);
    }

    // 2. AutoPortraits retry_without_penalty: menu-induced stale invalidations never burn MAX_ATTEMPTS
    //    and retry promptly (3s) instead of waiting AUTOMATIC_PAUSE (15s).
    {
        client::AutoPortraits portraits;
        const auto t0 = core::SnapshotClock::now();
        portraits.enable(true, t0);
        core::CancellationSource session{core::RuntimeGeneration::initial()};
        core::WorldState world{"Sanctuary Hills", "SanctuaryExt", "Commonwealth", "Clear", false, 100};
        const core::ActorSnapshot player{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:p7b"};
        const core::ActorSnapshot marcy{
            0x0001A4DAU, "Marcy Long", {300, 0, 0}, "Fallout4.esm", "save:p7b", true, false, false, false, false, 10,
            "HumanRace", "female", "FemaleBoston", false, 100.0, 100.0, {}, true, {}, "unavailable",
            "alive", "normal", false, 0.0, false, false, false, std::nullopt, 0x00019FD9U, "Fallout4.esm"};
        const core::RuntimeSnapshot snap{
            core::Game::fallout4, core::RuntimeVariant::flat, session.token().generation(), 1, t0,
            core::WorldPose{{0, 0, 0}, core::UnitVector3::from({1, 0, 0}), core::UnitVector3::from({0, 0, 1})},
            std::nullopt, std::nullopt, std::nullopt, player, {marcy}, 100, world};

        auto chk = portraits.observe(snap, t0, session.token());
        CHECK(chk && chk->actor.form == 0x0001A4DAU);
        chk->mark_missing(false);
        CHECK(!portraits.observe(snap, t0 + 1s, session.token()));

        // Simulate 5 consecutive menu-open stale interruptions: must NEVER exhaust MAX_ATTEMPTS=3.
        auto now = t0 + 20s;
        for (int i = 0; i < 5; ++i) {
            const auto cand = portraits.next_render_candidate(snap, now, session.token(), true);
            CHECK(cand && cand->actor.form == 0x0001A4DAU);
            portraits.finish_render(cand->key, false, {}, now, true);
            // Not ready after 1s, ready after 4s (much faster than 15s AUTOMATIC_PAUSE).
            CHECK(!portraits.next_render_candidate(snap, now + 1s, session.token(), true).has_value());
            now += 4s;
        }
        const auto final_cand = portraits.next_render_candidate(snap, now, session.token(), true);
        CHECK(final_cand && final_cand->actor.form == 0x0001A4DAU);
        portraits.finish_render(final_cand->key, true, "img-marcy", now);
        CHECK(portraits.image_for(final_cand->key) == "img-marcy");
    }

#if defined(_WIN32)
    // 3. IsolatedPortrait multi-chunk AssetPipe draining: up to 12 polls within 3ms budget per frame,
    //    early exit on ready/failed/stale, and 25s default timeout.
    {
        using IP = client::IsolatedPortrait;
        static_assert(IP::default_timeout_ms == 25000);
        static_assert(IP::default_max_polls_per_frame == 12);
        static_assert(IP::default_poll_budget == 3ms);

        // Drains 10 pending chunks and finishes ready in a SINGLE frame.
        std::size_t calls = 0;
        const auto t_start = std::chrono::steady_clock::now();
        auto clock_now = t_start;
        const auto fake_now = [&] { return clock_now; };
        const auto r1 = IP::drain_polls([&] {
            ++calls;
            clock_now += 100us;
            return calls == 10 ? IP::State::ready : IP::State::pending;
        }, 12, 3ms, fake_now);
        CHECK(r1 == IP::State::ready && calls == 10);

        // Caps at max_polls=12 when still pending within budget.
        calls = 0;
        clock_now = t_start;
        const auto r2 = IP::drain_polls([&] {
            ++calls;
            clock_now += 100us;
            return IP::State::pending;
        }, 12, 3ms, fake_now);
        CHECK(r2 == IP::State::pending && calls == 12);

        // Stops early when time budget (3ms) is reached.
        calls = 0;
        clock_now = t_start;
        const auto r3 = IP::drain_polls([&] {
            ++calls;
            clock_now += 1ms;
            return IP::State::pending;
        }, 12, 3ms, fake_now);
        CHECK(r3 == IP::State::pending && calls == 3);

        // Stops immediately on failed or stale.
        calls = 0;
        const auto r4 = IP::drain_polls([&] {
            ++calls;
            return calls == 2 ? IP::State::stale : IP::State::pending;
        }, 12, 3ms, fake_now);
        CHECK(r4 == IP::State::stale && calls == 2);
    }
#endif
}

void test_p8_recent_context_and_afterglow() {
    using namespace synth;

    // 1. Recent Context persistence across player turns: lines bound to a session/Spectator recent-context
    //    token MUST survive cancellation of per-turn dialogue tokens (begin_player_turn()), while still
    //    clearing on Spectator/session withdrawal, explicit removal, or save load / generation change.
    {
        auto& panel = ChatPanel::get();
        const auto gen1 = RuntimeGeneration::initial();
        const auto gen2 = RuntimeGeneration::from_value(gen1.value() + 1);
        panel.bind(gen1.value());

        core::CancellationSource session{gen1};
        core::CancellationSource recent_owner{session.token()};
        core::CancellationSource turn1{session.token()};
        core::CancellationSource turn2{session.token()};

        // Turn 1 NPC line added with session/Spectator recent_owner (NOT turn1).
        panel.addRecent(gen1.value(), false, "Piper", "Watch your step out here.", recent_owner.token());
        {
            const auto lines = panel.recent(gen1.value());
            CHECK(lines[0] && lines[0]->speaker == "Piper" && lines[0]->text == "Watch your step out here.");
            CHECK(!lines[1]);
        }

        // Player starts Turn 2 -> Turn 1's dialogue token is cancelled! Turn 1's line MUST stay visible.
        turn1.cancel();
        {
            const auto lines = panel.recent(gen1.value());
            CHECK(lines[0] && lines[0]->speaker == "Piper" && lines[0]->text == "Watch your step out here.");
            CHECK(!lines[1]);
        }

        // Turn 2 NPC line added, then Turn 2 is cancelled for Turn 3 -> BOTH lines remain (newest first).
        panel.addRecent(gen1.value(), false, "Nick Valentine", "Looks like trouble ahead.", recent_owner.token());
        turn2.cancel();
        {
            const auto lines = panel.recent(gen1.value());
            CHECK(lines[0] && lines[0]->speaker == "Nick Valentine");
            CHECK(lines[1] && lines[1]->speaker == "Piper");
            CHECK(!lines[2]);
        }

        // Explicit per-line removal removes only the targeted line.
        panel.removeRecent(gen1.value(), "Piper", "Watch your step out here.", 0);
        {
            const auto lines = panel.recent(gen1.value());
            CHECK(lines[0] && lines[0]->speaker == "Nick Valentine");
            CHECK(!lines[1]);
        }

        // Spectator policy withdrawal (or hard_halt) cancels recent_owner -> immediately hides prior lines,
        // while a fresh Spectator-epoch owner admits new lines cleanly.
        recent_owner.cancel();
        {
            const auto lines = panel.recent(gen1.value());
            CHECK(!lines[0]);
        }
        core::CancellationSource recent_owner_2{session.token()};
        panel.addRecent(gen1.value(), false, "Codsworth", "Fresh cup of tea, mum?", recent_owner_2.token());
        {
            const auto lines = panel.recent(gen1.value());
            CHECK(lines[0] && lines[0]->speaker == "Codsworth");
            CHECK(!lines[1]);
        }

        // Save load / generation change clears Recent Context cleanly.
        panel.bind(gen2.value());
        CHECK(!panel.recent(gen2.value())[0]);
        CHECK(!panel.recent(gen1.value())[0]);
        panel.bind(0);
    }

    // 1b. SpectatorSync Recent Context isolation & barrier parity:
    //     - Normal / unmarked lines (Spectator OFF or NPC-to-NPC/narrator) survive ALL Spectator transitions
    //       (OFF -> ON -> OFF, rev 1 -> 2, rev 2 -> 3, grant revocation).
    //     - Spectator-marked lines withdraw IMMEDIATELY on the exact game-thread barrier frame for BOTH
    //       even (ON -> OFF, rev 1 -> 2) and odd (rev 1 -> 3) transitions, without waiting for sync RTT.
    {
        constexpr const char* kEpoch = "11111111-2222-3333-4444-555555555555";
        struct SpectatorWire final : client::IHttpTransport {
            std::string epoch;
            std::atomic<std::uint64_t> server_rev{1};
            std::atomic<int> sync_calls{0};
            explicit SpectatorWire(std::string ep) : epoch{std::move(ep)} {}
            client::HttpResult send(const client::HttpRequest& req, const client::Cancelled& cancelled) override {
                if (cancelled && cancelled()) return {client::TransportFailure::cancelled, {}};
                if (req.target == "/api/v1/spectator/sync") {
                    const auto rev = server_rev.load(std::memory_order_acquire);
                    const auto parsed = json::parse(req.body);
                    const auto applied = protocol_native::spectator_revision(protocol_native::required(parsed, "applied_revision"));
                    const auto body = json::write(json::Value{protocol_native::object({
                        {"schema", "synth.spectator.state.v1"},
                        {"epoch", epoch},
                        {"revision", std::to_string(rev)},
                        {"enabled", (rev % 2) == 1},
                        {"applied_revision", std::to_string(applied <= rev ? applied : rev)},
                    })});
                    sync_calls.fetch_add(1, std::memory_order_release);
                    return {client::TransportFailure::none, client::HttpResponse{200, "application/json", body}};
                }
                return {client::TransportFailure::none, client::HttpResponse{404, "application/json", "{}"}};
            }
            void cancel_all() noexcept override {}
        };

        auto& panel = ChatPanel::get();
        const auto gen1 = RuntimeGeneration::initial();
        panel.bind(gen1.value());

        core::CancellationSource session{gen1};
        core::CancellationSource recent_owner{session.token()};
        SpectatorWire wire{kEpoch};
        client::SynthClient sc{wire, {.runtime_session_id = "sess:spec", .runtime_variant = "flat",
                                      .client_version = "0.1.0", .runtime_version = "1.11.240",
                                      .capabilities = {"dialogue.text"}, .protocol_version = 2}};
        tasks::TaskLanes lanes{{tasks::LaneConfig{"network", 8, 2, 4}}, 1};
        {
            client::SpectatorSync spectator{{sc, lanes, session.token()}};

            // Unmarked normal line added while Spectator is OFF (rev 0).
            panel.addRecent(gen1.value(), false, "Piper", "Normal line before Spectator",
                            spectator.recent_token(recent_owner.token(), std::nullopt));

            // Spectator enabled at rev 1 via init/reconnect grant.
            spectator.grant(gen1.value(), protocol_native::SpectatorGrant{
                .epoch = kEpoch, .revision = 1, .enabled = true, .binding = "bind-1"});

            // Add one Spectator-marked line (rev 1) and one unmarked NPC-to-NPC line during Spectator ON.
            panel.addRecent(gen1.value(), false, "Nick Valentine", "Spectator rev 1 line",
                            spectator.recent_token(recent_owner.token(), std::uint64_t{1}));
            panel.addRecent(gen1.value(), false, "Codsworth", "Unmarked NPC-to-NPC line",
                            spectator.recent_token(recent_owner.token(), std::nullopt));
            {
                const auto lines = panel.recent(gen1.value());
                CHECK(lines[0] && lines[0]->speaker == "Codsworth");
                CHECK(lines[1] && lines[1]->speaker == "Nick Valentine");
                CHECK(lines[2] && lines[2]->speaker == "Piper");
                CHECK(!lines[3]);
            }

            // Spectator turns OFF on server: rev 1 -> EVEN rev 2.
            wire.server_rev.store(2, std::memory_order_release);
            spectator.pump();  // submits sync task for rev 1 -> server replies rev 2
            const auto deadline_rev2 = std::chrono::steady_clock::now() + 3s;
            while (std::chrono::steady_clock::now() < deadline_rev2) {
                spectator.pump();  // Barrier frame applies EVEN rev 2 as soon as sync returns
                if (spectator.recent_token(recent_owner.token(), std::uint64_t{1}).is_cancelled()) break;
                std::this_thread::sleep_for(5ms);
            }
            CHECK(wire.sync_calls.load(std::memory_order_acquire) >= 1);
            CHECK(!spectator.acknowledged().has_value());  // Even rev 2 is never acknowledged()
            {
                // Rev 1 Spectator line MUST be withdrawn immediately; BOTH unmarked lines MUST survive!
                const auto lines = panel.recent(gen1.value());
                CHECK(lines[0] && lines[0]->speaker == "Codsworth");
                CHECK(lines[1] && lines[1]->speaker == "Piper");
                CHECK(!lines[2]);
            }
            // A late stale rev-1 Spectator line must also be rejected (cancelled token).
            CHECK(spectator.recent_token(recent_owner.token(), std::uint64_t{1}).is_cancelled());

            // Spectator turns ON again: EVEN rev 2 -> ODD rev 3 via grant.
            // Prior unmarked normal lines MUST still survive!
            spectator.grant(gen1.value(), protocol_native::SpectatorGrant{
                .epoch = kEpoch, .revision = 3, .enabled = true, .binding = "bind-2"});
            panel.addRecent(gen1.value(), false, "Preston Garvey", "Spectator rev 3 line",
                            spectator.recent_token(recent_owner.token(), std::uint64_t{3}));
            {
                const auto lines = panel.recent(gen1.value());
                CHECK(lines[0] && lines[0]->speaker == "Preston Garvey");
                CHECK(lines[1] && lines[1]->speaker == "Codsworth");
                CHECK(lines[2] && lines[2]->speaker == "Piper");
                CHECK(!lines[3]);
            }

            // Wrong generation grant is ignored.
            spectator.grant(gen1.value() + 99, std::nullopt);
            CHECK(panel.recent(gen1.value())[0] && panel.recent(gen1.value())[0]->speaker == "Preston Garvey");

            // Spectator revoked via grant(nullopt): rev-3 Spectator line withdrawn, unmarked lines survive.
            spectator.grant(gen1.value(), std::nullopt);
            {
                const auto lines = panel.recent(gen1.value());
                CHECK(lines[0] && lines[0]->speaker == "Codsworth");
                CHECK(lines[1] && lines[1]->speaker == "Piper");
                CHECK(!lines[2]);
            }

            // Hard halt cancels recent_owner -> withdraws remaining unmarked lines.
            recent_owner.cancel();
            CHECK(!panel.recent(gen1.value())[0]);

            session.cancel();
            lanes.shutdown(tasks::ShutdownMode::cancel_pending);
        }
        panel.bind(0);
    }

    // 2. AutoPortraits manual refresh surviving stale abort (retry_without_penalty + was_refresh = true).
    {
        client::AutoPortraits portraits;
        const auto t0 = SnapshotClock::now();
        portraits.enable(true, t0);
        core::CancellationSource session{RuntimeGeneration::initial()};
        core::WorldState world{"Sanctuary Hills", "SanctuaryExt", "Commonwealth", "Clear", false, 100};
        const core::ActorSnapshot player{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:p8"};
        const core::ActorSnapshot marcy{
            0x0001A4DAU, "Marcy Long", {300, 0, 0}, "Fallout4.esm", "save:p8", true, false, false, false, false, 10,
            "HumanRace", "female", "FemaleBoston", false, 100.0, 100.0, {}, true, {}, "unavailable",
            "alive", "normal", false, 0.0, false, false, false, std::nullopt, 0x00019FDCU, "Fallout4.esm"};
        const core::RuntimeSnapshot snap{
            core::Game::fallout4, RuntimeVariant::flat, session.token().generation(), 1, t0,
            WorldPose{{0, 0, 0}, UnitVector3::from({1, 0, 0}), UnitVector3::from({0, 0, 1})},
            std::nullopt, std::nullopt, std::nullopt, player, {marcy}, 100, world};

        const auto marcy_key = client::AutoPortraits::actor_key(marcy);
        portraits.on_managed(marcy_key, "sess-1", "img-old", t0);
        portraits.request_refresh(marcy_key, t0);

        const auto first = portraits.next_render_candidate(snap, t0 + 2s, session.token(), true);
        CHECK(first && first->refresh && first->actor.form == 0x0001A4DAU);

        // Stale abort on a refresh candidate must re-queue it after 3s instead of dropping it forever.
        portraits.finish_render(first->key, false, {}, t0 + 2s, true, true);
        CHECK(!portraits.next_render_candidate(snap, t0 + 3s, session.token(), true).has_value());
        const auto retried = portraits.next_render_candidate(snap, t0 + 6s, session.token(), true);
        CHECK(retried && retried->refresh && retried->actor.form == 0x0001A4DAU);
        portraits.finish_render(retried->key, true, "img-new", t0 + 6s, false, true);
        CHECK(portraits.image_for(marcy_key) == "img-new");

        // Perpetually-stale manual refresh is bounded by MAX_REFRESH_STALE_RETRIES so it cannot starve waiting_.
        auto t_cap = t0 + 20s;
        portraits.request_refresh(marcy_key, t_cap);
        for (int attempt = 0; attempt <= client::AutoPortraits::MAX_REFRESH_STALE_RETRIES; ++attempt) {
            const auto cand = portraits.next_render_candidate(snap, t_cap + 2s, session.token(), true);
            CHECK(cand && cand->refresh && cand->actor.form == 0x0001A4DAU);
            portraits.finish_render(cand->key, false, {}, t_cap + 2s, true, true);
            t_cap += 6s;
        }
        CHECK(!portraits.next_render_candidate(snap, t_cap + 6s, session.token(), true).has_value());
    }

#if defined(_WIN32)
    // 3. IsolatedPortrait poll failure diagnostics distinguish every stale/failed cause.
    {
        using IP = client::IsolatedPortrait;
        const auto c1 = IP::classify_poll(false, 1, 1, false, IP::Result::pending, true);
        CHECK(c1.state == IP::State::stale && std::string_view{c1.detail} == "no_ticket");
        const auto c2 = IP::classify_poll(true, 5, 6, false, IP::Result::pending, true);
        CHECK(c2.state == IP::State::stale && std::string_view{c2.detail} == "gen_changed");
        const auto c3 = IP::classify_poll(true, 5, 5, true, IP::Result::pending, true);
        CHECK(c3.state == IP::State::failed && std::string_view{c3.detail} == "client_timeout");
        const auto c4 = IP::classify_poll(true, 5, 5, true, IP::Result::pending, false);
        CHECK(c4.state == IP::State::stale && std::string_view{c4.detail} == "client_timeout_not_current");
        const auto c5 = IP::classify_poll(true, 5, 5, false, IP::Result::cancelled, true, true);
        CHECK(c5.state == IP::State::stale && std::string_view{c5.detail} == "api_cancelled_gen");
        const auto c6 = IP::classify_poll(true, 5, 5, false, IP::Result::cancelled, false, false);
        CHECK(c6.state == IP::State::stale && std::string_view{c6.detail} == "api_cancelled_not_current");
        const auto c7 = IP::classify_poll(true, 5, 5, false, IP::Result::cancelled, true, false);
        CHECK(c7.state == IP::State::stale && std::string_view{c7.detail} == "api_cancelled_other");
        const auto c8 = IP::classify_poll(true, 5, 5, false, IP::Result::failed, true, false);
        CHECK(c8.state == IP::State::failed && std::string_view{c8.detail} == "api_failed");
        const auto c9 = IP::classify_poll(true, 5, 5, false, IP::Result::failed, false, false);
        CHECK(c9.state == IP::State::stale && std::string_view{c9.detail} == "api_failed_not_current");
        const auto c10 = IP::classify_poll(true, 5, 5, false, IP::Result::invalid, true, false);
        CHECK(c10.state == IP::State::stale && std::string_view{c10.detail} == "api_invalid");
        const auto c11 = IP::classify_poll(true, 5, 5, false, IP::Result::ready, true, false);
        CHECK(c11.state == IP::State::ready && std::string_view{c11.detail} == "ready");
    }
#endif
}

void test_p9_hotkey_portrait_browser() {
    using namespace synth;
    using namespace std::chrono_literals;

    // 1. AutoPortraits portrait media ID & URL resolution: preserve real media/<sha256> and profile/... IDs,
    //    never overwrite them with placeholders ("stored"/"present"/"manual"), and never emit bogus URLs.
    {
        client::AutoPortraits portraits;
        const auto t0 = SnapshotClock::now();
        portraits.enable(true, t0);
        const std::string key = client::AutoPortraits::actor_key("save:p9", "Fallout4.esm", 0x0001A4DAU);
        CHECK(key == "save:p9|fallout4.esm|0x0001A4DA");
        CHECK(key == client::wire_actor_key(protocol_native::Identity{"0x0001A4DA", "Fallout4.esm", "save:p9", "Marcy Long"}));

        const std::string media_id = "media/0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef";
        const std::string media_id_v2 = "media/fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210";
        const std::string profile_id = "profile/preston_garvey.png";

        CHECK(client::AutoPortraits::is_portrait_media_id(media_id));
        CHECK(client::AutoPortraits::is_portrait_media_id(profile_id));
        CHECK(!client::AutoPortraits::is_portrait_media_id("stored"));
        CHECK(!client::AutoPortraits::is_portrait_media_id("present"));
        CHECK(!client::AutoPortraits::is_portrait_media_id("manual"));
        CHECK(!client::AutoPortraits::is_portrait_media_id("/ui/images/synth.png"));
        CHECK(!client::AutoPortraits::is_portrait_media_id("media/"));
        CHECK(!client::AutoPortraits::is_portrait_media_id("profile/"));
        CHECK(!client::AutoPortraits::is_portrait_media_id("media/../secret"));
        CHECK(!client::AutoPortraits::is_portrait_media_id("media/bad\"quote"));

        CHECK(client::AutoPortraits::portrait_url_for("http://127.0.0.1:8110/synth/", media_id) ==
              "http://127.0.0.1:8110/synth/media.php/" + media_id);
        CHECK(client::AutoPortraits::portrait_url_for("http://127.0.0.1:8110/synth", profile_id) ==
              "http://127.0.0.1:8110/synth/data/pictures/" + profile_id);
        CHECK(client::AutoPortraits::portrait_url_for("http://127.0.0.1:8110/synth", "stored").empty());
        CHECK(client::AutoPortraits::portrait_url_for("http://127.0.0.1:8110/synth", "present").empty());
        CHECK(client::AutoPortraits::portrait_url_for("http://127.0.0.1:8110/synth", "manual").empty());
        CHECK(client::AutoPortraits::portrait_url_for("http://127.0.0.1:8110/synth", "/ui/images/synth.png").empty());
        CHECK(client::AutoPortraits::portrait_url_for("", media_id).empty());

        // Real media ID stored via finish_render is preserved even if a later call passes empty or placeholder.
        portraits.finish_render(key, true, media_id, t0);
        CHECK(portraits.image_for(key) == media_id);
        portraits.finish_render(key, true, "", t0 + 1s);
        CHECK(portraits.image_for(key) == media_id);
        portraits.on_managed(key, "", "manual", t0 + 2s);
        CHECK(portraits.image_for(key) == media_id);

        // A newer real media ID replaces the older one cleanly.
        portraits.finish_render(key, true, media_id_v2, t0 + 3s);
        CHECK(portraits.image_for(key) == media_id_v2);
        CHECK(client::AutoPortraits::portrait_url_for("http://127.0.0.1:8110/synth", portraits.image_for(key)) ==
              "http://127.0.0.1:8110/synth/media.php/" + media_id_v2);

        // Empty finish_render for an NPC with no prior ID stores placeholder "stored", which never produces a URL.
        const std::string key2 = client::AutoPortraits::actor_key("save:p9", "Fallout4.esm", 0x00019FDCU);
        portraits.finish_render(key2, true, "", t0 + 4s);
        CHECK(portraits.image_for(key2) == "stored");
        CHECK(client::AutoPortraits::portrait_url_for("http://127.0.0.1:8110/synth", portraits.image_for(key2)).empty());
        // Once a real server media ID arrives, it upgrades the placeholder.
        portraits.on_managed(key2, "", media_id, t0 + 5s);
        CHECK(portraits.image_for(key2) == media_id);
        CHECK(portraits.image_for("save:p9|FALLOUT4.ESM|0x00019FDC") == media_id);
    }

    // 1b. Portrait commit & enrollment invariants:
    //     - decode_visual_response carries portrait_media and code ("portrait_kept").
    //     - encode_visual_capture permits only_if_missing on isolated npc_portrait (not player_portrait).
    //     - on_managed with empty image_id never marks confirmed_missing without a server answer.
    //     - on_status_confirmed caches saved portrait across reactivation and marks missing only on confirmed server answer.
    //     - VisualCapture delivers committed portrait_media.media_id, kept id, and retryable failure/cancel.
    {
        const std::string uploaded_hash(64, '1');
        const std::string committed_hash(64, '2');
        const std::string existing_hash(64, '3');
        const std::string committed_id = "media/" + committed_hash;
        const std::string existing_id = "media/" + existing_hash;

        const std::string stored_wire = json::write(json::Value{protocol_native::object({
            {"schema", "synth.visual_context.response.v1"},
            {"request_id", "req-p1"},
            {"turn_id", "turn-p1"},
            {"generation", std::uint64_t{1}},
            {"capture_id", "cap-p1"},
            {"ok", true},
            {"status", "success"},
            {"record_id", std::uint64_t{7}},
            {"portrait_media", protocol_native::media_value({committed_id, "image/jpeg", committed_hash, 4096})},
        })});
        const auto decoded_stored = protocol_native::decode_visual_response(stored_wire);
        CHECK(decoded_stored.ok && decoded_stored.portrait_media &&
              decoded_stored.portrait_media->media_id == committed_id);

        const std::string kept_wire = json::write(json::Value{protocol_native::object({
            {"schema", "synth.visual_context.response.v1"},
            {"request_id", "req-p2"},
            {"turn_id", "turn-p2"},
            {"generation", std::uint64_t{1}},
            {"capture_id", "cap-p2"},
            {"ok", true},
            {"status", "success"},
            {"record_id", std::uint64_t{8}},
            {"code", "portrait_kept"},
            {"portrait_media", protocol_native::media_value({existing_id, "image/jpeg", existing_hash, 4096})},
        })});
        const auto decoded_kept = protocol_native::decode_visual_response(kept_wire);
        CHECK(decoded_kept.ok && decoded_kept.code == "portrait_kept" &&
              decoded_kept.portrait_media && decoded_kept.portrait_media->media_id == existing_id);

        protocol_native::EventContext ctx;
        ctx.session_id = "session:flat:test";
        ctx.request_id = "req-iso-1";
        ctx.turn_id = "turn-iso-1";
        ctx.runtime_variant = "flat";
        ctx.generation = 1;
        ctx.protocol_version = 2;
        ctx.context_sequence = 1;
        const protocol_native::Media jpeg_ref{"media/" + uploaded_hash, "image/jpeg", uploaded_hash, 2048};
        const protocol_native::Identity subject{"0x0001A4DA", "Fallout4.esm", "save:afg1", "Marcy Long"};
        const auto encoded_iso = protocol_native::encode_visual_capture(
            ctx, "cap-iso-1", "npc_portrait", "isolated", jpeg_ref, std::nullopt, subject, {}, {}, true);
        const auto parsed_iso = json::parse(encoded_iso);
        CHECK(protocol_native::text(parsed_iso, "perspective") == "isolated");
        CHECK(parsed_iso.find("only_if_missing") && parsed_iso.find("only_if_missing")->as_bool());

        bool player_only_if_missing_rejected = false;
        try {
            (void)protocol_native::encode_visual_capture(
                ctx, "cap-iso-2", "player_portrait", "isolated", jpeg_ref, std::nullopt, subject, {}, {}, true);
        } catch (const std::invalid_argument&) {
            player_only_if_missing_rejected = true;
        }
        CHECK(player_only_if_missing_rejected);

        client::AutoPortraits portraits;
        const auto t0 = SnapshotClock::now();
        portraits.set_session("session:afg1");
        portraits.enable(true, t0);
        core::CancellationSource session{RuntimeGeneration::initial()};
        core::WorldState world{"Sanctuary Hills", "SanctuaryExt", "Commonwealth", "Clear", false, 100};
        const core::ActorSnapshot player{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:afg1"};
        const core::ActorSnapshot marcy{
            0x0001A4DAU, "Marcy Long", {300, 0, 0}, "Fallout4.esm", "save:afg1", true, false, false, false, false, 10,
            "HumanRace", "female", "FemaleBoston", false, 100.0, 100.0, {}, true, {}, "unavailable",
            "alive", "normal", false, 0.0, false, false, false, std::nullopt, 0x00019FD9U, "Fallout4.esm"};
        const core::RuntimeSnapshot snap{
            core::Game::fallout4, RuntimeVariant::flat, session.token().generation(), 1, t0,
            WorldPose{{0, 0, 0}, UnitVector3::from({1, 0, 0}), UnitVector3::from({0, 0, 1})},
            std::nullopt, std::nullopt, std::nullopt, player, {marcy}, 100, world};
        const auto marcy_key = client::AutoPortraits::actor_key(marcy);
        CHECK(marcy_key == client::wire_actor_key(client::wire_identity(marcy)));

        // Empty on_managed must NOT mark confirmed_missing without a server answer.
        portraits.on_managed(marcy_key, "session:afg1", "", t0);
        CHECK(!portraits.next_render_candidate(snap, t0 + 30s, session.token(), true).has_value());

        // Confirmed missing from server status enables capture; cancelled capture stays retryable.
        portraits.on_status_confirmed(marcy_key, "session:afg1", false, "", false, true, t0 + 31s);
        const auto cand1 = portraits.next_render_candidate(snap, t0 + 37s, session.token(), true);
        CHECK(cand1 && cand1->actor.form == 0x0001A4DAU);
        portraits.finish_render(cand1->key, false, {}, t0 + 37s, true, false);
        CHECK(portraits.image_for(marcy_key).empty());
        const auto cand2 = portraits.next_render_candidate(snap, t0 + 41s, session.token(), true);
        CHECK(cand2 && cand2->actor.form == 0x0001A4DAU);
        portraits.finish_render(cand2->key, true, committed_id, t0 + 41s, false, false);
        CHECK(portraits.image_for(marcy_key) == committed_id);

        // Saved portrait survives reactivation: status confirmation caches existing id and does not schedule capture.
        client::AutoPortraits reactivated;
        reactivated.set_session("session:afg1-reload");
        reactivated.enable(true, t0);
        reactivated.on_status_confirmed("save:afg1|Fallout4.esm|0x0001A4DA", "session:afg1-reload",
                                        true, existing_id, false, true, t0);
        CHECK(reactivated.image_for(marcy_key) == existing_id);
        CHECK(!reactivated.next_render_candidate(snap, t0 + 30s, session.token(), true).has_value());

        // Kept result without media must still schedule a status read even when activation already cached an image.
        reactivated.recheck_after_kept(marcy_key, t0 + 31s);
        const auto recheck = reactivated.observe(snap, t0 + 31s, session.token());
        CHECK(recheck && recheck->key == marcy_key);
        recheck->mark_present("profile/marcy_gallery.png", false);
        CHECK(!reactivated.observe(snap, t0 + 32s, session.token()));
        CHECK(reactivated.image_for(marcy_key) == "profile/marcy_gallery.png");
    }

    // 2. MenuBridgeCodec opening with initial_chat=true and portrait=false advertises initialChat/chat and omits npcPortrait,
    //    and interactState("choose", rows, 0, extras) omits invented default quick actions (CHIM 4 1:1 parity).
    {
        client::MenuBridgeCodec codec;
        const std::string probe = R"({"version":1,"action":"ready","page":"1-2-3-4","nonce":"9"})";
        CHECK(codec.ready(probe, "9"));
        core::CancellationSource session{RuntimeGeneration::initial()};
        core::WorldState world{"Sanctuary Hills", "SanctuaryExt", "Commonwealth", "Clear", false, 100};
        world.scene = core::SceneIdentity{0x0000DD77U, 0x0000003CU, "Fallout4.esm", "Fallout4.esm"};
        const core::ActorSnapshot player{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:p9"};
        const core::ActorSnapshot npc{
            0x0001A4DAU, "Marcy Long", {200, 0, 0}, "Fallout4.esm", "save:p9", true, false, false, false, false, 10,
            "HumanRace", "female", "FemaleBoston", false, 100.0, 100.0, {}, true, {}, "unavailable",
            "alive", "normal", false, 0.0, false, false, false, std::nullopt, 0x00019FDCU, "Fallout4.esm"};
        const core::RuntimeSnapshot snap{
            core::Game::fallout4, RuntimeVariant::flat, session.token().generation(), 1, SnapshotClock::now(),
            WorldPose{{0, 0, 0}, UnitVector3::from({1, 0, 0}), UnitVector3::from({0, 0, 1})},
            std::nullopt, std::nullopt, std::nullopt, player, {npc}, 100, world};
        const std::vector<client::MenuBridgeCodec::Row> rows{{npc.form_id(), npc.name(), {}, true, 200}};
        client::MenuBridgeCodec::Permissions perms{};
        perms.chat = true;
        perms.send = true;
        perms.portrait = false;
        perms.initial_chat = true;
        const auto opened = codec.open(snap, session.token(), "tok-1", rows, perms, true);
        CHECK(!opened.empty());
        CHECK(opened.find("\"initialChat\"") != std::string::npos);
        CHECK(opened.find("\"chat\"") != std::string::npos);
        CHECK(opened.find("\"npcPortrait\"") == std::string::npos);

        // CHIM 4 1:1 Interact state: empty actions omits "actions" array completely.
        const core::MenuBridge::InteractRows empty_rows;
        const auto choose_msg = codec.interactState("choose", empty_rows, 0, empty_rows);
        CHECK(!choose_msg.empty());
        CHECK(choose_msg.find("\"actions\"") == std::string::npos);
    }

    // 3. Player server page URL frameability guard (playthrough validation).
    {
        CHECK(ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/configuration?tab=player&ingame=1"));
        CHECK(ui::is_frameable_server_page_url("http://127.0.0.1:8110/synth/ui/configuration?tab=player&ingame=1&diary=1"));
        CHECK(ui::is_frameable_server_page_url(
            "http://127.0.0.1:8110/synth/ui/configuration?tab=player&ingame=1&playthrough=save:p9-uuid_1"));
        CHECK(!ui::is_frameable_server_page_url(
            "http://127.0.0.1:8110/synth/ui/configuration?tab=player&ingame=1&playthrough=bad space"));
    }
}

void test_p10_client_native_p0() {
    using namespace synth;

    // 1. B-7.1 & B-7.3: BA2 v1, v7, v8 voice archives and <Mod>.ba2 naming without " - ".
    {
        using namespace synth::voice;
        const auto root = std::filesystem::temp_directory_path() /
            ("synth-p10-ba2-" + std::to_string(SnapshotClock::now().time_since_epoch().count()));
        CHECK(std::filesystem::create_directory(root));
        struct Cleanup {
            std::filesystem::path root;
            ~Cleanup() { std::error_code ignored; std::filesystem::remove_all(root, ignored); }
        } cleanup{root};

        const auto write_ba2 = [&](const std::filesystem::path& path, std::uint32_t version, const std::string& entry_name) {
            std::ofstream output{path, std::ios::binary | std::ios::trunc};
            const auto number = [&](std::uint64_t value, std::size_t size) {
                for (std::size_t i = 0; i < size; ++i) output.put(static_cast<char>((value >> (8 * i)) & 255));
            };
            output.write("BTDX", 4);
            number(version, 4);
            output.write("GNRL", 4);
            number(1, 4);
            number(60 + 64'000, 8);
            number(0, 8);
            number(0, 8);
            number(60, 8);
            number(0, 4);
            number(64'000, 4);
            number(0, 4);
            output << std::string(64'000, 'v');
            number(entry_name.size(), 2);
            output << entry_name;
        };

        // Next-Gen BA2 v7 and Anniversary Edition BA2 v8 both extract cleanly.
        const auto ng_archive = root / "Fallout4 - Voices.ba2";
        write_ba2(ng_archive, 7, "sound/voice/Fallout4.esm/NPCMHancock/line01.fuz");
        SampleIndex index;
        index.scan(root, {"Fallout4.esm"}, [] { return false; });
        CHECK(index.unsupported_archives() == 0);
        CHECK(index.samples().size() == 1);
        CHECK(index.samples().contains("npcmhancock"));

        write_ba2(ng_archive, 8, "sound/voice/Fallout4.esm/NPCMNickValentine/line01.fuz");
        index.scan(root, {"Fallout4.esm"}, [] { return false; });
        CHECK(index.unsupported_archives() == 0);
        CHECK(index.samples().size() == 1);
        CHECK(index.samples().contains("npcmnickvalentine"));

        // Mod archive named <Mod>.ba2 without " - " is also scanned.
        std::filesystem::remove(ng_archive);
        const auto mod_archive = root / "CompanionMod.ba2";
        write_ba2(mod_archive, 8, "sound/voice/CompanionMod.esp/NPCFCustomVoice/hello.fuz");
        index.scan(root, {"CompanionMod.esp"}, [] { return false; });
        CHECK(index.unsupported_archives() == 0);
        CHECK(index.samples().size() == 1);
        CHECK(index.samples().contains("npcfcustomvoice"));

        // Unsupported version (e.g. v2 / v99) is still counted as unsupported.
        write_ba2(mod_archive, 99, "sound/voice/CompanionMod.esp/NPCFCustomVoice/hello.fuz");
        index.scan(root, {"CompanionMod.esp"}, [] { return false; });
        CHECK(index.unsupported_archives() == 1);
        CHECK(index.samples().empty());
    }

    // 2. B-7.3: Unavailable voice count = known BGSVoiceTypes missing from discovered samples (deduped, safe only).
    {
        using namespace synth::voice;
        SampleIndex::Samples discovered;
        Sample preston_sample;
        preston_sample.voice_id = "npcmpreston";
        discovered["npcmpreston"] = std::move(preston_sample);
        const std::vector<std::string> known{"NPCMPreston", "NPCMHancock", "npcmhancock", "NPCMNickValentine", "../bad"};
        CHECK(compute_unavailable_voice_count(known, discovered) == 2);
    }

    // 3. Plain-HTTP LAN Server.BaseUrl accepted with AllowRemote=true; public HTTP still rejected.
    {
        for (const char* lan_url : {
                 "http://192.168.1.50:8110/synth",
                 "http://10.0.0.15:8110/synth/",
                 "http://172.16.4.20:8110/synth/",
                 "http://169.254.10.2:8110/synth/",
                 "http://100.64.2.5:8110/synth/",
                 "http://server-host:8110/synth/",
                 "http://dwemer-rig.local:8110/synth/",
                 "http://box.lan:8110/synth/",
                 "http://[fd00::1]:8110/synth/",
             }) {
            const auto parsed = config::parse(std::string{"[Server]\nAllowRemote=true\nBaseUrl="} + lan_url + "\n");
            CHECK(parsed.server.allow_remote);
            CHECK(parsed.server.base_url.back() == '/');

            bool rejected_without_allow_remote = false;
            try {
                (void)config::parse(std::string{"[Server]\nAllowRemote=false\nBaseUrl="} + lan_url + "\n");
            } catch (const config::ConfigError&) {
                rejected_without_allow_remote = true;
            }
            CHECK(rejected_without_allow_remote);
        }

        // Public non-LAN plain HTTP still requires HTTPS.
        for (const char* public_http : {"http://example.com/synth/", "http://8.8.8.8:8110/synth/"}) {
            bool rejected = false;
            try {
                (void)config::parse(std::string{"[Server]\nAllowRemote=true\nBaseUrl="} + public_http + "\n");
            } catch (const config::ConfigError&) {
                rejected = true;
            }
            CHECK(rejected);
        }
    }

    // 4. B-1.1, B-1.2, B-1.4: SYNTH_mcm.ini defaults, runtime wiring, MCM unbind (0), extended hotkeys, AutoActivate order.
    {
        // Defaults match settings_catalog.hpp.
        const config::Config defaults;
        CHECK(defaults.extended.activate_humanoids == 0);
        CHECK(defaults.extended.activate_followers == 0);
        CHECK(defaults.extended.activate_ghouls == 0);
        CHECK(defaults.extended.activate_synths == 0);
        CHECK(defaults.extended.activate_super_mutants == 0);
        CHECK(defaults.extended.activate_robots == 2);
        CHECK(defaults.extended.activate_creatures_mode == 2);
        CHECK(defaults.extended.activate_guards == 0);
        CHECK(defaults.extended.seat_search_radius == 1500);
        CHECK(defaults.extended.seat_max_height_delta == 256);
        CHECK(std::fabs(defaults.extended.seat_duration_game_hours - 6.0) < 1e-6);
        CHECK(defaults.extended.seat_allow_owned);
        CHECK(std::fabs(defaults.extended.voice_max_recording_seconds - 15.0) < 1e-6);

        config::Config cfg;
        const std::string mcm_ini =
            "[Hotkeys]\n"
            "RecentContext=60\n"
            "ConfigureNpc=62\n"
            "ReleaseOrders=63\n"
            "Utilities=64\n"
            "[AutoActivate]\n"
            "Humanoids=0\n"
            "Followers=0\n"
            "Ghouls=2\n"
            "Synths=1\n"
            "Guards=0\n"
            "NamedOnly=true\n"
            "[Perception]\n"
            "Enabled=false\n"
            "[Seat]\n"
            "SearchRadius=2400\n"
            "MaxHeightDelta=350\n"
            "DurationGameHours=4.5\n"
            "AllowOwned=false\n"
            "[PipVision]\n"
            "Gestures=false\n"
            "[Voice]\n"
            "MaxRecordingSeconds=12.5\n";
        config::merge_extended_text(cfg, mcm_ini);
        CHECK(cfg.hotkeys.recent_context == 60);
        CHECK(cfg.hotkeys.configure_npc == 62);
        CHECK(cfg.hotkeys.release_orders == 63);
        CHECK(cfg.hotkeys.utilities == 64);
        CHECK(cfg.extended.activate_humanoids == 0);
        CHECK(cfg.extended.activate_ghouls == 2);
        CHECK(cfg.extended.activate_synths == 1);
        CHECK(cfg.extended.activate_named_only);
        CHECK(!cfg.extended.perception_enabled);
        CHECK(cfg.extended.seat_search_radius == 2400);
        CHECK(cfg.extended.seat_max_height_delta == 350);
        CHECK(std::fabs(cfg.extended.seat_duration_game_hours - 4.5) < 1e-6);
        CHECK(!cfg.extended.seat_allow_owned);
        CHECK(!cfg.extended.pip_vision_gestures);
        CHECK(std::fabs(cfg.extended.voice_max_recording_seconds - 12.5) < 1e-6);

        // Explicit 0 in SYNTH_mcm.ini unbinds a previously configured hotkey.
        config::merge_extended_text(cfg, "[Hotkeys]\nRecentContext=0\nUtilities=0\n");
        CHECK(cfg.hotkeys.recent_context == 0);
        CHECK(cfg.hotkeys.utilities == 0);
        CHECK(cfg.hotkeys.configure_npc == 62);

        // Extended hotkeys also parse directly from SYNTH_custom.ini [Hotkeys].
        const auto from_custom = config::parse(
            "[Hotkeys]\nRecentContext=59\nConfigureNpc=61\nReleaseOrders=62\nUtilities=63\n");
        CHECK(from_custom.hotkeys.recent_context == 59);
        CHECK(from_custom.hotkeys.configure_npc == 61);
        CHECK(from_custom.hotkeys.release_orders == 62);
        CHECK(from_custom.hotkeys.utilities == 63);

        // Granular AutoActivate runtime filtering:
        // - NamedOnly uses is_unique() (not name-word heuristics)
        // - Off (2) blocks automatic activation but STILL ALLOWS manual activation
        // - Followers overrides race kind
        // - Guards uses is_guard() and only raises the mode (never lowers Auto -> Off)
        // - CreaturesMode=0 (Auto) allows automatic creature activation
        // - Unmatched race kind resolves to Off (2)
        const auto piper = core::ActorSnapshot{0x1001, "Piper", {100, 0, 0}, "Fallout4.esm", "save:p10",
                                               true, false, false, false, false, 10, "HumanRace"}
                               .with_is_unique(true);
        const auto settler = core::ActorSnapshot{0x1002, "Generic Named Settler", {100, 0, 0}, "Fallout4.esm", "save:p10",
                                                 true, false, false, false, false, 10, "HumanRace"}
                                 .with_is_unique(false);
        const auto hancock = core::ActorSnapshot{0x1003, "Hancock", {100, 0, 0}, "Fallout4.esm", "save:p10",
                                                 true, false, false, false, false, 10, "GhoulRace"}
                                 .with_is_unique(true);
        const auto nick = core::ActorSnapshot{0x1004, "Nick Valentine", {100, 0, 0}, "Fallout4.esm", "save:p10",
                                              true, false, false, false, false, 10, "SynthGen2Race"}
                              .with_is_unique(true);
        CHECK(targeting::extended_activation_allowed(piper, cfg.activation, cfg.extended, true));
        CHECK(!targeting::extended_activation_allowed(settler, cfg.activation, cfg.extended, true));   // NamedOnly -> !is_unique
        CHECK(targeting::extended_activation_allowed(settler, cfg.activation, cfg.extended, false));   // Manual still allowed
        CHECK(!targeting::extended_activation_allowed(hancock, cfg.activation, cfg.extended, true));   // Ghouls=2 (Off) blocks auto
        CHECK(targeting::extended_activation_allowed(hancock, cfg.activation, cfg.extended, false));   // Off STILL allows manual
        CHECK(!targeting::extended_activation_allowed(nick, cfg.activation, cfg.extended, true));      // Synths=1 (Manual)
        CHECK(targeting::extended_activation_allowed(nick, cfg.activation, cfg.extended, false));      // Manual allowed

        // Guard only raises the numeric mode (0=Auto < 1=Manual < 2=Off): Humanoids=0 + Guards=2 -> 2 (Off),
        // Humanoids=0 + Guards=1 -> 1 (Manual), Humanoids=2 + Guards=0 -> stays 2 (Off).
        config::ExtendedMcmConfig guard_cfg;
        guard_cfg.activate_humanoids = 0;
        guard_cfg.activate_guards = 2;
        const auto diamond_guard = core::ActorSnapshot{0x1005, "Diamond City Security", {100, 0, 0}, "Fallout4.esm", "save:p10",
                                                       true, false, false, false, false, 10, "HumanRace"}
                                       .with_is_guard(true);
        CHECK(targeting::discovery_mode(diamond_guard, cfg.activation, guard_cfg) == 2);
        guard_cfg.activate_guards = 1;
        CHECK(targeting::discovery_mode(diamond_guard, cfg.activation, guard_cfg) == 1);
        guard_cfg.activate_humanoids = 2;
        guard_cfg.activate_guards = 0;
        CHECK(targeting::discovery_mode(diamond_guard, cfg.activation, guard_cfg) == 2);

        // Followers overrides race kind (e.g., Ghoul follower when Ghouls=2 Off, Followers=0 Auto -> Auto).
        config::ExtendedMcmConfig follower_cfg;
        follower_cfg.activate_ghouls = 2;
        follower_cfg.activate_followers = 0;
        const core::ActorSnapshot hancock_follower{0x1006, "Hancock", {100, 0, 0}, "Fallout4.esm", "save:p10",
                                                   true, false, false, false, false, 10, "GhoulRace", {}, {}, true};
        CHECK(targeting::discovery_mode(hancock_follower, cfg.activation, follower_cfg) == 0);

        // CreaturesMode=0 (Auto) works for creature actors; unmatched race kind resolves to Off (2).
        config::ExtendedMcmConfig creature_cfg;
        creature_cfg.activate_creatures_mode = 0;
        const core::ActorSnapshot dogmeat{0x1007, "Dogmeat", {100, 0, 0}, "Fallout4.esm", "save:p10",
                                          true, false, false, false, false, 10, "DogmeatRace"};
        CHECK(targeting::discovery_mode(dogmeat, cfg.activation, creature_cfg) == 0);
        CHECK(targeting::extended_activation_allowed(dogmeat, cfg.activation, creature_cfg, true));
        const core::ActorSnapshot unknown_kind{0x1008, "Mystery", {100, 0, 0}, "Fallout4.esm", "save:p10",
                                               true, false, false, false, false, 10, "AlienUnknownRace"};
        CHECK(targeting::discovery_mode(unknown_kind, cfg.activation, creature_cfg) == 2);

        // ToggleRecentContext session-live state.
        ui::recent_context_initialized.store(false, std::memory_order_release);
        ui::recent_context_enabled.store(false, std::memory_order_release);
        ui::init_recent_context_enabled(true);
        CHECK(ui::is_recent_context_enabled());
        CHECK(!ui::toggle_recent_context_enabled());
        CHECK(!ui::is_recent_context_enabled());
        ui::set_recent_context_enabled(true);
        CHECK(ui::is_recent_context_enabled());
    }

    // 5. SeatOrderWatch keeps seated orders without a wall-clock cap while preserving walk/no-progress retries.
    {
        using namespace synth::runtime;
        const auto t0 = SeatOrderWatch::Clock::now();
        SeatOrderWatch w;
        SeatReason reason{};
        w.begin(t0);
        w.target(SeatKind::furniture, 0x100, 300.0F, t0);
        // No-progress still triggers retry during walk.
        SeatSample walking{false, true, false, 1, 300.0F};
        CHECK(w.check(walking, t0 + std::chrono::seconds{6}, reason) == SeatStep::retry);
        CHECK(reason == SeatReason::no_progress);
        // Once seated, no 5-minute wall-clock cap ends the order (in-game clock owns DurationGameHours).
        SeatSample seated{false, true, true, 1, 0.0F};
        CHECK(w.check(seated, t0 + std::chrono::seconds{7}, reason) == SeatStep::keep);
        CHECK(reason == SeatReason::seated);
        CHECK(w.check(seated, t0 + std::chrono::minutes{60}, reason) == SeatStep::keep);
    }
}

void test_f4_utilities_stay_open() {
    using namespace synth;
    using Codec = client::MenuBridgeCodec;
    using Utility = Codec::UtilityAction;
    const auto gen = core::RuntimeGeneration::from_value(84);
    core::CancellationSource owner{gen};
    const core::ActorSnapshot player{0x14, "Nate", {0, 0, 0}, "Fallout4.esm", "save:util"};
    const core::ActorSnapshot npc{0x1A4D7, "Preston", {10, 0, 0}, "Fallout4.esm", "save:util", true};
    const core::WorldState world{"Sanctuary", "SanctuaryExt", "Commonwealth", "Clear", false, 100,
                                 core::SceneIdentity{0x100, 0x3C, "Fallout4.esm", "Fallout4.esm"}};
    const core::WorldPose pose{{0, 0, 0}, core::UnitVector3::from({0, 1, 0}), core::UnitVector3::from({0, 0, 1})};
    const core::RuntimeSnapshot scene{core::Game::fallout4, core::RuntimeVariant::flat, gen, 1,
                                      core::SnapshotClock::now(), pose, std::nullopt, std::nullopt, std::nullopt,
                                      player, {npc}, 100, world};

    constexpr std::string_view kReady = R"({"version":1,"page":"1-2-3-4","action":"ready","nonce":"u1"})";
    const auto make_cmd = [](std::string_view action, std::uint64_t opening, std::uint64_t req,
                             std::string_view extra = "") {
        return std::string{R"({"version":1,"page":"1-2-3-4","token":"tok-util","generation":"84","opening":")"} +
               std::to_string(opening) + R"(","request":)" + std::to_string(req) + R"(,"action":")" +
               std::string{action} + "\"" + std::string{extra} + "}";
    };

    // 1. All long-running Utilities actions keep the opening alive so live progress updates in place.
    {
        Codec codec;
        CHECK(codec.ready(kReady, "u1"));
        Codec::Permissions perms{};
        perms.voice_ticket = 19;
        perms.initialize = true;
        perms.locations = true;
        perms.quest_stop = true;
        perms.map_tiles = true;
        const auto opened = codec.open(scene, owner.token(), "tok-util", {}, perms, true);
        CHECK(!opened.empty());
        const auto op = codec.opening().serial;
        CHECK(op != 0);

        const auto init_start = codec.command(scene, make_cmd("initializeStart", op, 1));
        CHECK(!init_start.closed && init_start.receive.empty());
        CHECK(init_start.utility == Utility::initialize_start);
        CHECK(codec.opening().serial == op);

        const utilities::InitializeReadback init_running{true, true, false, utilities::InitializeReadback::Step::locations,
                                                         1, 3, utilities::InitializeReadback::Outcome::none, 2};
        const auto init_msg = codec.initialize_progress(init_running);
        CHECK(!init_msg.empty());
        CHECK(codec.initialize_progress(init_running).empty());
        codec.initialize_resend();
        CHECK(!codec.initialize_progress(init_running).empty());

        const auto init_stop = codec.command(scene, make_cmd("initializeStop", op, 2));
        CHECK(!init_stop.closed && init_stop.receive.empty());
        CHECK(init_stop.utility == Utility::initialize_stop);
        CHECK(codec.opening().serial == op);

        const auto voice_start = codec.command(scene, make_cmd("voiceImport", op, 3));
        CHECK(!voice_start.closed && voice_start.receive.empty());
        CHECK(voice_start.voice.has_value() && voice_start.voice->ticket == 19 && !voice_start.voice->cancel);
        CHECK(codec.opening().serial == op);

        const voice::Progress voice_running{voice::Progress::Phase::running, true, false, 12, 0, 40};
        const auto voice_msg = codec.voice_progress(19, voice_running);
        CHECK(!voice_msg.empty());
        CHECK(codec.voice_progress(19, voice_running).empty());
        codec.voice_resend();
        CHECK(!codec.voice_progress(19, voice_running).empty());

        const auto voice_stop = codec.command(scene, make_cmd("voiceCancel", op, 4));
        CHECK(!voice_stop.closed && voice_stop.receive.empty());
        CHECK(voice_stop.voice.has_value() && voice_stop.voice->ticket == 19 && voice_stop.voice->cancel);
        CHECK(codec.opening().serial == op);

        const auto loc_start = codec.command(scene, make_cmd("locationsExport", op, 5));
        CHECK(!loc_start.closed && loc_start.receive.empty());
        CHECK(loc_start.utility == Utility::locations_start);
        CHECK(codec.opening().serial == op);

        const utilities::LocationReadback loc_running{utilities::LocationReadback::Phase::sending, 120, 45, 40, 0};
        const auto loc_msg = codec.location_progress(loc_running);
        CHECK(!loc_msg.empty());
        CHECK(codec.location_progress(loc_running).empty());
        codec.location_resend();
        CHECK(!codec.location_progress(loc_running).empty());

        const auto loc_stop = codec.command(scene, make_cmd("locationsStop", op, 6));
        CHECK(!loc_stop.closed && loc_stop.receive.empty());
        CHECK(loc_stop.utility == Utility::locations_stop);
        CHECK(codec.opening().serial == op);

        const auto quests_stop = codec.command(scene, make_cmd("questsStopAll", op, 7));
        CHECK(!quests_stop.closed && quests_stop.receive.empty());
        CHECK(quests_stop.utility == Utility::quests_stop);
        CHECK(codec.opening().serial == op);

        const utilities::QuestStopReadback quests_busy{utilities::QuestStopReadback::Phase::busy, 0};
        const auto quests_msg = codec.quest_stop_state(quests_busy);
        CHECK(!quests_msg.empty());
        CHECK(codec.quest_stop_state(quests_busy).empty());
        codec.quest_stop_resend();
        CHECK(!codec.quest_stop_state(quests_busy).empty());

        // Extra fields are rejected without closing the opening.
        const auto bad = codec.command(scene, make_cmd("voiceImport", op, 8, R"(,"extra":true)"));
        CHECK(!bad.closed && !bad.voice.has_value() && codec.opening().serial == op);

        // Explicit close cleanly revokes the opening.
        const auto closed = codec.command(scene, make_cmd("close", op, 9));
        CHECK(closed.closed && codec.opening().serial == 0);
    }

    // 2. Missing grants refuse utility actions without closing; cancelled session revokes cleanly.
    {
        Codec codec;
        CHECK(codec.ready(kReady, "u1"));
        Codec::Permissions perms{};
        perms.voice_ticket = 21;
        perms.initialize = false;
        perms.locations = false;
        perms.quest_stop = false;
        CHECK(!codec.open(scene, owner.token(), "tok-util", {}, perms, true).empty());
        const auto op = codec.opening().serial;

        CHECK(codec.command(scene, make_cmd("initializeStart", op, 1)).utility == Utility::none);
        CHECK(codec.command(scene, make_cmd("locationsExport", op, 2)).utility == Utility::none);
        CHECK(codec.command(scene, make_cmd("questsStopAll", op, 3)).utility == Utility::none);
        CHECK(codec.opening().serial == op);

        owner.cancel();
        const auto stale = codec.command(scene, make_cmd("voiceImport", op, 4));
        CHECK(stale.closed && !stale.voice.has_value() && codec.opening().serial == 0);
    }
}

int main() {
    try {
        test_runtime_identity();
        test_combat_target_identity_and_unavailable_evidence();
        test_generation_and_cancellation();
        test_snapshot_values_and_immutability();
        test_priority_queue_reservations_and_halt();
        test_priority_queue_thread_safety();
        test_fake_runtime_flat_and_vr_pose_freshness();
        test_game_thread_dispatcher();
        test_voice_archive_bounds_and_cancellation();
        test_voice_types_reporting();
        test_dialogue_residency_tracker();
        test_smart_wait_notice_and_byte_limit();
        test_object_npc_parse_and_privacy();
        test_object_npc_store_and_cosave();
        test_object_npc_travel_drop_and_settings_refresh();
        test_musician_performance_probe_and_runtime_seams();
        test_music_performance_client_round_trip_and_timeout_protection();
        test_object_npc_all_kinds_presence_lifecycle_and_cancel();
        test_a107_5_parity_pack();
        test_a108_4_vr_talking_objects_and_diary_audio();
        test_p2_c1_prisma_settings_version_and_catalog_order();
        test_p5_prisma_settings_extended_and_server_proxy();
        test_p2_c2_plugin_sync_external_api_v5_and_allowlist();
        test_p3_c1_client_polish_and_lifecycle();
        test_fo11_merchant_stock();
        test_fo12_power_armor_detail_and_player_stats();
        test_p5_saves_popups_rollback_uuid_and_confirmation();
        test_p5_convo_portraits_and_guards();
        test_p6_client_dialogue_parity();
        test_p7b_menu_pause_and_afterglow();
        test_p8_recent_context_and_afterglow();
        test_p9_hotkey_portrait_browser();
        test_p10_client_native_p0();
        test_f4_utilities_stay_open();
        std::cout << "native tests passed (" << assertions << " assertions)\n";
        return 0;
    } catch (const std::exception& error) {
        std::cerr << error.what() << '\n';
        return 1;
    }
}
