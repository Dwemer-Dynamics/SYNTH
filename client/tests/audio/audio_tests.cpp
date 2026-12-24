#include "audio/dialogue_audio.hpp"
#include "audio/speech_animation.hpp"
#include "audio/speech_lease.hpp"
#include "audio/wave_silence.hpp"
#include "features/speech/BargeInGate.h"
#include "features/speech/HeadTracking.h"
#include "features/speech/MicCalibration.h"
#include "features/speech/VoiceMuteHold.h"
#include <cstdint>
#include <limits>
#include <vector>
#include <cmath>
#include <iostream>
#include <stdexcept>
#include <thread>
using namespace synth::audio;
#define CHECK(x) do { if (!(x)) throw std::runtime_error{#x}; } while(false)
int main() try {
    { // P49 speech polish: calibration, barge-in duck, exchange head tracking and the vanilla voice hold.
        using namespace std::chrono_literals;
        const auto t0 = std::chrono::steady_clock::now();
        synth::MicCalibration calibration;
        calibration.start(t0);
        auto now = t0;
        for (; now < t0 + 3s; now += 20ms) CHECK(calibration.feed(now, 200) == synth::MicCalibration::Step::NONE);
        CHECK(calibration.feed(now, 200) == synth::MicCalibration::Step::SPEAK_NOW);
        const auto speak = now;
        for (now += 20ms; now < speak + 4s; now += 20ms) (void)calibration.feed(now, 5000);
        CHECK(calibration.feed(now, 5000) == synth::MicCalibration::Step::FINISHED);
        CHECK(calibration.sensitivity() == 1000U); // sqrt(200 * 5000) = 1000
        calibration.start(now);
        for (auto quiet = now; quiet < now + 8s; quiet += 20ms) (void)calibration.feed(quiet, 900);
        CHECK(calibration.phase() == synth::MicCalibration::Phase::FAILED && !calibration.sensitivity());

        synth::BargeInGate gate;
        CHECK(gate.sample(t0, true, true).startTurn); // No confirm time: interrupts at once, as before.
        gate.configure(400ms);
        CHECK(gate.sample(t0, true, false).startTurn); // No NPC line: starts at once.
        auto decision = gate.sample(t0, true, true);
        CHECK(!decision.startTurn && decision.duck);
        CHECK(gate.sample(t0 + 100ms, false, true).duck); // Short gap keeps the duck.
        CHECK(!gate.sample(t0 + 500ms, false, true).duck && !gate.pending()); // Dropped: full volume again.
        (void)gate.sample(t0 + 1s, true, true);
        CHECK(gate.sample(t0 + 1s + 400ms, true, true).startTurn);

        auto& tracking = synth::HeadTracking::get();
        tracking.forgetAll();
        tracking.configure(true, 10s);
        const synth::HeadTracking::Actor npc{0x101, "Fallout4.esm", "save:a"}, player{0x14, "Fallout4.esm", "save:a"};
        const synth::HeadTracking::Exchange exchange{npc, player};
        auto commands = tracking.update(t0, exchange);
        CHECK(commands.size() == 1 && commands[0].kind == synth::HeadTracking::Command::Kind::LOOK_AT &&
              commands[0].actor == npc && commands[0].target == player); // The player is never turned.
        CHECK(tracking.isCurrent(0x101, commands[0].token));
        const auto look = commands[0].token;
        CHECK(tracking.update(t0 + 1s, exchange).empty()); // Same target: the head stays still.
        CHECK(tracking.update(t0 + 2s, std::nullopt).empty());
        commands = tracking.update(t0 + 12s, std::nullopt);
        CHECK(commands.size() == 1 && commands[0].kind == synth::HeadTracking::Command::Kind::RELEASE);
        CHECK(!tracking.isCurrent(0x101, look) && tracking.isCurrent(0x101, commands[0].token));
        tracking.configure(false, 10s);
        CHECK(tracking.update(t0 + 13s, exchange).empty() && tracking.trackedCount() == 0);
        tracking.forgetAll();

        synth::VoiceMuteHold hold;
        hold.configure(4s, true);
        hold.hold({0x101, "Fallout4.esm", "save:a"}, t0 + 4s);
        hold.hold({0x14, "Fallout4.esm", "save:a"}, t0 + 4s); // The player is never held.
        CHECK(hold.active(t0 + 3s).size() == 1 && hold.active(t0 + 4s).empty());
    }
    {
        const auto generation = synth::core::RuntimeGeneration::initial();
        synth::core::CancellationSource cancellation{generation};
        synth::runtime::RuntimeSpeechOwner owner{generation.value(), "request", "turn", "utterance",
            {0x101, "Fallout4.esm", "save:a"}, cancellation.token()};
        SpeechLease lease;
        std::vector<std::string> events;
        bool admit = true, clear = true, throws{};
        const SpeechOwnerPump pump = [&](const auto& requested, bool discard) {
            events.push_back(discard ? "discard" : requested ? requested->utterance_id : "release");
            if (requested && throws) throw std::runtime_error{"native admission failure"};
            return requested ? admit : clear;
        };
        CHECK(lease.maintain(owner, pump));
        CHECK(lease.maintain(owner, pump)); // Paused/no-animation pumps still maintain the exact actor lease.
        CHECK(events == std::vector<std::string>({"utterance", "utterance"}));
        for (const auto actor : {0x102U, 0x103U, 0x104U}) { // Human, Codsworth and other robots use copied IDs.
            auto next = owner; next.speaker.form_id = actor; next.utterance_id = "next";
            CHECK(lease.maintain(next, pump));
            CHECK(events[events.size()-2] == "release" && events.back() == "next");
        }
        CHECK(lease.release(pump) && !lease.owner());
        const auto calls = events.size();
        CHECK(lease.release(pump) && events.size() == calls);
        CHECK(lease.release(pump, true) && events.back() == "discard");
        admit = false;
        CHECK(!lease.maintain(owner, pump) && lease.owner());
        CHECK(lease.release(pump) && !lease.owner()); // Caller first stops audio, then cleans failed admission.
        admit = true; throws = true;
        CHECK(!lease.maintain(owner, pump) && lease.owner());
        CHECK(lease.release(pump) && !lease.owner());
        throws = false; CHECK(lease.maintain(owner, pump));
        clear = false;
        CHECK(!lease.release(pump) && lease.owner());
        auto replacement = owner; replacement.utterance_id = "replacement";
        CHECK(!lease.maintain(replacement, pump));
        CHECK(lease.owner()->utterance_id == "utterance"); // Failed restoration cannot admit a new clip.
        clear = true; CHECK(lease.release(pump));
        CHECK(lease.maintain(replacement, pump));
        cancellation.cancel();
        CHECK(!lease.maintain(owner, pump));
        CHECK(lease.owner()->utterance_id == "replacement"); // Stale input cannot clear current ownership.
        CHECK(lease.release(pump) && !lease.owner());
    }
    {
        const auto now = SpeechMergePermit::Clock::now();
        synth::core::CancellationSource owner{synth::core::RuntimeGeneration::initial()};
        SpeechMergePermit permit{42, owner.token()};
        CHECK(!permit.allows(42, now));
        permit.publish(now);
        bool worker_allowed{};
        std::thread worker{[&] { worker_allowed = permit.allows(42, now); }};
        worker.join(); CHECK(worker_allowed); // Native animation workers can merge, not write objects.
        CHECK(!permit.allows(43, now));
        CHECK(!permit.allows(42, now + std::chrono::milliseconds{250}));
        permit.revoke(); CHECK(!permit.allows(42, now));
        permit.publish(now); owner.cancel(); CHECK(!permit.allows(42, now));
    }
    {
        const SpeechAnimation lips{"A M F OO EE TH"};
        CHECK(lips.size() == 11);
        CHECK(lips.sample(0.1, 11.0, 1.0F)[0] > 0.9F);
        CHECK(lips.sample(2.1, 11.0, 1.0F)[2] > 0.9F); // closed lips, not jaw-open
        CHECK(lips.sample(4.1, 11.0, 1.0F)[3] > 0.9F);
        CHECK(lips.sample(6.1, 11.0, 1.0F)[5] > 0.9F);
        CHECK(lips.sample(8.1, 11.0, 1.0F)[1] > 0.9F);
        CHECK(lips.sample(10.1, 11.0, 1.0F)[6] > 0.9F);
        CHECK(lips.sample(1.1, 11.0, 1.0F) == MouthWeights{});
        CHECK(lips.sample(0.1, 11.0, 0.0F) == MouthWeights{}); // WAV silence overrides text
        CHECK(lips.sample(11.0, 11.0, 1.0F) == MouthWeights{});
        CHECK(lips.sample(0.1, 0.0, 1.0F) == MouthWeights{});
        CHECK(lips.sample(-1, 11.0, 1.0F) == MouthWeights{});
        CHECK(lips.sample(std::numeric_limits<double>::quiet_NaN(), 11.0, 1.0F) == MouthWeights{});
        CHECK(lips.sample(0.8,11.0,1.0F)[0] > 0 && lips.sample(0.8,11.0,1.0F)[0] < 1); // blend into rest
        CHECK(SpeechAnimation{""}.sample(0,1,1) == MouthWeights{});
        // Punctuation (! ? ; : . ,) closes the mouth to rest just like spaces do.
        for (const char* punct : {"!", "?", ";", ":", ".", ",", " "}) {
            const SpeechAnimation closed{punct};
            CHECK(closed.size() == 1 && closed.sample(0.5, 1.0, 1.0F) == MouthWeights{});
        }
        const SpeechAnimation exclaim{"A!"};
        CHECK(exclaim.size() == 2 && exclaim.sample(1.5, 2.0, 1.0F) == MouthWeights{});
        CHECK(SpeechAnimation{std::string(8193,'A')}.size() == 0);
        CHECK(speech_animation_interval(500) == std::chrono::microseconds{500});
    }
    auto generation = synth::core::RuntimeGeneration::initial();
    TtsQueue queue{generation, 3};
    CHECK(queue.enqueue({generation, 1, "npc_1", MediaId::same_origin("media_1")}) == EnqueueResult::accepted);
    CHECK(queue.enqueue({generation, 3, "npc_2", MediaId::same_origin("media_2")}) == EnqueueResult::accepted);
    CHECK(queue.enqueue({generation, 2, "npc_3", MediaId::same_origin("media_3")}) == EnqueueResult::invalid_sequence);
    CHECK(queue.start_next()->speaker_id == "npc_1"); CHECK(queue.finish_playing());
    CHECK(queue.cached(MediaId::same_origin("media_1")));
    auto next = synth::core::RuntimeGeneration::from_value(2); CHECK(queue.bind_generation(next) == 1);
    CHECK(queue.enqueue({generation, 4, "npc", MediaId::same_origin("old")}) == EnqueueResult::stale_generation);
    CHECK(queue.enqueue({next, 1, "npc", MediaId::same_origin("new")}) == EnqueueResult::accepted);
    auto halt = queue.hard_halt(); CHECK(halt.cancelled == 1 && halt.cache_cleared && halt.terminal);
    CHECK(queue.enqueue({next, 2, "npc", MediaId::same_origin("late")}) == EnqueueResult::terminal);
    bool rejected{}; try { (void)MediaId::same_origin("https://server/media"); } catch (const std::invalid_argument&) { rejected = true; } CHECK(rejected);

    SpatialScene scene;
    Pose flat{{0,0,0},{0,1,0},{0,0,1},1}; Pose stale_hmd{{10,0,0},{0,1,0},{0,0,1},4};
    CHECK(scene.update_listener(RuntimeView::flat, flat, std::nullopt, 1) == ListenerResult::accepted);
    CHECK(scene.set_source("npc", {3,4,0})); CHECK(std::abs(*scene.distance_to("npc") - 5.0) < 1e-9);
    CHECK(scene.update_listener(RuntimeView::vr, flat, stale_hmd, 5) == ListenerResult::stale_hmd);
    CHECK(!scene.has_listener()); CHECK(!scene.distance_to("npc"));
    stale_hmd.sample = 5; CHECK(scene.update_listener(RuntimeView::vr, flat, stale_hmd, 5) == ListenerResult::accepted);
    CHECK(std::abs(*scene.distance_to("npc") - std::sqrt(65.0)) < 1e-9);
    // Digital silence is not playable speech; any non-zero sample, bad container or missing data is not "silent".
    {
        const auto wave = [](std::uint16_t tag, std::uint16_t bits, std::size_t samples, std::uint8_t fill) {
            std::vector<std::byte> out;
            const auto put = [&out](std::uint64_t value, int count) { for (int i = 0; i < count; ++i) out.push_back(static_cast<std::byte>((value >> (8 * i)) & 0xFFU)); };
            const auto text = [&out](const char* value) { for (int i = 0; i < 4; ++i) out.push_back(static_cast<std::byte>(value[i])); };
            const auto bytes = samples * (bits / 8U);
            text("RIFF"); put(36 + bytes, 4); text("WAVE"); text("fmt "); put(16, 4); put(tag, 2); put(1, 2); put(8000, 4);
            put(8000U * (bits / 8U), 4); put(bits / 8U, 2); put(bits, 2); text("data"); put(bytes, 4);
            out.insert(out.end(), bytes, static_cast<std::byte>(fill));
            return out;
        };
        using synth::audio::wave_is_silent;
        CHECK(wave_is_silent(wave(1, 16, 2000, 0)) && wave_is_silent(wave(1, 24, 1000, 0)) && wave_is_silent(wave(3, 32, 1000, 0)));
        CHECK(wave_is_silent(wave(1, 8, 2000, 0x80)) && !wave_is_silent(wave(1, 8, 2000, 0)));
        auto quiet = wave(1, 16, 2000, 0); quiet[quiet.size() - 2] = static_cast<std::byte>(1);
        CHECK(!wave_is_silent(quiet));
        auto tail = wave(1, 8, 2000, 0x80); tail.back() = static_cast<std::byte>(0x81);
        CHECK(!wave_is_silent(tail));
        auto truncated = wave(1, 16, 2000, 0); truncated.resize(truncated.size() - 1);
        CHECK(!wave_is_silent(truncated) && !wave_is_silent({}) && !wave_is_silent(wave(1, 16, 0, 0)));
    }
    std::cout << "audio tests passed\n";
} catch (const std::exception& e) { std::cerr << e.what() << '\n'; return 1; }
