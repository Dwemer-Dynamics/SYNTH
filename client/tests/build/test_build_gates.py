#!/usr/bin/env python3
"""Portable static checks for the Windows build gates."""

from __future__ import annotations

import re
from pathlib import Path
import unittest


ROOT = Path(__file__).resolve().parents[2]
EXPECTED_SUITES = (
    "native",
    "transport",
    "json",
    "fake-server",
    "config",
    "diagnostics",
    "tasks",
    "lifecycle",
    "context",
    "targeting",
    "actions",
    "input",
    "audio",
    "presentation",
    "media-fetch",
    "radio",
    "adapters",
)
OPTIONAL_PROTOCOL_SUITE = "protocol-native"


def read(relative: str) -> str:
    return (ROOT / relative).read_text(encoding="utf-8")


def flat_capability_block(source: str) -> str:
    """Stop at the matching brace even when the flat path has nested grants."""
    body = source.split("if (variant == core::RuntimeVariant::flat) {", 1)[1]
    depth = 1
    for index, char in enumerate(body):
        if char == "{":
            depth += 1
        elif char == "}":
            depth -= 1
            if not depth:
                return body[:index]
    raise AssertionError("Unclosed flat capability block")


class BuildDefinitionTests(unittest.TestCase):
    def test_voice_import_revision_is_retired_with_the_session(self) -> None:
        host = read("src/flat/plugin_entry.cpp")
        for entry in ("void retire_session(", "void invalidate_sessions("):
            body = host.split(entry, 1)[1].split("\n}", 1)[0]
            self.assertIn("Chatbox::set_voice_session_available(false)", body)
        adoption = host.split("session = std::move(result->session);", 1)[1]
        self.assertTrue(adoption.lstrip().startswith("synth::ui::Chatbox::set_voice_session_available(true);"))
        ui = read("src/ui/menu_framework_ui.hpp")
        self.assertIn("voice_import.request(VoiceAction::import_all,ticket)", ui)
        self.assertIn("voice_import.request(VoiceAction::cancel,ticket)", ui)

    def test_presentation_scene_capture_precedes_delivery_without_native_callbacks_in_queues(self) -> None:
        for lane in ("flat", "vr"):
            host = read(f"src/{lane}/plugin_entry.cpp")
            handoff = host.split("session->presentation_capture_candidate(now)", 1)[1].split("session->pump(", 1)[0]
            self.assertIn("runtime->capture_actor_snapshot(now,actors.front().form_id)", handoff)
            self.assertLess(handoff.index("session.get() != owner"), handoff.index("session->submit_presentation_capture"))
        audio = read("src/audio/native_playback.hpp")
        pump = audio.split("bool pump(", 1)[1].split("void halt()", 1)[0]
        self.assertLess(pump.index("queued_.front().caption->scene_ready"), pump.index("start(std::move(clip)"))
        self.assertIn("active_->clip.caption->scene_rejected()", pump)
        for path in ("src/audio/native_playback.hpp", "src/presentation/dialogue_presentation.hpp"):
            self.assertNotIn("capture_actor_snapshot", read(path))
        delivery = read("src/client/speech_delivery.hpp")
        self.assertIn("admission.rejection_reason(snapshot.get(),now)", delivery)
        self.assertIn("trace_->record(*reason,caption->generation", delivery)
        self.assertIn(".admission = std::move(admission)", delivery)
        session = read("src/client/plugin_session.hpp")
        self.assertNotIn("rejection_reason(", session)
        routing = session.split("void submit_presentation_capture(", 1)[1].split("rechat_capture_target()", 1)[0]
        self.assertIn("PresentationCheck::rejected_combat: invalidate_response(caption->cancellation)", routing)
        self.assertIn("PresentationCheck::rejected: stop_dialogue()", routing)

    def test_flat_spin_lock_avoids_rw_lock_relocation(self) -> None:
        capture = read("src/fallout/commonlib_capture.hpp")
        guard = capture.split("class TrySpinLock final", 1)[1].split("class TryReadLock", 1)[0]
        package = capture.split("current_package(RE::Actor& actor)", 1)[1].split("// Read an already-owned flat string", 1)[0]
        override = package.split("// Flat's running-package selector", 1)[1].split("#endif", 1)[0]
        self.assertIn("run_once_lock.emplace(run_once.packageLock)", override)
        self.assertIn("if (!run_once_lock->owns_lock()) return std::nullopt;", override)
        self.assertLess(package.index("package = run_once.package"), package.index("if (package == nullptr)"))
        self.assertEqual(package.count("process->currentPackage.packageLock"), 1)
        self.assertNotIn("GetPackageThatIsRunning(", package)
        flat = guard.split("#else", 1)[1].split("#endif", 1)[0]
        self.assertNotIn("lock_.try_lock()", flat)
        self.assertIn("count_ref.compare_exchange_strong(expected, 1)", flat)
        self.assertIn("owner_ref == thread", flat)
        self.assertIn("if (owns_) lock_.unlock()", guard)

    def test_flat_package_metadata_holds_a_native_lifetime_lease(self) -> None:
        capture = read("src/fallout/commonlib_capture.hpp")
        lease = capture.split("class FlatPackageReadLease final", 1)[1].split("#endif", 1)[0]
        self.assertIn("offsetof(RE::TESPackage, refCount) == 0xC4", lease)
        self.assertIn("offsetof(RE::TESPackage, data) == 0x20", lease)
        self.assertIn("expected == 0 || expected == std::numeric_limits<std::uint32_t>::max()", lease)
        self.assertEqual(lease.count("compare_exchange_strong("), 1)
        self.assertIn("if (--count == 0 && (package_->data.packFlags & 0x800U) != 0) delete package_;", lease)
        package = capture.split("current_package(RE::Actor& actor)", 1)[1].split("// Read an already-owned flat string", 1)[0]
        self.assertLess(package.index("FlatPackageReadLease lease"), package.index("std::optional<TrySpinLock> run_once_lock"))
        self.assertLess(package.index("std::optional<TrySpinLock> current_lock"), package.index("if (package == nullptr)"))
        self.assertLess(package.index("package = process->currentPackage.package"), package.index("lease.try_acquire(package)"))
        self.assertIn("if (!lease.try_acquire(package)) return std::nullopt;\n#endif\n    }", package)
        self.assertLess(package.index("lease.try_acquire(package)"), package.index("origin_plugin(*package)"))

    def test_cmake_registers_every_test_suite(self) -> None:
        cmake = read("CMakeLists.txt")
        for suite in EXPECTED_SUITES:
            with self.subTest(suite=suite):
                self.assertRegex(cmake, rf"(?m)^\s*{re.escape(suite)}\)?\s*$")
                self.assertIn(f'tests/{suite.replace("-", "_")}/', cmake)
        self.assertIn('list(APPEND _synth_test_suites protocol-native)', cmake)
        self.assertIn('if(EXISTS "${_synth_protocol_native_source}")', cmake)
        self.assertIn(
            'add_test(NAME "${_synth_test_target}" COMMAND "${_synth_test_target}")',
            cmake,
        )

    def test_wire_golden_gate_is_registered_and_gated_in_ci(self) -> None:
        cmake = read("CMakeLists.txt")
        self.assertIn("list(APPEND _synth_test_suites wire-golden)", cmake)
        self.assertIn('_synth_test_suite STREQUAL "wire-golden"', cmake)
        self.assertIn('name = "wire-golden"', read("xmake.lua"))
        contracts = read("../.github/workflows/contracts.yml")
        self.assertIn("-R '^synth-wire-golden-tests$'", contracts)
        attributes = read(".gitattributes")
        self.assertIn("/tests/wire_golden/golden/** -text", attributes)
        self.assertIn("/tests/wire_golden/decoded/** -text", attributes)

    def test_cmake_links_threads_only_to_threaded_suites(self) -> None:
        cmake = read("CMakeLists.txt")
        self.assertIn("find_package(Threads REQUIRED)", cmake)
        threaded_condition = re.search(
            r'if\(_synth_test_suite STREQUAL "native" OR\s*'
            r'_synth_test_suite STREQUAL "tasks" OR\s*'
            r'_synth_test_suite STREQUAL "lifecycle" OR\s*'
            r'_synth_test_suite STREQUAL "radio" OR\s*'
            r'_synth_test_suite STREQUAL "adapters"\)'
            r'.*?target_link_libraries\("\$\{_synth_test_target\}" PRIVATE Threads::Threads\)',
            cmake,
            re.DOTALL,
        )
        self.assertIsNotNone(threaded_condition)
        self.assertEqual(cmake.count("Threads::Threads"), 1)

    def test_xmake_registers_runnable_test_targets(self) -> None:
        xmake = read("xmake.lua")
        for suite in EXPECTED_SUITES:
            with self.subTest(suite=suite):
                self.assertIn(f'{{name = "{suite}", source = ', xmake)
        self.assertIn('name = "protocol-native"', xmake)
        self.assertIn("if os.isfile(protocol_native_source) then", xmake)
        self.assertIn('target("synth-" .. suite.name .. "-tests")', xmake)
        self.assertIn("os.execv(target:targetfile())", xmake)

    def test_vr_options_precede_dependency_population(self) -> None:
        cmake = read("CMakeLists.txt")
        first_dependency_action = min(
            cmake.index("FetchContent_MakeAvailable(commonlibf4vr)"),
            cmake.index('add_subdirectory("${_synth_commonlibf4vr}/CommonLibF4"'),
        )
        for setting in (
            "set(ENABLE_FALLOUT_F4 OFF",
            "set(ENABLE_FALLOUT_NG OFF",
            "set(ENABLE_FALLOUT_VR ON",
            "set(BUILD_TESTS OFF",
        ):
            self.assertLess(cmake.index(setting), first_dependency_action)

    def test_vr_gate_names_actionable_vcpkg_requirements(self) -> None:
        cmake = read("CMakeLists.txt")
        self.assertIn("CMAKE_TOOLCHAIN_FILE", cmake)
        self.assertIn("rsm-mmio:x64-windows-static-md", cmake)
        self.assertIn("spdlog:x64-windows-static-md", cmake)
        self.assertIn("mmio::mmio", cmake)
        self.assertIn("spdlog::spdlog", cmake)

    def test_flat_target_is_an_opt_in_default_target(self) -> None:
        xmake = read("xmake.lua")
        flat = xmake[xmake.index('target("SYNTH")') :]
        self.assertIn("set_default(true)", flat)
        self.assertNotIn('os.isdir("external/CommonLibF4")', xmake)
        self.assertIn("--commonlibf4_dir", xmake)

    def test_plugin_targets_compile_entries_and_adapter_headers(self) -> None:
        cmake = read("CMakeLists.txt")
        xmake = read("xmake.lua")
        self.assertIn('src/fallout/vr/vr_fallout_runtime.hpp', cmake)
        self.assertIn(
            'target_compile_definitions(SYNTHVR PRIVATE SYNTH_WITH_F4SEVR=1',
            ' '.join(cmake.split()),
        )
        self.assertIn('add_headerfiles("src/fallout/**.hpp")', xmake)
        self.assertIn('add_defines("SYNTH_WITH_F4SE=1"', ' '.join(xmake.split()))

    def test_each_lane_has_one_source_owned_version_export(self) -> None:
        xmake = read("xmake.lua")
        flat = read("src/flat/plugin_entry.cpp")
        vr = read("src/vr/plugin_entry.cpp")
        self.assertNotIn('add_rules("commonlibf4.plugin"', xmake)
        self.assertEqual(flat.count("F4SE_PLUGIN_VERSION"), 1)
        self.assertNotIn("F4SEPlugin_Version", flat)
        self.assertEqual(vr.count("F4SEPlugin_Version"), 1)
        self.assertNotIn("F4SE_PLUGIN_VERSION", vr)

    def test_entries_instantiate_runtime_and_connect_invalidation(self) -> None:
        for lane, runtime in (("flat", "FlatFalloutRuntime"), ("vr", "VrFalloutRuntime")):
            entry = read(f"src/{lane}/plugin_entry.cpp")
            with self.subTest(lane=lane):
                self.assertIn(runtime, entry)
                self.assertIn("GameThreadDispatcher", entry)
                self.assertIn("runtime->invalidate()", entry)
                self.assertIn("capture_snapshot", entry)

    def test_flat_runtime_pump_uses_guarded_engine_update_hook(self) -> None:
        entry = read("src/flat/plugin_entry.cpp")
        # F4SE queues migrate across workers and hold their global locks while
        # callbacks run. Hook the exact 1.11.240 Main::Update call site, verify
        # its original target, and reject any entry outside RE::Main's thread.
        self.assertNotIn("AddTaskPermanent", entry)
        self.assertNotIn("AddTask(", entry)
        self.assertNotIn("AddUITask", entry)
        self.assertNotIn("write_vfunc", entry)
        self.assertNotIn("SetTimer", entry)
        self.assertNotIn("WM_TIMER", entry)
        self.assertNotIn("PlayerCharacterPumpHook", entry)
        self.assertNotIn("PlayerControlsPumpHook", entry)
        self.assertIn("class EngineMainUpdatePump final", entry)
        self.assertIn("supported_runtime_{1, 11, 240, 0}", entry)
        self.assertIn("main_update_id_{2228917}", entry)
        self.assertIn("main_update_call_site_rva_{0x00C315BB}", entry)
        self.assertIn("bytes[0] != 0xE8", entry)
        self.assertIn("existing_target != main_update", entry)
        self.assertIn("REL::GetTrampoline().write_call<5>(call_site, thunk)", entry)
        self.assertIn("RE::Main::GetSingleton()", entry)
        self.assertIn("engine->threadID", entry)
        self.assertIn("current_thread_id == engine->threadID", entry)
        self.assertIn("rejected engine-update pump thread", entry)
        self.assertIn("entered Fallout engine-update pump", entry)
        self.assertIn("if (!callback_active_)", entry)
        self.assertIn("F4SE::Init(load, {.trampoline = true, .trampolineSize = 64})", entry)
        thunk = entry[entry.index("static void thunk(void* argument)") : entry.index(
            "static inline constexpr REL::Version", entry.index("static void thunk(void* argument)")
        )]
        self.assertLess(thunk.index("original_update_(argument);"), thunk.index("pump_runtime();"))

    def test_missing_entry_points_fail_without_placeholder_sources(self) -> None:
        cmake = read("CMakeLists.txt")
        xmake = read("xmake.lua")
        self.assertIn("src/vr/plugin_entry.cpp does not exist", cmake)
        self.assertIn("src/flat/plugin_entry.cpp does not exist", xmake)
        self.assertNotRegex(cmake + xmake, r"file\s*\(\s*WRITE")


class MenuFrameworkSurfaceTests(unittest.TestCase):
    """Flat SYNTH registers native F4SE Menu Framework pages, never MCM JSON. Only the VR lane ships MCM VR pages."""

    def test_no_legacy_mcm_assets_are_tracked_or_packaged(self) -> None:
        self.assertFalse((ROOT / "packaging/Data/MCM").exists())
        packaging = read("scripts/package_release.py")
        self.assertNotIn("Data/MCM", packaging)
        audit = read("tools/audit_release_tree.py")
        self.assertNotIn('"Data/MCM/Config/SYNTH/config.json"', audit)
        self.assertIn("legacy MCM asset in release", audit)

    def test_registration_uses_the_official_consumer_api_at_post_load(self) -> None:
        adapter = read("src/ui/menu_framework_ui.hpp")
        for symbol in (
            "F4SEMenuFramework::IsInstalled",
            "F4SEMenuFramework::SetSection",
            "F4SEMenuFramework::AddSectionItem",
            "F4SEMenuFramework::Hotkeys::Register",
            "F4SEMenuFramework::Hotkeys::GetBinding",
            "F4SEMenuFramework::Hotkeys::SetBinding",
            "F4SEMenuFramework::IsAnyBlockingWindowOpened",
        ):
            with self.subTest(symbol=symbol):
                self.assertIn(symbol, adapter)
        # Absent framework must be a no-op, never a hard dependency.
        self.assertIn('__has_include("F4SEMenuFramework.h")', adapter)
        self.assertIn("SYNTH_HAS_MENU_FRAMEWORK", adapter)

        entry = read("src/flat/plugin_entry.cpp")
        self.assertIn("case F4SE::MessagingInterface::kPostLoad:", entry)
        self.assertLess(
            entry.index("case F4SE::MessagingInterface::kPostLoad:"),
            entry.index("case F4SE::MessagingInterface::kPreLoadGame:"),
        )
        self.assertIn("synth::ui::MenuFramework::register_surface();", entry)

        # Session publication must not activate a registry walk on the next
        # render frame. Registry access is limited to an explicit page edit.
        self.assertIn("F4SEMenuFramework::Events::kBeforeRender", adapter)
        self.assertNotIn("reconcile_hotkeys", adapter + entry)
        lifecycle = adapter.index("inline void __stdcall on_framework_lifecycle(")
        lifecycle_end = adapter.index("\n}\n\n}  // namespace detail", lifecycle)
        lifecycle_body = adapter[lifecycle:lifecycle_end]
        self.assertNotIn("published_configuration.load", lifecycle_body)
        self.assertNotIn("Hotkeys::GetBinding", lifecycle_body)
        self.assertNotIn("Hotkeys::SetBinding", lifecycle_body)

        explicit_edit = adapter.index("inline void commit_hotkey_selection(")
        draw_keybind = adapter.index("inline void draw_keybind(")
        self.assertLess(explicit_edit, draw_keybind)
        self.assertIn("Hotkeys::HasConflict", adapter[explicit_edit:draw_keybind])
        self.assertIn("Hotkeys::SetBinding", adapter[explicit_edit:draw_keybind])
        self.assertIn("Hotkeys::GetBinding", adapter[explicit_edit:draw_keybind])
        self.assertIn("note_pending(setting, selected)", adapter[explicit_edit:draw_keybind])
        self.assertIn("commit(setting, selected)", adapter[explicit_edit:draw_keybind])
        self.assertEqual(adapter.count("Hotkeys::HasConflict"), 1)
        self.assertEqual(adapter.count("Hotkeys::GetBinding"), 1)
        self.assertEqual(adapter.count("Hotkeys::SetBinding"), 2)

    def test_gameplay_thread_makes_no_framework_call(self) -> None:
        """Framework entry points are render-thread owned; the pump reads atomics."""
        adapter = read("src/ui/menu_framework_ui.hpp")
        entry = read("src/flat/plugin_entry.cpp")

        # IsAnyBlockingWindowOpened resolves a framework export behind a
        # function-local static and then reads renderer-owned window state, so it
        # belongs to kBeforeRender for the same reason the hotkey reconcile does.
        # Calling it from the game task hung the frame after a load.
        self.assertEqual(adapter.count("F4SEMenuFramework::IsAnyBlockingWindowOpened()"), 1)
        lifecycle = adapter.index("inline void __stdcall on_framework_lifecycle(")
        capture_probe = adapter.index("F4SEMenuFramework::IsAnyBlockingWindowOpened()")
        facade = adapter.index("static bool input_captured() noexcept")
        self.assertLess(lifecycle, capture_probe)
        self.assertLess(capture_probe, facade)

        # The gameplay thread reads only the state SYNTH itself published.
        self.assertIn("inline std::atomic<bool> framework_input_captured{false};", adapter)
        self.assertIn("framework_input_captured.store(", adapter)
        self.assertIn("return detail::framework_input_captured.load(", adapter)

        # Chatbox availability answers from the published window pointer alone.
        chatbox_available = adapter.index("static bool available() noexcept")
        self.assertNotIn(
            "F4SEMenuFramework",
            adapter[chatbox_available : adapter.index("static bool request_open() noexcept")],
        )
        # IsInstalled is only the module-handle probe, and only on the paths
        # that never run per frame: kPostLoad registration, the presence facade,
        # and the Info HUD menu switch probe.
        self.assertEqual(adapter.count("F4SEMenuFramework::IsInstalled()"), 3)

        # The gameplay entry point never names the framework at all.
        self.assertNotIn("F4SEMenuFramework", entry)
        self.assertIn("synth::ui::MenuFramework::input_captured()", entry)

    def test_first_post_session_pump_logs_bounded_phase_markers(self) -> None:
        entry = read("src/flat/plugin_entry.cpp")
        # Armed once per process, from the frame that logged session init, so the
        # per-frame pump cannot turn these markers into per-frame log spam.
        self.assertEqual(entry.count("pump_trace = PumpTrace::armed;"), 1)
        self.assertLess(
            entry.index("queue_session_initialization(snapshot, lifetime);"),
            entry.index("if (pump_trace == PumpTrace::idle) pump_trace = PumpTrace::armed;"),
        )
        # Later startup phases can arrive after the first successful update.
        # Each phase is logged once within a bounded observation window.
        self.assertIn('std::array<const char*, 24> traced_pump_phases', entry)
        self.assertIn('now() < pump_trace_deadline', entry)
        self.assertIn('NativeFaultRecorder::phase(phase)', entry)
        self.assertIn("pump_trace = PumpTrace::done;", entry)
        self.assertIn("phase markers disabled", entry)
        self.assertLess(entry.index("pump_runtime_impl(dub_checked);"), entry.index("finish_pump_trace();"))
        self.assertIn("first post-session engine-update pump entered", entry)
        for phase in (
            "dispatcher drain",
            "settings revision check",
            "session adoption",
            "session pump",
            "chatbox drain",
            "hotkey polling",
            "context publish",
        ):
            with self.subTest(phase=phase):
                self.assertIn(f'trace_pump_phase("{phase}");', entry)

    def test_session_workers_start_and_stop_outside_game_task(self) -> None:
        entry = read("src/flat/plugin_entry.cpp")
        host = read("src/client/plugin_session_host.hpp")
        playback = read("src/audio/native_playback.hpp")

        self.assertIn("PluginSessionHost", entry)
        self.assertIn("session initialization queued off the game thread", entry)
        self.assertIn("adopted initialized session from coordinator", entry)
        self.assertNotIn("std::make_unique<synth::client::PluginSession>(", entry)
        self.assertIn("std::make_unique<PluginSession>(", host)
        self.assertIn("worker_{[this] { worker_loop(); }}", host)
        self.assertIn("session_host->retire(std::move(session));", entry)
        constructor = playback[
            playback.index("explicit NativeAudioPlayback") : playback.index(
                "NativeAudioPlayback(const NativeAudioPlayback&)"
            )
        ]
        self.assertNotIn("XAudio2Create", constructor)
        self.assertIn("engine_thread_ = std::thread", playback)
        self.assertIn("CoInitializeEx(nullptr, COINIT_MULTITHREADED)", playback)

        pump = entry.index("void pump_runtime_impl(bool& dub_checked)")
        lifecycle = entry.index("void apply_lifecycle(", pump)
        pump_body = entry[pump:lifecycle]
        self.assertNotIn("PluginSession(", pump_body)
        self.assertNotIn("load_configuration", pump_body)
        self.assertNotIn("session.reset()", pump_body)

        session = read("src/client/plugin_session.hpp")
        delivery = read("src/client/speech_delivery.hpp")
        actions = read("src/client/action_execution.hpp")
        # Queue rejection/expiry/discard must release all admission-time activity.
        for counter, source in (("speech_jobs_", delivery), ("active_actions_", actions), ("halt_requests_", session)):
            self.assertIn(f"tasks::TaskLanes::track_activity({counter},", source)
            self.assertNotIn(f"{counter}.fetch_add(", source)
            self.assertNotIn(f"{counter}.fetch_sub(", source)
        destructor = session[session.index("~PluginSession()") : session.index(
            "[[nodiscard]] bool initialize(")]
        self.assertIn("network_.shutdown(tasks::ShutdownMode::cancel_pending);", destructor)
        # The network lane, which carries receipt drains into the speech owner, is joined first.
        teardown = [destructor.index(step) for step in (
            "request_stop();", "transport_.cancel_all();", "network_.shutdown(",
            "speech_.join_jobs();", "control_.shutdown(", "speech_.halt_playback();")]
        self.assertEqual(teardown, sorted(teardown))
        stop = session.split("void request_stop() noexcept {", 1)[1].split("context_.stop_save_writer();", 1)[0]
        self.assertIn("dialogue_.cancel_microphone();", stop)
        fallback = delivery.split("~SpeechDelivery() {", 1)[1].split("}", 1)[0]
        self.assertLess(fallback.index("join_jobs();"), fallback.index("halt_playback();"))
        self.assertIn("void join_jobs() noexcept { { std::scoped_lock lock{filler_mutex_}; cancel_filler(); "
                      "if (filler_lane_) filler_lane_->shutdown(tasks::ShutdownMode::cancel_pending); } "
                      "speech_.shutdown(tasks::ShutdownMode::cancel_pending); }", " ".join(delivery.split()))
        self.assertIn('tasks::TaskLanes speech_{{tasks::LaneConfig{"speech", 16, 4, 3}}, 2};', delivery)
        self.assertIn("SpeechDelivery speech_;", session)
        self.assertLess(session.index("presentation::NotificationQueue notifications_;"), session.index("SpeechDelivery speech_;"))
        speech = delivery.split("void queue_speech(", 1)[1].split("void enqueue_prepared_speech(", 1)[0]
        self.assertIn("speech_.try_submit(", speech)
        self.assertNotIn("network_.try_submit(", speech)
        speculative = delivery.split("void prepare_rechat_media(", 1)[1].split("private:", 1)[0]
        self.assertIn("speech_.try_submit(", speculative)
        self.assertNotIn("playback_.enqueue(", speculative)
        self.assertNotIn("captions_.enqueue(", speculative)
        self.assertIn("prefetch->finish_media(std::move(bytes), std::move(animation))", speculative)
        self.assertIn("prefetch->prepared_media(line.line_id, &animation)", speech)
        self.assertIn("{ return speech_.discard_pending(); }", delivery)
        self.assertIn("{ return speech_.discard_cancelled(); }", delivery)
        hard_halt = session.split("void hard_halt() noexcept", 1)[1].split("const auto submitted", 1)[0]
        halt_order = [hard_halt.index(step) for step in (
            "speech_.halt_playback();", "dispatcher_.discard_pending();", "(void)network_.discard_pending();",
            "(void)speech_.discard_pending_jobs();")]
        self.assertEqual(halt_order, sorted(halt_order))
        turn = session.split("core::CancellationToken begin_player_turn(", 1)[1].split("return turn;", 1)[0]
        turn_order = [turn.index(step) for step in (
            "dialogue_.replace_turn(close_capture);", "(void)network_.discard_cancelled();", "(void)speech_.discard_cancelled_jobs();",
            "dialogue_.begin_external(std::move(actor));",
            "dialogue_.cancel_interrupted_turn();", "speech_.interrupt_playback();")]
        self.assertEqual(turn_order, sorted(turn_order))
        self.assertLess(session.index("presentation::NotificationQueue notifications_;"), session.index("PlayerDialogue dialogue_;"))
        self.assertLess(session.index("PlayerDialogue dialogue_;"), session.index("SpeechDelivery speech_;"))
        self.assertNotIn("retire_remote_session", destructor)
        host = read("src/client/plugin_session_host.hpp")
        self.assertIn("retire_and_destroy(retired)", host)
        self.assertIn("retire_and_destroy(replaced)", host)
        stop = session.split("void request_stop() noexcept", 1)[1].split("retire_remote_session()", 1)[0]
        self.assertNotIn("client_.", stop)
        self.assertNotIn("shutdown(", stop)

    def test_session_start_waits_for_stable_menu_free_gameplay(self) -> None:
        entry = read("src/flat/plugin_entry.cpp")
        menu_query = entry.index(
            "const auto menu_mode = synth::adapters::commonlib::menu_mode_active();"
        )
        readiness_gate = entry.index("if (!session && menu_mode)", menu_query)
        session_start = entry.index("if (!session) {", readiness_gate)
        self.assertLess(menu_query, readiness_gate)
        self.assertLess(readiness_gate, session_start)
        gate_body = entry[readiness_gate:session_start]
        self.assertIn("runtime_ready_after = now + std::chrono::seconds{2};", gate_body)
        self.assertIn("return;", gate_body)
        bootstrap = entry[session_start : entry.index("player_was_in_combat", session_start)]
        self.assertIn("RuntimeCapturePurpose::bootstrap", bootstrap)

    def test_settings_watcher_does_not_query_filesystem_on_game_thread(self) -> None:
        entry = read("src/flat/plugin_entry.cpp")
        host = read("src/client/plugin_session_host.hpp")
        watcher = entry[entry.index("void reload_settings_if_changed(") : entry.index(
            "// One-time phase markers", entry.index("void reload_settings_if_changed(")
        )]
        self.assertIn("take_settings()", watcher)
        self.assertIn("session_settings.hotkeys = local_configuration->hotkeys", watcher)
        self.assertIn("!allow_reconnect", watcher)
        self.assertIn("session_settings != *local_configuration", watcher)
        self.assertNotIn("inspect_file_revision", watcher)
        self.assertNotIn("settings_override_path", watcher)
        self.assertIn("condition_.wait_until(lock, next_settings_probe", host)
        self.assertIn("now + std::chrono::seconds{1}", host)
        self.assertIn("config::inspect_file_revision(", host)

    def test_capture_cost_is_split_from_connection_and_open_mic_frames(self) -> None:
        entry = read("src/flat/plugin_entry.cpp")
        capture = read("src/fallout/commonlib_capture.hpp")
        session = read("src/client/plugin_session.hpp")

        self.assertIn("struct FlatCaptureCache final", capture)
        self.assertIn("RuntimeCapturePurpose::background", entry)
        self.assertIn("maximum_cell_references = 512", capture)
        self.assertNotIn("HasLOSToTarget", capture)
        flat = capture.split("inline detail::CapturedRuntimeValues capture_flat(", 1)[1].split(
            "inline detail::CapturedRuntimeValues capture_vr(", 1)[0]
        self.assertIn("actor_snapshot(*player, playthrough, player, (dialogue || player_inventory) && !menu_mode_active(), false)", flat)
        self.assertIn("const auto capture_owner = FlatPickedReference::stamp();", flat)
        self.assertIn("FlatPickedReference::stamp() != capture_owner", flat)
        self.assertIn("capture crossed a native load boundary", flat)
        inventory = capture.split("inventory_snapshot(", 1)[1].split("struct QuestCapture", 1)[0]
        limits = capture.split("maximum_nearby_actors = 64;", 1)[1].split("maximum_cell_references", 1)[0]
        # Flat and VR share one set of caps and the same per-read time budget.
        self.assertNotIn("SYNTH_WITH_F4SEVR", limits)
        self.assertIn("maximum_inventory_items = 512", limits)
        self.assertIn("maximum_inventory_copies = 512", limits)
        self.assertIn("maximum_inventory_entries = 1024", limits)
        self.assertIn("started + std::chrono::microseconds{500}", inventory)
        self.assertIn("started + std::chrono::milliseconds{2}", inventory)
        self.assertIn('if (started >= deadline) return {{}, "unavailable"}', inventory)
        self.assertIn("std::min(started + std::chrono::milliseconds{2}, deadline)", inventory)
        self.assertEqual(inventory.count("Clock::now() >= structure_deadline"), 2)
        self.assertLess(inventory.index("copies.reserve(maximum_inventory_copies)"), inventory.index("const TryReadLock lock{actor.inventoryList->rwLock}"))
        self.assertLess(inventory.index("Clock::now() >= metadata_deadline"), inventory.index("inventory_metadata(*item.object, copy.extra)"))
        self.assertIn("observed.stackData=stack;", inventory)
        self.assertIn("copies.resize(first_copy)", inventory)
        self.assertLess(inventory.index("std::stable_sort(copies.begin()"), inventory.index("GetDisplayFullName"))
        self.assertIn("copies.back().extra = stack->extra;", inventory)
        self.assertIn("inventory_metadata(*item.object, copy.extra)", inventory)
        metadata = capture.split("inventory_metadata(", 1)[1].split("// Copy bounded inventory structure", 1)[0]
        self.assertIn("const TryReadLock lock{extra->extraRWLock}", metadata)
        self.assertIn("inspected < maximum_extra_data_entries", metadata)
        self.assertIn("metadata.instance = instance->data;", metadata)
        self.assertNotIn("GetBaseInstanceData", metadata)
        read_lock = capture.split("class TryReadLock final", 1)[1].split("inline bool menu_mode_active", 1)[0]
        flat_read_lock = read_lock.split("#else", 1)[1].split("#endif", 1)[0]
        self.assertEqual(flat_read_lock.count("compare_exchange_strong"), 1)
        self.assertNotIn("try_lock_read()", flat_read_lock)
        self.assertNotIn("while (", flat_read_lock)
        for blocking_getter in ("GetDisplayFullName", "GetDisplayName", "GetInstanceData", "GetByType"):
            self.assertNotIn(blocking_getter, metadata)
        references = capture.split("inline NearbyReferenceSnapshots nearby_reference_snapshots(", 1)[1].split("struct NearbyActorDiscovery", 1)[0]
        self.assertIn("const bool is_item = is_carryable_nearby_item(*base, type);", references)
        self.assertIn("is_item ? std::string{} : point_of_interest_kind(*reference, type)", references)
        flat_items = references.split("if (is_item) {", 1)[1].split("#if !defined(SYNTH_WITH_F4SEVR)", 1)[1].split("#else", 1)[0]
        self.assertIn("inventory_metadata(*base, reference->extraList, count_vtable.address())", flat_items)
        self.assertIn("inventory_statistics(*base, metadata->instance.get())", flat_items)
        self.assertIn("metadata->reference_count", flat_items)
        self.assertEqual(flat_items.count('result.items_observation = "partial"; continue;'), 2)
        for fabricated_or_blocking in ("GetDisplayFullName", "GetBaseInstanceData", "GetByType", "count = 1"):
            self.assertNotIn(fabricated_or_blocking, flat_items)
        self.assertIn("observed_vtable != count_vtable", metadata)
        self.assertIn("if (count != nullptr) return std::nullopt;", metadata)
        self.assertIn("if (value == 0) return std::nullopt;", metadata)
        discovery = capture.split("inline NearbyActorSnapshots nearby_actors(", 1)[1].split("return captured;", 1)[0]
        handle = r", candidate\.handle" if "with_observation_handle(" in capture else ""
        self.assertRegex(discovery, r"actor_snapshot\(\*candidate\.reference, playthrough,\s*"
                         r"const_cast<RE::PlayerCharacter\*>\(&player\),\s*false, false" + handle + r"\)")
        selected = capture.split("selected_actor_details(", 1)[1].split("struct NearbyActorSnapshots", 1)[0]
        self.assertIn("actor_snapshot(*actor, selected.playthrough_id(), player, true, true)", selected)
        self.assertIn("if (!bootstrap && !isolated)", flat)
        self.assertIn("const auto actor_events = purpose == runtime::RuntimeCapturePurpose::actor_events;", flat)
        self.assertIn("const auto isolated = actor_events || player_inventory;", flat)
        self.assertIn("const auto refresh_quests = !isolated && (", flat)
        self.assertIn("if (!bootstrap && !isolated && !menu_mode_active())", flat)
        self.assertIn("nearby_actors(*player, playthrough, &flat_capture_cache.actor_discovery)", flat)
        self.assertIn("if (bootstrap) flat_capture_cache.next_quest_capture = now + std::chrono::seconds{5};", flat)
        self.assertIn("dialogue || (!bootstrap && now >= flat_capture_cache.next_quest_capture)", flat)
        quest_refresh = flat.split("if (refresh_quests) {", 1)[1].split("\n    }", 1)[0]
        self.assertIn("active_quest_snapshot(*player)", quest_refresh)
        self.assertIn("next_quest_capture = now + std::chrono::seconds{5}", quest_refresh)
        self.assertNotIn("nearby_reference_snapshots", quest_refresh)
        self.assertNotIn("actor_snapshot", quest_refresh)
        self.assertIn("if (purpose == runtime::RuntimeCapturePurpose::dialogue) {", flat)
        dialogue_refresh = flat.split("if (purpose == runtime::RuntimeCapturePurpose::dialogue) {", 1)[1].split("\n    }", 1)[0]
        self.assertIn("nearby_reference_snapshots(*player, camera_pose)", dialogue_refresh)
        self.assertEqual(flat.count("nearby_reference_snapshots("), 1)
        self.assertIn("auto values = detail::CapturedRuntimeValues", flat)
        self.assertLess(
            flat.index("auto values = detail::CapturedRuntimeValues"),
            flat.index("const auto elapsed"),
        )

        open_mic = session[session.index("MicrophoneEvent pump_open_microphone(") : session.index(
            "void toggle_open_mic_mute", session.index("MicrophoneEvent pump_open_microphone(")
        )]
        self.assertNotIn("Snapshot snapshot", open_mic)
        self.assertNotIn("capture_snapshot", open_mic)
        desktop = read("src/fallout/desktop_input.hpp")
        self.assertIn("desktop_input.pump(*runtime, session,", entry)
        self.assertIn("const auto event = session->pump_open_microphone(now)", desktop)
        self.assertIn("if (event != MicrophoneEvent::none)", desktop)
        self.assertIn("session->bind_voice_target(snapshot)", desktop)
        self.assertIn("session->voice_target_form_id()", desktop)

        context = read("src/client/context_publication.hpp")
        initialize = context[context.index("if (initialize_first)") : context.index(
            "const auto outcome = publish(snapshot, target, cancellation);", context.index("if (initialize_first)")
        )]
        self.assertIn('notify_("SYNTH connected")', initialize)
        self.assertIn("return;", initialize)
        self.assertIn("[[nodiscard]] bool initialize(Snapshot snapshot) { return context_.initialize(std::move(snapshot)); }", session)

    def test_chatbox_is_one_framework_window_that_synth_alone_owns(self) -> None:
        adapter = read("src/ui/menu_framework_ui.hpp")
        # The official window API. Creation is deferred to the framework's own
        # render lifecycle, because AddWindow mutates the framework's window
        # registry and the pages register at kPostLoad while it is still starting.
        self.assertIn("F4SEMenuFramework::AddWindow(render_chatbox", adapter)
        self.assertEqual(adapter.count("F4SEMenuFramework::AddWindow("), 1)
        self.assertIn("InputTextMultiline", adapter)
        # Closing is SYNTH clearing its own window flag, never a framework
        # close call: the framework keeps ownership of its main menu.
        self.assertNotIn("F4SEMenuFramework::CloseMenu", adapter)
        self.assertIn("IsOpen.store(false)", adapter)

        entry = read("src/flat/plugin_entry.cpp")
        # Keep the target attached to the submission; the legacy string drain is not a flat-pump API.
        self.assertIn("synth::ui::Chatbox::take_submission()", entry)
        self.assertNotIn("Chatbox::take_message()", entry)
        drain = entry[entry.index("if (auto submission = menu_mode ? std::nullopt : synth::ui::Chatbox::take_submission())")
                      : entry.index("if (!session->runtime_paused() && (profile_requested || now >= next_profile_refresh))")]
        self.assertIn("if (submission->target) {", drain)
        self.assertIn("!target.session.is_cancelled()", drain)
        self.assertIn("target.session.generation()==runtime->generation()", drain)
        self.assertIn("runtime->capture_actor_snapshot(now,target.form_id)", drain)
        self.assertIn("session->submit_prompt(snapshot, target,", drain)
        self.assertIn("SYNTH targeted prompt is no longer valid; no message was sent", drain)
        self.assertEqual(drain.count("submit_text("), 2)
        self.assertIn('target.manual_chat', drain)
        self.assertIn('session->submit_text(std::move(snapshot), std::move(submission->text), nullptr, chat_composing)', drain)
        targeted, automatic = drain.split('if (submission->target) {', 1)[1].split('} else {', 1)
        guard = 'if (session.get() != owner || runtime->generation() != generation) return;'
        for branch in (targeted, automatic):
            self.assertLess(branch.rindex('runtime->capture'), branch.index(guard))
            self.assertLess(branch.index(guard), branch.index('session->submit_'))
        self.assertNotIn('session->submit_text(runtime->capture_snapshot', drain)
        session = read("src/client/plugin_session.hpp")
        prompt = session[session.index("bool submit_prompt(") : session.index("private:", session.index("bool submit_prompt("))]
        self.assertNotIn("selected_target(", prompt)
        self.assertIn("actor.form_id()==target.form_id", prompt)
        for field in ("origin_plugin", "base_form_id", "base_origin_plugin", "playthrough_id"):
            self.assertIn(f"current->{field}!=target.{field}", prompt)
        self.assertIn("synth::ui::Chatbox::request_open()", entry)
        self.assertNotIn("session->submit_text(runtime->capture_snapshot(now)", entry)

    def test_autochat_session_admission_and_flow_idle(self) -> None:
        session = read("src/client/plugin_session.hpp")
        # External Ask and submit_prompt reach Auto Chat only through queue_text_for_actor without retained controls.
        external = session[session.index("bool submit_external(") : session.index("bool submit_prompt(")]
        self.assertIn("return queue_text_for_actor(std::move(snapshot),std::string{request.text},target);", external)
        prompt = session[session.index("bool submit_prompt(") : session.index("private:", session.index("bool submit_prompt("))]
        self.assertIn("return queue_text_for_actor(std::move(snapshot),std::move(text),actor);", prompt)
        queue = session[session.index("bool queue_text_for_actor(") : session.index("public:", session.index("bool queue_text_for_actor("))]
        refusal = queue.index('if (!retained_controls && controls.mode == "AUTOCHAT") {')
        # Refused visibly before enrichment, request submission or turn replacement; never rerouted to Standard.
        self.assertLess(refusal, queue.index("enrich_selected_actor("))
        self.assertLess(refusal, queue.index("requests_.submit_text("))
        rejected = queue[refusal : queue.index("}", refusal)]
        self.assertLess(rejected.index("push_notification("), rejected.index("return false;"))
        self.assertLess(refusal, queue.index("begin_player_turn("))
        self.assertIn("const auto controls = retained_controls.value_or(server_control_.state().selection);", queue)
        # Auto Chat refuses external Ask without rerouting to Standard; filler admission goes through filler_admissible().
        self.assertIn("filler_admissible(controls, actor_key(target))", queue)
        self.assertNotIn('"STANDARD"', queue)
        self.assertIn("if (retained_controls) dialogue_.watch_autochat(", queue)
        # A text-only queued caption keeps the watched flow busy.
        probe = session[session.index("autochat_departure_probe(") : session.index("void submit_autochat_departure(")]
        for check in ("requests_.responses() == 0", "actions_.active() == 0", "!speech_.jobs_active()",
                      "speech_.playback_idle()", "speech_.captions_idle()", "rechat_.try_idle()"):
            with self.subTest(check=check):
                self.assertIn(check, probe)
        dialogue = read("src/client/player_dialogue.hpp")
        observe = dialogue[dialogue.index("bool observe_autochat(") : dialogue.index("prepare_chat_target(")]
        self.assertNotIn("departures", observe)
        capture = read("src/fallout/commonlib_capture.hpp")
        presence = capture[capture.index("conversation_actor_presence(") :]
        presence = presence[: presence.index("\n}\n")]
        # Missing player/actor cell is unavailable before any dead/disabled/deleted departure.
        self.assertLess(presence.index("if (!player_cell || !actor_cell) return Status::unavailable;"),
                        presence.index("IsDead(false)"))

    def test_pages_and_hotkeys_are_preserved(self) -> None:
        catalog = read("src/ui/settings_catalog.hpp")
        for title in ("Controls", "Voice & Audio", "Dialogue & HUD", "NPC Activation", "NPCs & World", "Status"):
            with self.subTest(page=title):
                self.assertIn(f'{{"{title}", detail::', catalog)
        for key in (
            "TalkToNPC",
            "ToggleVoice",
            "SYNTHControl",
            "ManualActivate",
            "StopTalking",
            "PipVision",
            "OpenMicMute",
            "WriteDiary",
            "CancelConversation",
            "ItemNpc",
        ):
            with self.subTest(hotkey=key):
                self.assertIn(f'"{key}"', catalog)
        # Help text carried over from the previous settings surface.
        self.assertIn("Hold to talk to the selected NPC. Unbound by default.", catalog)
        self.assertIn("Reconnect SYNTH and republish the current Fallout runtime context", catalog)

    def test_one_authoritative_persisted_settings_source(self) -> None:
        session = read("src/client/plugin_session.hpp")
        self.assertIn("Data/F4SE/Plugins/SYNTH.ini", session)
        self.assertIn("Data/F4SE/Plugins/SYNTH_custom.ini", session)
        self.assertNotIn("Data/MCM", session)

        store = read("src/ui/settings_store.hpp")
        self.assertIn("Data/F4SE/Plugins/SYNTH_custom.ini", store)

        shipped = read("Data/F4SE/Plugins/SYNTH.ini")
        for section in ("[Hotkeys]", "[AutoActivate]", "[Behavior]", "[Audio]", "[Tools]"):
            with self.subTest(section=section):
                self.assertIn(section, shipped)
        # Unbound is the shipped default for every hotkey.
        hotkeys = shipped.split("[Hotkeys]", 1)[1].split("[AutoActivate]", 1)[0]
        bindings = [line for line in hotkeys.splitlines() if "=" in line and not line.lstrip().startswith(";")]
        self.assertEqual(len(bindings), 12)
        for line in bindings:
            with self.subTest(line=line):
                self.assertTrue(line.strip().endswith("=0"))

        for lane in ("flat", "vr"):
            entry = read(f"src/{lane}/plugin_entry.cpp")
            with self.subTest(lane=lane):
                if lane == "flat":
                    self.assertNotIn("Data/MCM", entry)
                self.assertIn("settings_override_path()", entry)
                # The parser only accepts true/false, so re-arming must not write "0".
                self.assertIn('write_setting("Tools", "InitializeSYNTH", "false")', entry)

    def test_flat_lane_pins_the_consumer_header(self) -> None:
        pins = read("cmake/DependencyPins.cmake")
        self.assertIn("SYNTH_MENU_FRAMEWORK_REPOSITORY", pins)
        self.assertIn("SYNTH_MENU_FRAMEWORK_REVISION", pins)
        revision = re.search(r'SYNTH_MENU_FRAMEWORK_REVISION "([0-9a-f]{40})"', pins)
        self.assertIsNotNone(revision)

        xmake = read("xmake.lua")
        self.assertIn('option("menuframework_dir")', xmake)
        self.assertIn("--menuframework_dir", xmake)

        script = read("scripts/build-flat.ps1")
        self.assertIn("F4SEMenuFramework", script)
        self.assertIn(revision.group(1), script)
        self.assertIn("F4SEMenuFramework revision mismatch", script)
        self.assertIn("--menuframework_dir=$MenuFrameworkHeaders", script)

        provenance = read("provenance/F4SEMENUFRAMEWORK.md")
        self.assertIn(revision.group(1), provenance)
        self.assertIn("DCCStudios/F4SEMenuFramework", provenance)
        self.assertIn("LICENSE", provenance)


class PowerShellBuildScriptTests(unittest.TestCase):
    scripts = ("scripts/build-flat.ps1", "scripts/build-vr.ps1")

    def test_player_event_sampling_is_scalar_and_independent_of_response_work(self) -> None:
        capture = read("src/fallout/commonlib_capture.hpp").split("player_event_sample(", 1)[1].split("struct FactionCapture", 1)[0]
        self.assertLess(capture.index("runtime.assert_game_thread()"), capture.index("RE::PlayerCharacter"))
        for expected in ("player->GetLevel()", "player->IsInCombat()", "player->IsDead(false)", "game_time_ticks()",
                         "runtime.generation() == generation"):
            self.assertIn(expected, capture)
        for forbidden in ("actor_snapshot(", "nearby_actors(", "active_quest_snapshot(", "inventory_snapshot(", "Get3D(", "PlayerCamera"):
            self.assertNotIn(forbidden, capture)
        entry = read("src/flat/plugin_entry.cpp")
        unavailable = entry.split("if (now < runtime_ready_after || !world_ready)", 1)[1].split("return;", 1)[0]
        self.assertIn("session->observe_player_events(std::nullopt)", unavailable)
        sample = entry.split("if (!menu_mode && session->player_event_sample_due(now))", 1)[1].split("if (!menu_mode && session->quest_event_capture_ready())", 1)[0]
        self.assertIn("session.get() == owner_session && runtime->generation() == owner_generation", sample)
        due = read("src/client/observed_event_delivery.hpp").split("bool player_event_sample_due(", 1)[1].split("std::optional<core::CombatantIdentity> enemy_awareness_capture_target(", 1)[0]
        for forbidden in ("active_responses_", "active_actions_", "playback_", "microphone_", "try_submit", "health()"):
            self.assertNotIn(forbidden, due)
        self.assertIn("std::chrono::seconds{1}", read("src/core/player_event_sampler.hpp"))

    def test_player_event_delivery_uses_fresh_context_and_game_thread_receipts(self) -> None:
        observations = read("src/client/observed_event_delivery.hpp")
        delivery = observations.split("bool publish_player_event(Snapshot snapshot)", 1)[1].split("player_reaction(core::SnapshotClock::time_point now)", 1)[0]
        self.assertIn("player_event_receipt_.exchange", delivery)
        self.assertIn("player_events_.acknowledge", delivery)
        self.assertLess(delivery.index("busy_()"), delivery.index("network_.try_submit("))
        self.assertIn("player_event_owner_.emplace(current_turn_());", delivery)
        worker = delivery.split("[this, snapshot=", 1)[1]
        self.assertNotIn("player_events_.", worker)
        for expected in ("client_.begin_context_turn()", "snapshot->captured_at() > std::chrono::seconds{2}",
                         "std::nullopt, event)", "player_event_receipt_.store", "cancellation.is_cancelled()"):
            self.assertIn(expected, worker)
        session = read("src/client/plugin_session.hpp")
        self.assertIn("{ return observations_.publish_player_event(std::move(snapshot)); }", session)
        # Delivery state has one owner; the session keeps only cross-feature gates and forwards.
        for moved in ("quest_events_.", "actor_events_.", "player_events_.", "player_event_receipt_", "player_event_owner_",
                      "quest_event_tasks_", "actor_event_tasks_", "player_event_tasks_", "next_quest_event_attempt_",
                      "next_actor_event_attempt_", "next_player_event_attempt_", "enemy_awareness_mutex_",
                      "enemy_awareness_cache_", "enemy_awareness_sampler_", "actor_enricher_"):
            self.assertNotIn(moved, session)
        busy = session.split("observations_{{", 1)[1].split("ObservedEventDelivery observations_;", 1)[0]
        for expected in ("dialogue_.recording()", "requests_.responses() != 0", "actions_.active() != 0",
                         "speech_.jobs_active()", "!speech_.playback_idle()", "current_turn_token()"):
            self.assertIn(expected, busy)
        self.assertLess(session.index("    RechatContinuation rechat_;"), session.index("    ObservedEventDelivery observations_;"))
        # One quest buffer, owned by the session and borrowed by both context and observations.
        self.assertLess(session.index("    QuestEventDelivery quest_events_;"), session.index("    ContextPublication context_;"))
        self.assertIn("observations_{{configuration_, client_, network_, context_, quest_events_,", session)
        self.assertIn("    QuestEventDelivery& quest_events_;", observations)
        self.assertNotIn("acknowledge_journal", observations)
        stop = session.split("void request_stop() noexcept {", 1)[1].split("voice_samples_.request_stop();", 1)[0]
        self.assertLess(stop.index("social_.reset();"), stop.index("observations_.stop();"))
        self.assertLess(stop.index("observations_.stop();"), stop.index("diary_.stop();"))
        retire = observations.split("void stop() noexcept {", 1)[1].split("}", 1)[0]
        self.assertLess(retire.index("clear_enemy_awareness();"), retire.index("quest_events_.stop();"))
        self.assertLess(retire.index("quest_events_.stop();"), retire.index("actor_events_.stop();"))
        context = read("src/client/context_publication.hpp")
        self.assertIn("if (quest_events_enabled_) quest_events_.acknowledge_journal(owned_snapshot, outcome.context_binding.sequence);", context)
        for forbidden in ("PluginSession", "RE::", "REL::", "IFalloutRuntime", "dialogue_.", "speech_.", "actions_."):
            self.assertNotIn(forbidden, observations)
        enrich = observations.split("bool enrich_selected_actor(", 1)[1].split("private:", 1)[0]
        self.assertLess(enrich.index("actor_enricher_(snapshot, found->form_id())"), enrich.index("std::scoped_lock lock{enemy_awareness_mutex_}"))
        entry = read("src/flat/plugin_entry.cpp")
        self.assertLess(entry.index("const auto player_history ="), entry.index("const auto combat_bark ="))

    def test_player_reactions_are_receipt_gated_fresh_and_one_shot(self) -> None:
        session = read("src/client/plugin_session.hpp")
        reaction = session.split("bool maybe_trigger_player_reaction(", 1)[1].split("private:", 1)[0]
        for expected in ("observations_.player_reaction(now)", "client_.player_reactions_ready()", "snapshot->player().in_combat()",
                         "select_observation_reactor", "std::chrono::seconds{60}", "observations_.consume_player_reaction(serial)",
                         "observations_.player_event_tasks() != 0"):
            self.assertIn(expected, reaction)
        observations = read("src/client/observed_event_delivery.hpp")
        self.assertIn("return player_events_.reaction(now);", observations)
        self.assertIn("return player_events_.consume_reaction(serial);", observations)
        for forbidden in (".get()", "begin_context_turn", "publish_snapshot", "RE::", "REL::"):
            self.assertNotIn(forbidden, reaction)
        self.assertIn("activation_.select_observation_reactor(*snapshot, now,", reaction)
        self.assertIn('activation_.queue_context_trigger("player_reaction"', reaction)
        # Activation and trigger RPC state has one owner; the session keeps admission and line routing.
        triggers = read("src/client/activation_triggers.hpp")
        worker = triggers.split("bool queue_context_trigger(", 1)[1].split("private:", 1)[0]
        self.assertIn("snapshot->captured_at() > std::chrono::seconds{2}", worker)
        self.assertIn('kind=="player_reaction"', worker)
        self.assertIn("line_(line, snapshot, cancellation, !one_shot, combat_bark, start_by)", worker)
        self.assertLess(worker.index("observations_.enrich_selected_actor(snapshot, actor)"), worker.index("network_.try_submit("))
        self.assertIn("handle_line(line, snapshot, cancellation, allow_followup, {}, combat_bark, companion_start_by)", session)
        for moved in ("activation_mutex_", "last_automatic_actor_", "automatic_activation_cadence_", "active_quest_actors_",
                      "activity_mutex_", "last_activity_at_", "last_combat_bark_at_", "bool queue_context_trigger(",
                      "select_observation_reactor(const", "client_.activate("):
            self.assertNotIn(moved, session)
        for forbidden in ("PluginSession", "RE::", "REL::", "IFalloutRuntime", "speech_.", "actions_.", "rechat_."):
            self.assertNotIn(forbidden, triggers)
        self.assertLess(session.index("    ObservedEventDelivery observations_;"), session.index("    ActivationTriggers activation_;"))
        activation = triggers.split("bool submit_activation(", 1)[1].split("void forget(", 1)[0]
        self.assertLess(activation.index("automatic_activation_cadence_.due("), activation.index("observations_.enrich_selected_actor("))
        self.assertLess(activation.index("observations_.enrich_selected_actor("), activation.index("network_.try_submit("))
        self.assertIn("if (active_quest_actors_.size() == 128) active_quest_actors_.erase(active_quest_actors_.begin());", activation)
        self.assertLess(activation.index("network_.try_submit("), activation.index("automatic_activation_cadence_.admitted("))
        entry = read("src/flat/plugin_entry.cpp")
        self.assertLess(entry.index("const auto player_history ="), entry.index("const auto player_reaction ="))
        self.assertLess(entry.index("const auto player_reaction ="), entry.index("const auto quest_reaction ="))
        # The opt-in companion remark follows combat barks, precedes generic reactions and cancels only its child source.
        self.assertLess(entry.index("const auto combat_bark ="), entry.index("const auto companion_comment ="))
        self.assertLess(entry.index("const auto companion_comment ="), entry.index("const auto player_reaction ="))
        owned = session.split("void cancel_companion_remark(", 1)[1].split("\n    }\n", 1)[0]
        for forbidden in ("replace_turn", "stop_dialogue", "begin_player_turn", "cancel_turn_if_owner"):
            self.assertNotIn(forbidden, owned)
        vr_entry = read("src/vr/plugin_entry.cpp")
        self.assertLess(vr_entry.index("const auto combat_bark ="), vr_entry.index("const auto companion_comment ="))
        self.assertLess(vr_entry.index("const auto companion_comment ="), vr_entry.index("const auto player_reaction ="))

    def test_combat_interrupts_a_turn_without_retiring_the_runtime_session(self) -> None:
        session = read("src/client/plugin_session.hpp")
        interruption = session.split("void interrupt_dialogue_for_combat()", 1)[1].split("void hard_halt()", 1)[0]
        for expected in ("cancel_voice_capture()", "dialogue_.external_owner()",
                         'begin_player_turn(actor.value_or(""))', "dialogue_.begin_external(std::move(actor))", "mark_activity()"):
            self.assertIn(expected, interruption)
        for forbidden in ("terminal_.store", "halting_.store", "cancel_all", "hard_halt(", "retire", "invalidate",
                          "active_quest_actors_.clear", "conversation_cooldowns_.clear", "dispatcher_.discard_pending"):
            self.assertNotIn(forbidden, interruption)
        for lane in ("flat", "vr"):
            entry = read(f"src/{lane}/plugin_entry.cpp")
            combat = entry.split("if (player_in_combat && !player_was_in_combat &&", 1)[1].split("player_was_in_combat =", 1)[0]
            self.assertNotIn("enable_combat_dialogue", combat)
            self.assertIn("session->cancels_dialogue_on_combat()", combat)
            self.assertIn("session->interrupt_dialogue_for_combat();", combat)
            self.assertNotIn("session->hard_halt()", combat)
            self.assertIn("desktop_input.reset()" if lane == "flat" else "voice_capture_down = false", combat)
            binding = "hotkeys.hard_halt" if lane == "flat" else "configuration.hotkeys.hard_halt"
            manual_halt = entry.split(f"hotkey_pressed({binding})", 1)[1].split("return;", 1)[0]
            self.assertIn("session->hard_halt();", manual_halt)

    def test_confirmed_trade_is_advertised_only_with_a_presenter(self) -> None:
        publication = read("src/client/context_publication.hpp")
        flat = publication.split("if (variant == core::RuntimeVariant::flat) {", 1)[1].split("if (variant == core::RuntimeVariant::vr) {", 1)[0]
        self.assertIn("if (trade_confirmation_available) {", flat)
        session = read("src/client/plugin_session.hpp")
        # The presenter state is the trade_confirmation_available argument; tolerate argument-list reflow.
        self.assertRegex(session, r"orders_available,\s*trade::prompt\(\)\.installed\(\)\s*,")
        self.assertIn("observed_dialogue_available, orders_available,", session)
        self.assertIn('action->name == "barter" && !order_replies_.claim(line, *action, cancellation)', session)
        self.assertIn('result.push_back("action.trade_confirmation");', flat)
        # Flat lists it in its own block; VR only together with the VR exchange.
        self.assertEqual(publication.count('"action.barter"'), 2)
        framework = read("src/ui/menu_framework_ui.hpp")
        self.assertIn("trade::prompt().set_installed(true);", framework)
        self.assertIn("trade_prompt_tick();", framework)

    def test_microphone_turn_publishes_owned_context_before_dialogue(self) -> None:
        session = read("src/client/plugin_session.hpp")
        voice = session.split("bool end_voice_capture(", 1)[1].split("prepare_chat_target(const Snapshot& snapshot)", 1)[0]
        self.assertIn("const auto controls = voice->controls;", voice)
        self.assertNotIn("control_state().selection", voice)
        self.assertLess(voice.index("enrich_selected_actor(snapshot, target)"), voice.index("requests_.submit_voice("))
        self.assertLess(voice.index("requests_.submit_voice("), voice.index("dialogue_.own_external_work(actor_key(target))"))
        requests = read("src/client/dialogue_requests.hpp")
        voice_request = requests.split("bool submit_voice(", 1)[1].split("private:", 1)[0]
        self.assertLess(voice_request.index("client_.upload_media("), voice_request.index("begin_context_turn()"))
        self.assertLess(voice_request.index("begin_context_turn()"), voice_request.index("publish_(snapshot,"))
        self.assertLess(voice_request.index("publish_(snapshot,"), voice_request.index("client_.send_audio("))
        self.assertIn("context_outcome.context_binding, controls", voice_request)
        self.assertIn("SYNTH voice context failed:", voice_request)
        self.assertIn("SYNTH network queue is full; voice input discarded", voice_request)
        self.assertIn("holds_.suspend(cancellation);", voice_request)
        self.assertIn("deadline, std::move(turn),", voice_request)
        dialogue = read("src/client/player_dialogue.hpp")
        recording = dialogue.split("std::optional<VoiceTurn> end_voice_capture(", 1)[1].split("pump_open_microphone(", 1)[0]
        self.assertIn("std::exchange(voice_target_, std::nullopt)", recording)
        self.assertIn("conversation_target(*snapshot, controls, &*retained,", recording)
        self.assertIn("auto controls = voice_controls_;", recording)
        self.assertIn("std::exchange(voice_turn_, {})", recording)
        self.assertIn('const auto untargeted = controls.mode == "NARRATOR" || controls.mode == "INJECTION_LOG";', recording)
        missing = recording.split("if (!selected && !untargeted) {", 1)[1].split("}", 1)[0]
        self.assertIn("return std::nullopt;", missing)
        self.assertIn("VoiceTurn result{std::move(*wave), controls, untargeted ? std::nullopt : selected, turn, {}};", recording)
        self.assertIn("return result;", recording)
        self.assertIn("const auto target = voice->target ? identity(*voice->target) : identity(snapshot->player());", voice)
        self.assertNotIn("current_controls()", recording)
        for lane in ("flat", "vr"):
            entry = read(f"src/{lane}/plugin_entry.cpp")
            if lane == "flat":
                self.assertIn("desktop_input.finish_frame(session.get())", entry)
                entry = read("src/fallout/desktop_input.hpp")
                self.assertIn("session->begin_voice_capture(snapshot)", entry)
                self.assertIn("session->bind_voice_target(snapshot)", entry)
                self.assertIn("session->voice_target_form_id()", entry)
                self.assertIn("game.capture_actor_snapshot(now, actor)", entry)
                self.assertIn("session.get() != owner || game.generation() != generation", entry)
                self.assertIn("if (!snapshot || !current()) return {};", entry)
                self.assertIn("if (session) session->cancel_voice_capture();", entry)
                continue
            self.assertIn("session->begin_voice_capture(snapshot)", entry)
            self.assertIn("session->bind_voice_target(snapshot)", entry)
            self.assertIn("session->voice_target_form_id()", entry)
            self.assertIn("runtime->capture_actor_snapshot(now, actor)", entry)
            self.assertIn("session.get() != owner || runtime->generation() != generation", entry)
            capture = entry.split("const auto capture_voice_scene =", 1)[1].split("const auto voice_held", 1)[0]
            self.assertIn("if (!snapshot)", capture)
            self.assertIn("session->cancel_voice_capture()", capture)
            self.assertIn("voice_capture_down = false", capture)
        text_admission = session.split("bool submit_text(", 1)[1].split("bool external_ready()", 1)[0]
        self.assertIn("if (!queue_text_for_actor(std::move(snapshot), std::move(turn->text), target, turn->controls, "
                      "turn->intent, chat_composing, turn->object_npc))", " ".join(text_admission.split()))
        self.assertIn("dialogue_.admit_text(*snapshot, std::move(text), retained, client_.native_turn_ready(),", text_admission)
        text_turn = session.split("bool queue_text_for_actor(", 1)[1].split("static std::optional<std::string> clipboard_text", 1)[0]
        self.assertLess(text_turn.index("enrich_selected_actor(snapshot, target)"), text_turn.index("requests_.submit_text("))
        self.assertLess(text_turn.index("requests_.submit_text("), text_turn.index("claim_external_work(actor_key(target))"))
        text_request = requests.split("bool submit_text(", 1)[1].split("bool submit_voice(", 1)[0]
        self.assertLess(text_request.index("begin_context_turn()"), text_request.index("publish_(snapshot,"))
        self.assertLess(text_request.index("publish_(snapshot,"), text_request.index("client_.send_text("))
        self.assertIn("context_outcome.context_binding, controls, intent", text_request)
        self.assertIn("SYNTH network queue is full; text input discarded", text_request)
        self.assertIn("deadline, std::move(turn),", text_request)
        wiring = session.split("requests_{{client_, network_, terminal_, conversation_holds_,", 1)[1].split("speech_{", 1)[0]
        for expected in ("publish_snapshot(snapshot, target, std::move(cancellation), nullptr, {}, {}, {}, controls)",
                         "handle_line(line, snapshot, cancellation); }", "return social_.notify_input(outcome);"):
            self.assertIn(expected, wiring)
        for forbidden in ("RE::", "REL::", "PluginSession", "IFalloutRuntime"):
            self.assertNotIn(forbidden, requests)
        self.assertIn(".protocol_version = 2", session)
        context = read("src/client/context_publication.hpp")
        publication = context.split("RequestOutcome publish(", 1)[1].split("private:", 1)[0]
        self.assertIn("client_.publish_context(0,", publication)
        self.assertNotIn("selected_target(", publication)
        # Social hydration and response rollback stay outside the publisher; it reaches them only by hooks.
        self.assertLess(publication.index("*published_audience = std::move(audience)"), publication.index("hydrate_social_(outcome, snapshot);"))
        self.assertLess(publication.index("hydrate_social_(outcome, snapshot);"), publication.index("invalidate_response_(cancellation);"))
        # The revision is read before the send; the shared SaveCheckpoint saves and covers it before inventory moves.
        self.assertLess(publication.index("const auto checkpoint_revision=checkpoint_.revision();"), publication.index("client_.publish_context(0,"))
        self.assertLess(publication.index("client_.publish_context(0,"), publication.index("checkpoint_.acknowledge(client_, outcome,"))
        self.assertLess(publication.index("checkpoint_.acknowledge(client_, outcome,"), publication.index("acknowledged_inventory_frame_.compare_exchange_weak("))
        # A heard receipt raises only its live binding's frontier; every saved ACK needs an exact
        # context_accepted, so a bare completion never advances the cutoff (executed in native_playback_tests
        # and by the loopback dialogue driver through the same SaveCheckpoint).
        checkpoint = read("src/client/save_checkpoint.hpp")
        acknowledge = checkpoint.split("bool acknowledge(", 1)[1].split("private:", 1)[0]
        self.assertLess(acknowledge.index("!client.context_accepted(outcome)"), acknowledge.index("store_->acknowledge(binding_.epoch,"))
        self.assertLess(acknowledge.index("store_->acknowledge(binding_.epoch,"), acknowledge.index("acknowledged_.compare_exchange_weak("))
        heard = checkpoint.split("void note_heard_receipt(", 1)[1].split("void note_wait_outcome(", 1)[0]
        self.assertLess(heard.index("store_->writer_current(binding_.epoch)"), heard.index("serial_.fetch_add("))
        self.assertIn("checkpoint_.note_heard_receipt(generation, cancellation);", context)
        self.assertNotIn("heard_receipt", publication)
        for moved in ("save_context_", "save_binding_", "history_checkpoint_"):
            self.assertNotIn(moved, context)
        receipts = read("src/client/speech_receipts.hpp")
        exchange = receipts.split("SpeechReceiptExchange exchange_speech_receipt(", 1)[1]
        self.assertLess(exchange.index("client.send_speech_receipt("), exchange.index("accepted_receipt_state(result.outcome)"))  # Not transport completion.
        self.assertLess(exchange.index("accepted_receipt_state(result.outcome)"), exchange.index("result.accepted_state == \"spoken\""))
        self.assertLess(exchange.index("result.accepted_state == \"spoken\""), exchange.index("heard(value.generation, cancellation);"))
        delivery = read("src/client/speech_delivery.hpp")
        drain = delivery.split("void flush_speech_receipts(", 1)[1].split("void queue_speech(", 1)[0]
        self.assertIn("exchange_speech_receipt(client_, value, cancellation, terminal_, heard_receipt_);", drain)
        self.assertIn("return speech_receipt_hook(speech_receipts_, line, dialogue, client_.native_turn_ready());", delivery)
        # Ordinary delivery receipts: only an explicitly marked line gets a hook, with the snapshot's canonical player,
        # and only the exchanged (validated) outcome settles a gated rechat parent.
        hook = delivery.split("TerminalHook receipt_hook(", 1)[1].split("std::optional<bool> receipt_settled(", 1)[0]
        self.assertLess(hook.index("if (dialogue.receipt_required)"), hook.index("ordinary_speech_receipt_hook(speech_receipts_, line, dialogue, wire_identity(snapshot->player()),"))
        self.assertIn("client_.delivery_receipts_ready()", hook)
        self.assertLess(drain.index("exchange_speech_receipt(client_, value, cancellation, terminal_, heard_receipt_);"),
                        drain.index("speech_receipts_->settle(value, exchange.heard);"))
        ordinary = receipts.split("ordinary_speech_receipt_hook(", 1)[1].split("accepted_receipt_state(", 1)[0]
        self.assertIn("!dialogue.receipt_required", ordinary)
        self.assertIn("if (!dialogue->receipt_required) context_.note_dialogue_history(snapshot->variant(), owner);", session)
        # A dispatched player input raises its own possible-history frontier from the exact input outcome.
        requests = read("src/client/dialogue_requests.hpp")
        self.assertEqual(requests.count("input_outcome_(outcome);"), 2)
        self.assertIn("context_.note_possible_input_history(*possible, cancellation_.token());", session)
        rechat = read("src/client/rechat_continuation.hpp")
        self.assertIn("pending_->receipt_gated = said && (said->receipt_required || said->native_turn);", rechat)
        self.assertIn("speech_.receipt_settled(rechat.binding.generation, rechat.parent.request_id,", rechat)
        self.assertNotIn("send_speech_receipt(", delivery)
        self.assertIn("context_.note_heard_receipt(generation, cancellation);", session)
        # The loopback driver runs the same shared receipt path and checkpoint, never a copied facsimile.
        driver = read("tests/loopback_dialogue/loopback_dialogue_driver.cpp")
        for shared in ("client::speech_receipt_hook(outbox,", "client::exchange_speech_receipt(first.synth,",
                       "&client::SaveCheckpoint::note_heard_receipt, &first.checkpoint",
                       "checkpoint.acknowledge(synth, outcome, playthrough, revision, generation, owner.token())"):
            self.assertIn(shared, driver)
        for copied in ("send_speech_receipt(", "speech_receipt_accepted", "store.acknowledge(", "context_accepted(",
                       "speech_receipt_outcome(", ".push("):
            self.assertNotIn(copied, driver)
        loop = driver.split("for (int attempt = 1; attempt <= 2; ++attempt)", 1)
        self.assertIn("CHECK(!first.checkpoint.due());", loop[0])
        self.assertLess(loop[1].index("first.checkpoint.due()"), loop[1].index("first.publish()"))
        for forbidden in ("social_mutex_", "social_tasks_.", "PluginSession", "RE::", "REL::", "IFalloutRuntime"):
            self.assertNotIn(forbidden, context)
        forwarder = session.split("RequestOutcome publish_snapshot(", 1)[1].split("std::optional<context::TargetContext> selected_target(", 1)[0]
        self.assertIn("return context_.publish(owned_snapshot, target, std::move(cancellation), published_audience, quest_events,", forwarder)
        self.assertIn("[this](core::CancellationToken cancellation) { invalidate_response(std::move(cancellation)); }", session)
        self.assertIn("social_.hydrate(outcome, snapshot);", session)
        social = read("src/client/social_task_execution.hpp")
        for forbidden in ("PluginSession", "RE::", "REL::"):
            self.assertNotIn(forbidden, social)
        for moved in ("social_mutex_", "social_tasks_", "social_delivery_", "social_execution_owner_", "social_dialogue_owner_"):
            self.assertNotIn(moved, session)
        self.assertLess(session.index("    ContextPublication context_;"), session.index("    SocialTaskExecution social_;"))
        self.assertLess(session.index("    SocialTaskExecution social_;"), session.index("    ActionExecution actions_;"))
        self.assertIn("return social_.release_for_action(actor, runtime);", session)
        self.assertLess(session.index("    voice::SampleWorker voice_samples_;"), session.index("    ContextPublication context_;"))
        for moved in ("world_context_mutex_", "history_checkpoint_", "acknowledged_world_", "save_binding_", "save_context_"):
            self.assertNotIn(moved, session)
        actions = read("src/client/action_execution.hpp")
        self.assertIn('}, pending.binding, std::move(inventory), std::move(transfer),', actions)
        self.assertIn('action.name=="give_caps_to" || action.name=="take_caps_from_player", action.name=="take_caps_from_player", action.name=="take_item_from_player", action.name=="open_inventory",', actions)
        self.assertIn("route_line_(continuation, continuation_snapshot, cancellation)", actions)
        self.assertLess(session.index("    ContextPublication context_;"), session.index("    ActionExecution actions_;"))
        rechat = read("src/client/rechat_continuation.hpp")
        for forbidden in ("PluginSession", "RE::", "REL::", "IFalloutRuntime"):
            self.assertNotIn(forbidden, rechat)
        for moved in ("rechat_mutex_", "pending_rechat_", "rechat_capture_->", "rechat_capture_.", "prefetched_rechat_", "PendingRechat", "queue_rechat("):
            self.assertNotIn(moved, session)
        self.assertLess(session.index("    ActionExecution actions_;"), session.index("    RechatContinuation rechat_;"))
        self.assertIn("pending_ = PendingRechat{actor, snapshot,", rechat)
        self.assertIn("rechat_.observe_speaker(line, *actor, snapshot, cancellation, caption, response_binding(line, cancellation, owner));", session)
        self.assertIn("response_binding(line, cancellation, owner)", session)
        self.assertIn("{line.generation, line.context_sequence, cancellation, line.turn_id, {},", session)
        self.assertIn("invalidate_response(owner)", session)
        self.assertIn("{line.request_id, line.line_id}", rechat)
        self.assertIn("client_.uses_rechat_parent_contract() ? std::optional{rechat.parent}", rechat)
        owner = 'const auto owner = begin_player_turn(actor_key(target), controls.mode == "CLOSE", actions::confirm::Interrupt::new_line);'
        self.assertLess(text_turn.index(owner), text_turn.index("requests_.submit_text("))
        self.assertIn("requests_.submit_text(std::move(snapshot), std::move(text), target, controls, intent, deadline, owner, std::move(action))", text_turn)
        self.assertIn("requests_.submit_voice(std::move(snapshot), std::move(voice->wave), target, controls, deadline, "
                      "voice->turn, std::move(voice->name_candidates)))", " ".join(voice.split()))
        self.assertEqual(dialogue.count("voice_turn_ = begin_turn();"), 2)
        self.assertEqual(session.count("[this] { return begin_player_turn({}, false, actions::confirm::Interrupt::push_to_talk); }"), 1)
        self.assertEqual(session.count("[this] { return begin_player_turn({}, false, actions::confirm::Interrupt::new_line); }"), 1)
        # Rechat owns deferred prefetch delivery and the child RPC; social owns its progress response;
        # PipVision owns its capture response.
        self.assertEqual(session.count("requests_.track_response("), 0)
        self.assertEqual(read("src/client/visual_capture.hpp").count("requests_.track_response("), 1)
        self.assertEqual(read("src/client/activation_triggers.hpp").count("requests_.track_response("), 2)
        self.assertEqual(rechat.count("requests_.track_response("), 2)
        self.assertEqual(social.count("requests_.track_response("), 1)
        self.assertEqual(context.count("requests_.track_response("), 1)
        self.assertEqual(requests.count("track_activity(responses_,"), 3)
        self.assertIn("std::size_t responses() const noexcept { return responses_.load(std::memory_order_acquire); }", requests)
        self.assertNotIn("std::atomic_size_t& responses()", requests)
        self.assertNotIn("requests_.responses().", session)
        self.assertNotIn("active_responses_", session)
        promote = rechat.split('bool promote_playing_parent() {', 1)[1].split('bool pump_delivered_parent(', 1)[0]
        self.assertIn('playing->caption == pending_->caption && pending_->response_complete', promote)
        self.assertIn('return actions_.while_idle([&] {', promote)
        self.assertIn('if (!capture_ && pending_ && (!pending_->receipt_gated || pending_->prepare) && playing &&', promote)
        self.assertIn('pending_->receipt_gated = said && (said->receipt_required || said->native_turn);', rechat)
        self.assertIn('pending_->prepare = said && said->receipt_required && !said->native_turn && caption->on_terminal && '
                      'said->timing == protocol_native::Dialogue::Timing::prepare && client_.timed_rechat_ready();',
                      " ".join(rechat.split()))
        client = read("src/client/synth_client.hpp")
        self.assertIn('const bool supported_init = framed_init && options_.runtime_variant == "flat";', client)
        self.assertIn('const bool vr_runtime = framed_init && options_.runtime_variant == "vr" && '
                      'options_.runtime_version == "1.2.72";', " ".join(client.split()))
        self.assertIn('timed_rechat_.store((supported_init || vr_runtime) && status->rechat_timing && '
                      'std::ranges::find(options_.capabilities, "speech.rechat_timing.v1") != options_.capabilities.end());',
                      " ".join(client.split()))
        self.assertIn('return timed_rechat_.load() && rechat_scene_ready() && delivery_receipts_ready();', client)
        prefetch = read("src/client/rechat_prefetch.hpp")
        self.assertIn('if (enrolled && !accepted) return {};', prefetch)
        self.assertIn('if (enrolled && (!parent_->prepare_rechat || !parent_->on_terminal)) return {};', prefetch)
        self.assertIn('(enrolled && next->timing != protocol_native::Dialogue::Timing::overlap)', prefetch)
        self.assertIn('if (rechat_.pump_prefetched()) return;', session)
        self.assertIn('if (rechat_.promote_playing_parent()) return;', session)
        self.assertIn('return actions_.try_while_idle([&] {', rechat)
        self.assertIn('prefetch->append(line);', rechat)
        self.assertIn('if (prefetch->claim_media(line)) speech_.prepare_rechat_media(line, prefetch);', rechat)
        capture_target = rechat.split('capture_target() {', 1)[1].split('void submit_capture(', 1)[0]
        self.assertIn('if (runtime_paused() || dialogue_.voice_active()) return {};', capture_target)
        self.assertIn('bool player_voice_active() const { return dialogue_.voice_active(); }', session)
        voice_priority = dialogue.split('bool voice_active() const noexcept {', 1)[1].split('}', 1)[0]
        self.assertIn('return voice_active_.load(std::memory_order_acquire);', voice_priority)
        self.assertNotIn('open_mic_', voice_priority)
        publication = dialogue.split('void publish_voice_activity() noexcept {', 1)[1].split('}', 1)[0]
        self.assertIn('ambient_player_voice_active(microphone_.recording(), open_mic_passive_recording_,', publication)
        self.assertIn('std::memory_order_release', publication)
        self.assertIn('std::atomic_bool voice_active_{};', dialogue)
        # Teardown publishes known inactivity without sampling game-thread flags; speech is published
        # before the turn and notification callbacks.
        teardown = dialogue.split('void cancel_microphone() noexcept {', 1)[1].split('}', 1)[0]
        self.assertIn('publish_voice_inactive();', teardown)
        self.assertNotIn('publish_voice_activity', teardown)
        detected = dialogue.split('if (!open_mic_voice_detected_) {', 1)[1].split('return {MicrophoneEvent::speech_started', 1)[0]
        self.assertLess(detected.index('publish_voice_activity();'), detected.index('begin_turn()'))
        self.assertLess(detected.index('publish_voice_activity();'), detected.index('notify_('))
        stop = dialogue.split('end_voice_capture(const Snapshot&', 1)[1].split('const auto retained', 1)[0]
        self.assertIn('catch (...)', stop)
        self.assertIn('publish_voice_inactive();', stop)
        ambient_voice = read('src/client/ambient_exchange.hpp').split('bool ambient_player_voice_active(', 1)[1].split('bool ambient_actor_class_supported(', 1)[0]
        self.assertIn('return recording && (!passive_open_mic || voice_detected);', ambient_voice)
        manual_voice = dialogue.split('bool begin_voice_capture(', 1)[1].split('void cancel_voice_capture()', 1)[0]
        self.assertIn('open_mic_passive_recording_ = false;', manual_voice)
        passive_voice = dialogue.split('OpenMicrophonePump pump_open_microphone(', 1)[1].split('[[nodiscard]]', 1)[0]
        self.assertIn('open_mic_passive_recording_ = true;', passive_voice)
        self.assertNotIn('is_cancelled() || runtime_paused()', capture_target)
        self.assertIn('diagnostics::ConversationStage::prefetch_received', rechat)
        deferred = " ".join(rechat.split()).split(
            'else if (auto lines = deferred.prefetch->take(now, client_.timed_rechat_ready(), deferred.prepare, released == true)) {',
            1)[1].split('bool promote_playing_parent()', 1)[0]
        self.assertIn('if (deferred.prepare && released == true && lines->size() == 3 &&', deferred)
        self.assertIn('status->code == "rechat_complete" && status->detail == "wait_for_receipt"', deferred)
        fallback = deferred.split('status->detail == "wait_for_receipt") {', 1)[1].split('} }', 1)[0]
        self.assertIn('deferred.prepare = false; pending_ = std::move(deferred); prefetched_.reset(); return true;', fallback)
        self.assertIn('capture_ = std::move(deferred)', deferred)
        self.assertNotIn('route_line_(', deferred)
        release = rechat.split('if (rechat->prefetched_lines) {', 1)[1].split('rechat->snapshot=std::move(snapshot)', 1)[0]
        self.assertIn('retained_target(*snapshot,retained)', release)
        self.assertIn('return dialogue_.selected_target(snapshot, false, &retained).has_value();', rechat)
        self.assertNotIn('selected_target(snapshot, false, &retained)', session)
        paused = release.split('if (runtime_paused() || deferred.pause_revision !=', 1)[1].split('prefetch->release(', 1)[0]
        self.assertIn('release_time - snapshot->captured_at() > std::chrono::seconds{2}) { '
                      'defer_capture(std::move(deferred)); return; }', ' '.join(paused.split()))
        self.assertLess(release.index('prefetch->release('), release.index('route_line_('))
        self.assertIn('!available(action->actor)', release)
        self.assertIn('!available(*action->target)', release)
        self.assertIn('prefetch->invalid(release_time)) { prefetch->cancel(); return; }', ' '.join(release.split()))
        self.assertIn("audio_.post_clip_ms, cancellation", read("src/client/speech_delivery.hpp"))
        admission = session.split("core::CancellationToken begin_player_turn(std::string actor = {}, bool close_capture = false,", 1)[1].split(
            "request_timeout_ms()", 1)[0]
        self.assertNotIn("transport_", admission)
        self.assertIn("dialogue_.cancel_interrupted_turn();", admission)
        cancel_dispatch = dialogue.split("void cancel_interrupted_turn() {", 1)[1].split("void begin_external(", 1)[0]
        self.assertIn("client_.take_interrupted_turn()", cancel_dispatch)
        self.assertNotIn("transport_", cancel_dispatch)
        self.assertNotIn("shutdown", cancel_dispatch)
        capabilities = read("src/client/context_publication.hpp").split("static std::vector<std::string> capabilities(", 1)[1].split("return result;", 1)[0]
        self.assertIn('"dialogue.rechat.ownership"', capabilities)
        self.assertLess(capabilities.index('"dialogue.rechat.ownership"'), capabilities.index("if (variant"))
        flat_capabilities = flat_capability_block(capabilities)
        self.assertIn('"action.inventory_observation"', flat_capabilities)
        vr_gear = capabilities.split("if (vr_equipment && result.size() + 3 <= capabilities_max) {", 1)[1].split("}", 1)[0]
        for marker in ('"action.inventory_observation"', '"action.equip_item"', '"action.unequip_item"'):
            self.assertIn(marker, flat_capabilities)
            self.assertIn(marker, vr_gear)
            self.assertEqual(capabilities.count(marker), 2)
        execution = read("src/client/action_execution.hpp").split("void execute_action(PendingAction pending)", 1)[1].split(
            "static protocol_native::Identity identity(", 1)[0]
        self.assertLess(execution.index("!client_.equipment_actions_ready()"), execution.index("dispatcher_.try_enqueue("))
        self.assertIn('control_.try_submit("control"', cancel_dispatch)
        self.assertLess(cancel_dispatch.index("[this, anchor = *anchor]"), cancel_dispatch.index("client_.cancel("))
        client = read("src/client/synth_client.hpp")
        control_rpc = client.split("RequestOutcome cancel(", 1)[1].split("RequestOutcome send_action_result", 1)[0]
        self.assertNotIn("request_mutex_", control_rpc)
        self.assertIn("expected_generation != generation_", control_rpc)
        self.assertNotIn("shutdown", admission)
        self.assertIn("network_.discard_cancelled()", admission)
        transport = read("src/net/winhttp_transport.hpp")
        self.assertIn("WINHTTP_FLAG_ASYNC", transport)
        cancel = transport.split("void cancel_all()", 1)[1].split("private:", 1)[0]
        self.assertIn("cancellation_epoch_.fetch_add", cancel)
        self.assertNotIn("WinHttpCloseHandle", cancel)
        self.assertNotIn("mutex", cancel)
        self.assertIn("WINHTTP_CALLBACK_STATUS_HANDLE_CLOSING", transport)
        self.assertIn("now >= deadline", transport)
        describe = read("src/client/visual_capture.hpp").split("std::optional<Described> describe(", 1)[1].split("bool react(", 1)[0]
        self.assertLess(describe.index("context_.publish(frozen.snapshot, frozen.subject, cancellation)"),
                        describe.index("client_.send_visual_capture("))
        self.assertIn("context_outcome.context_binding, action_id, background_portrait", describe)

    def test_windows_detection_is_powershell_51_safe(self) -> None:
        for relative in self.scripts:
            with self.subTest(script=relative):
                script = read(relative)
                self.assertIn("Get-Variable -Name IsWindows", script)
                self.assertIn("$env:OS -eq 'Windows_NT'", script)
                self.assertNotRegex(script, r"if \(-not \$IsWindows\)")

    def test_consume_requires_acknowledged_desktop_or_vr_receipts(self) -> None:
        capabilities = read("src/client/context_publication.hpp").split("static std::vector<std::string> capabilities(", 1)[1].split("return result;", 1)[0]
        flat_capabilities = flat_capability_block(capabilities)
        self.assertIn('"action.consume"', flat_capabilities)
        self.assertIn('"action.consume_inventory"', flat_capabilities)
        self.assertEqual(capabilities.count('"action.consume_inventory"'), 1)
        client = read("src/client/synth_client.hpp")
        self.assertIn('consumption_negotiated_.store(vr_exchange || consumption_support,', client)
        self.assertIn('consumption_support = supported_init && (transfer_support || status->code == '
                      '"init_consume_inventory_accepted") && uses_consumption_contract();', " ".join(client.split()))
        execution = read("src/client/action_execution.hpp").split("void execute_action(PendingAction pending)", 1)[1].split(
            "static protocol_native::Identity identity(", 1)[0]
        self.assertLess(execution.index("!client_.consumption_ready()"), execution.index("dispatcher_.try_enqueue("))
        self.assertIn("RuntimeActionName::consume", execution)
        self.assertIn('(action.name=="consume" && client_.consumption_ready())', execution)
        native = read("src/fallout/commonlib_actions.hpp")
        self.assertIn("case runtime::RuntimeActionName::consume:", native)
        self.assertIn("if (request.name == runtime::RuntimeActionName::consume) return VrInventory::apply(*actor, request);", native)
        self.assertNotIn("actor->DrinkPotion(", native)
        self.assertNotIn("REL::ID(2698330)", native)
        self.assertIn("main->threadID != REX::W32::GetCurrentThreadId()", native)
        self.assertIn("REL::ID(2231345)", native)
        self.assertIn("REL::ID(2226295)", native)
        self.assertLess(native.index("main->threadID == 0"), native.index("cast(consumable_caster, &parameters)"))
        self.assertLess(native.index("now() >= request.deadline"), native.index("cast(consumable_caster, &parameters)"))
        self.assertIn("actions::consumption_postcondition(before->items, after->items, item)", native)
        self.assertIn("return finish(std::move(result))", native)

    def test_diary_menu_uses_the_retained_target_and_existing_owned_request(self) -> None:
        menu = read("src/ui/control_menu.hpp")
        self.assertIn('Write Diary  [', menu)
        self.assertIn('control_submit(ControlAction::diary_target, target)', menu)
        entry = read("src/flat/plugin_entry.cpp")
        execution = entry.split("if (deferred_control_action && !menu_mode", 1)[1].split("if(pending_control_wait", 1)[0]
        self.assertIn("request->action == synth::ui::ControlAction::diary_target", execution)
        self.assertIn("target->session.generation() == generation", execution)
        self.assertLess(execution.index("targeted && !actor"), execution.index("session->request_npc_diary(snapshot, &*target)"))
        self.assertIn("request->generation != generation.value()", execution)

    def test_diary_and_pipvision_state_have_focused_owners(self) -> None:
        session = read("src/client/plugin_session.hpp")
        diary = read("src/client/diary_requests.hpp")
        vision = read("src/client/visual_capture.hpp")
        for moved in ("diary_mutex_", "pending_diary_", "diary_tasks_", "automatic_diaries_", "PendingDiary",
                      "next_automatic_diary_attempt_", "visual_tasks_", "capture_game_window_pixels", "encode_jpeg",
                      "send_visual_capture", "request_diary(", "fetch_diary_status", "nearest_visual_subject"):
            self.assertNotIn(moved.replace("request_diary(", "client_.request_diary("), session)
        for forbidden in ("PluginSession", "RE::", "REL::", "IFalloutRuntime", "speech_.", "actions_.", "rechat_."):
            self.assertNotIn(forbidden, diary)
            self.assertNotIn(forbidden, vision)
        # Cross-feature checkpoint admission and selection stay in the session.
        needed = session.split("bool diary_checkpoint_needed() {", 1)[1].split("bool checkpoint_diary(", 1)[0]
        for gate in ("requests_.responses() != 0", "actions_.active() != 0", "speech_.jobs_active()",
                     "dialogue_.recording()", "!speech_.playback_idle()", "diary_.checkpoint_due()"):
            self.assertIn(gate, needed)
        manual = diary.split("bool request(", 1)[1].split("bool checkpoint_due()", 1)[0]
        self.assertLess(manual.index("SYNTH is still tracking the previous diary request"), manual.index("(select)(*snapshot)"))
        self.assertLess(manual.index("(select)(*snapshot)"), manual.index("network_.try_submit("))
        self.assertIn("tasks::TaskLanes::track_activity(diary_tasks_,", diary)
        self.assertEqual(diary.count("tasks::TaskLanes::track_activity(diary_tasks_,"), 4)
        self.assertLess(session.index("    ActivationTriggers activation_;"), session.index("    DiaryRequests diary_;"))
        self.assertLess(session.index("    DiaryRequests diary_;"), session.index("    VisualCapture vision_;"))
        submit = vision.split("bool submit(", 1)[1].split("private:", 1)[0]
        diary_request = session.split("return diary_.request(", 1)[1].split("});", 1)[0]
        self.assertIn("retained ? dialogue_.selected_target(current, false, retained)", diary_request)
        portrait = session.split("bool submit_visual_capture(", 1)[1].split("});", 1)[0]
        retained = portrait.split("if (retained) {", 1)[1].split("}", 1)[0]
        self.assertIn("if (auto target = dialogue_.selected_target(current, false, retained)) return identity(*target);", retained)
        self.assertIn("return std::nullopt;", retained)
        self.assertIn("std::forward<Pointed>(pointed)(*snapshot)", submit)
        self.assertLess(submit.index("auto frozen = freeze("), submit.index("if (!frozen) return false;"))
        self.assertLess(submit.index("if (!frozen) return false;"), submit.index("network_.try_submit("))
        self.assertIn("tasks::TaskLanes::track_activity(background_portrait ? automatic_tasks_ : visual_tasks_,", submit)
        worker = submit.split("frozen = std::move(*frozen)", 1)[1]
        self.assertLess(worker.index("describe(frozen, cancellation,"), worker.index("react(frozen, *described, cancellation)"))
        freeze, rest = vision.split("std::optional<Frozen> freeze(", 1)[1].split("std::optional<Described> describe(", 1)
        describe, react = rest.split("bool react(", 1)
        self.assertLess(freeze.index("observations_.enrich_selected_actor(snapshot, *subject)"),
                        freeze.index("media_capture::capture_game_window_pixels(read_window"))
        self.assertLess(describe.index("media_capture::encode_jpeg(*frozen.pixels)"), describe.index("client_.upload_media("))
        self.assertIn("line_(line, snapshot, cancellation);", react)

    def test_diary_hotkey_keeps_crosshair_identity_and_blocks_menu_input(self) -> None:
        entry = read("src/flat/plugin_entry.cpp")
        execution = entry.split("if (hotkey_pressed(hotkeys.write_diary)", 1)[1].split(
            "if (hotkey_pressed(hotkeys.synth_control)", 1)[0]
        for guard in ("!menu_mode", "!regular_dialogue_blocked", "!synth::ui::MenuFramework::input_captured()",
                      "session.get() != owner || runtime->generation() != generation",
                      "!snapshot->picked_actor_form_id()", "target->form_id != *snapshot->picked_actor_form_id()"):
            self.assertIn(guard, execution)
        self.assertLess(execution.index("target->form_id !="),
                        execution.index("session->request_npc_diary(snapshot, &*target)"))
        self.assertIn("RuntimeCapturePurpose::dialogue", execution)

    def test_all_native_commands_use_checked_wrapper(self) -> None:
        direct_command = re.compile(r"(?m)^\s*(?:&\s*)?(git|cmake|ctest|xmake)\b")
        for relative in self.scripts:
            with self.subTest(script=relative):
                script = read(relative)
                self.assertIn("function Invoke-NativeCommand", script)
                self.assertIn("$LASTEXITCODE", script)
                self.assertIsNone(direct_command.search(script))

    def test_transfer_requires_paired_native_evidence_and_negotiated_vr_consent(self) -> None:
        session = read("src/client/action_execution.hpp")
        capabilities = read("src/client/context_publication.hpp").split("static std::vector<std::string> capabilities(", 1)[1].split("return result;", 1)[0]
        self.assertNotIn('"action.give_item"', capabilities)
        flat = flat_capability_block(capabilities)
        for action, receipt in (("give_item_to", "transfer_inventory"), ("give_caps_to", "caps_inventory"),
                                ("take_caps_from_player", "player_caps_inventory")):
            self.assertIn(f'"action.{action}"', flat)
            self.assertIn(f'"action.{receipt}"', flat)
            self.assertEqual(capabilities.count(f'"action.{receipt}"'), 1)

        # VR offers all six actions together. Equipment alone never grants an exchange.
        vr = read("src/vr/plugin_entry.cpp")
        self.assertIn("vr_equipment_ready, exchange_receipt.ready() && VrInventory::ready(),", vr)
        self.assertIn('if (variant == core::RuntimeVariant::vr) { result.push_back("runtime.hmd_pose"); '
                      'result.push_back("runtime.controller_pose"); '
                      'if (vr_equipment && result.size() + 3 <= capabilities_max) { vr_equipment_offered = true;',
                      " ".join(capabilities.split()))
        self.assertEqual(capabilities.count("vr_equipment_offered = true;"), 1)
        offer = capabilities.split(
            "if (vr_equipment_offered && vr_exchange && result.size() + 7 <= capabilities_max) {", 1)[1].split("}", 1)[0]
        actions = {"consume", "give_item_to", "give_caps_to", "take_caps_from_player", "take_item_from_player", "open_inventory"}
        tokens = r'"action\.([\w.]+)"'
        self.assertCountEqual(re.findall(tokens, offer), actions | {"vr_exchange.v1"})
        # 1 offer in the VR exchange block + 1 check gating VR barter on it.
        self.assertEqual(capabilities.count('"action.vr_exchange.v1"'), 2)
        for action in actions:
            self.assertEqual(capabilities.count(f'"action.{action}"'), 2)
        client = read("src/client/synth_client.hpp")
        self.assertIn('const bool vr_runtime = framed_init && options_.runtime_variant == "vr" && options_.runtime_version == "1.2.72";', client)
        grant = client.split(
            'const bool vr_exchange = vr_runtime && status->code == "init_vr_exchange_inventory_accepted" &&', 1)[1].split('const bool vr_equipment =', 1)[0]
        self.assertIn("uses_action_inventory_contract() && std::ranges::all_of(", grant)
        self.assertIn("std::ranges::find(options_.capabilities, token) != options_.capabilities.end()", grant)
        self.assertCountEqual(re.findall(tokens, grant), actions | {"vr_exchange.v1", "equip_item", "unequip_item"})
        for feature in ("transfer", "caps", "player_caps", "player_item", "gift_menu"):
            self.assertIn(f"{feature}_negotiated_.store(vr_exchange || {feature}_support,", client)

        self.assertIn("VrApproval::prompt(!choice.label.empty() || pad.edge(VrAction::confirm), "
                      "(choice.label.empty() &&", " ".join(vr.split()))
        self.assertIn("if (reset) dashboard.reset();", vr)
        inventory = read("src/fallout/vr/VrInventory.h")
        self.assertIn("if (decline) { reset = true; cancel();", " ".join(inventory.split()))
        self.assertIn('if (!hold) return {}; reset = true; if (!std::exchange(j.reviewed, true)) '
                      'return "Hold again to approve | " + j.summary; j.approved = true;', " ".join(inventory.split()))
        self.assertEqual(inventory.count("j.approved = true;"), 1)
        finish = inventory.split("static void finished(", 1)[1].split("ticket->success =", 1)[0]
        self.assertIn("if (!ticket || ticket->key != key || !ticket->claimed || ticket->done || "
                      "ticket->receipt != receipt) return;", " ".join(finish.split()))
        self.assertIn("summary, std::move(source), std::move(target)}); if (!preapproved.empty() && preapproved == r.action_id) "
                      "job->shown = job->reviewed = job->approved = true; return waiting();", " ".join(inventory.split()))
        self.assertLess(inventory.index("if (job && !job->approved) return waiting();"),
                        inventory.index('DispatchStaticCall("SYNTHWait", "VrInventoryByFormIds"'))
        self.assertIn("(void)dialogue_.cancel_turn_if_owner(pending.binding.owner.generation().valid() ? pending.binding.owner : cancellation);", session)
        self.assertIn("turn_cancellation_.cancel_if_owner(cancellation)", read("src/client/player_dialogue.hpp"))
        self.assertIn("client_.cancel(pending.binding.context_request_id,pending.binding.generation)", session)
        self.assertLess(session.index("!client_.transfer_ready()"), session.index("prepare_transfer_action(*snapshot"))
        self.assertLess(session.index("!client_.caps_ready()"), session.index("prepare_transfer_action(*snapshot"))
        self.assertLess(session.index("!client_.player_caps_ready()"), session.index("prepare_transfer_action(*snapshot"))
        self.assertIn("if (request_valid) {", session)
        self.assertIn("completion->result->transfer->valid_for(request)", session)
        self.assertIn("prepare_transfer_action(*snapshot,action,cancellation,deadline,client_.vr_exchange_ready())", session)
        self.assertIn("prepare_transfer_inventory(snapshot,action,cancellation,transfer_observation,"
                      "client_.extended_inventory_ready(),client_.vr_exchange_ready())", session)
        self.assertIn("continuation_snapshot=std::move(prepared.snapshot);transfer=std::move(prepared.transfer)", session)
        self.assertIn("route_line_(continuation, continuation_snapshot, cancellation)", session)
        self.assertIn("actions_{{configuration_, client_, network_, dispatcher_, dialogue_, context_, terminal_, cancellation_.token(),", read("src/client/plugin_session.hpp"))
        self.assertIn("pending.binding, std::move(inventory), std::move(transfer)", session)
        native = read("src/fallout/commonlib_actions.hpp")
        transfer = native.split("case runtime::RuntimeActionName::give_item: {", 1)[1].split(
            "case runtime::RuntimeActionName::equip_item:", 1)[0]
        self.assertIn("#if defined(SYNTH_WITH_F4SEVR)", transfer)
        self.assertIn("remove.stackData.push_back(stack.index)", transfer)
        self.assertIn("remove.otherContainer = recipient", transfer)
        self.assertLess(transfer.index("now() >= request.deadline"), transfer.index("actor->RemoveItem(remove)"))
        self.assertIn("actions::transfer_postcondition", transfer)
        currency = native.split("currency_refusal(", 1)[1].split("execute_action(", 1)[0]
        self.assertNotIn("BGSDefaultObjectManager::GetSingleton()", native)
        self.assertIn("REL::ID(4796209)", currency)
        self.assertIn("bytes[0xC83] != 1", currency)
        self.assertIn("bytes + 0x38", currency)
        self.assertIn("currency != &object", currency)
        self.assertIn("const bool taking_caps = request.name == runtime::RuntimeActionName::take_caps", transfer)
        self.assertIn("taking ? actor != player : actor == player", transfer)
        self.assertIn("RuntimeActionName::give_caps || taking", transfer)
        self.assertIn("if (auto refused = currency_refusal(*object)) return std::move(*refused);", transfer)
        self.assertLess(transfer.index("currency_refusal(*object)"), transfer.index("actor->RemoveItem(remove)"))
        self.assertIn("result.transfer->donor", transfer)
        self.assertIn("result.transfer->recipient", transfer)
        self.assertNotIn("AddObjectToContainer(", transfer)

    def test_equipped_transfer_has_one_immediate_owned_unequip_before_remove(self) -> None:
        native = read("src/fallout/commonlib_actions.hpp")
        transfer = native.split("case runtime::RuntimeActionName::give_item: {", 1)[1].split(
            "case runtime::RuntimeActionName::equip_item:", 1)[0]
        unequip = transfer.index("equipment->UnequipObject(")
        verify = transfer.index("actions::transfer_unequip_postcondition(")
        remove = transfer.index("actor->RemoveItem(remove)")
        self.assertLess(unequip, verify)
        self.assertLess(verify, remove)
        self.assertIn("stack.index, false, false, true, true, nullptr", transfer)
        self.assertIn("unequipped->stacks[*refreshed].extra != stack.extra", transfer)
        self.assertIn("candidate->IsEquipped() == item.equipped", transfer)
        self.assertIn("request.name != runtime::RuntimeActionName::give_item", transfer)
        self.assertLess(transfer.index("quest-alias inventory cannot be transferred"), unequip)
        resumed = transfer[verify:remove]
        self.assertIn("before = std::move(unequipped)", resumed)
        self.assertIn("validate_stack()", resumed)
        self.assertIn("return finish(*invalid)", resumed)
        self.assertIn("validate_owner()", transfer[unequip:verify])
        self.assertIn("now() >= request.deadline", transfer[unequip:verify])
        self.assertIn("request.cancellation.is_cancelled()", transfer[unequip:verify])
        self.assertIn("epoch != FlatPickedReference::stamp()", transfer[unequip:verify])
        self.assertIn("return finish(std::move(result))", transfer)
        self.assertIn("const auto finish =", transfer)

    def test_native_inventory_postconditions_recheck_load_boundary(self) -> None:
        native = read("src/fallout/commonlib_actions.hpp")
        transfer = native.split("(void)actor->RemoveItem(remove);", 1)[1].split("return result;", 1)[0]
        equipment = native.split("bool accepted{};", 1)[1].split("return finish(std::move(result));", 1)[0]
        for body, reader in ((transfer, "actor"), (transfer, "recipient"), (equipment, "actor")):
            with self.subTest(reader=reader, equipment=body is equipment):
                self.assertRegex(body, r"epoch == FlatPickedReference::stamp\(\) && !menu_mode_active\(\)\s*"
                                      r"\? equipment_inventory\(\*" + reader + r", \*object\) : std::nullopt")
        self.assertIn("if (epoch == FlatPickedReference::stamp() && !menu_mode_active() &&", transfer)
        self.assertIn("const bool confirmed = epoch == FlatPickedReference::stamp() && !menu_mode_active() &&", equipment)
        self.assertEqual(native.count("if (!request.cancellation.is_cancelled() && epoch == FlatPickedReference::stamp() && !menu_mode_active())"), 2)

    def test_pickup_package_preparation_stays_flat_and_uninstalled(self) -> None:
        package = read("src/fallout/flat/flat_pickup_package.hpp")
        self.assertIn("#if defined(SYNTH_WITH_F4SEVR)", package)
        self.assertIn("runtime.assert_game_thread()", package)
        self.assertIn("REL::Version{1, 11, 240, 0}", package)
        for binding in (2211661, 2211916, 4480239, 2211917, 2211735):
            self.assertIn(f"REL::ID({binding})", package)
        self.assertIn("auto* created = create(6)", package)
        self.assertIn("initialize(package.get(), nullptr)", package)
        self.assertIn("(void)package.release()", package)
        self.assertLess(package.index("if (package->packLoc == nullptr)"),
                        package.index("location + 0x18"))
        for actor_call in ("PutCreatedPackage(", "SetRunOncePackage(", "PickupObject(", "PickUpObject("):
            self.assertNotIn(actor_call, package)
        self.assertNotIn("flat_pickup_package.hpp", read("src/vr/plugin_entry.cpp"))

    def test_pickup_inspection_stays_read_only_and_flat(self) -> None:
        inspection = read("src/fallout/flat/flat_pickup_inspection.hpp")
        self.assertIn("#if defined(SYNTH_WITH_F4SEVR)", inspection)
        self.assertIn("runtime.assert_game_thread()", inspection)
        self.assertIn("REL::Version{1,11,240,0}", inspection)
        self.assertIn("epoch != FlatPickedReference::stamp()", inspection)
        self.assertIn("actions::pickup_reference_matches(request.item, current)", inspection)
        self.assertIn("point(actor->GetPosition())", inspection)
        self.assertIn("distance <= 128.0", inspection)
        self.assertIn("inventory_metadata(*base, reference->extraList", inspection)
        self.assertIn("RE::VTABLE::ExtraAmmo[0]", inspection)
        self.assertIn("struct PickupInspection final", inspection)
        self.assertIn("std::optional<core::InventoryItemSnapshot> ammunition", inspection)
        self.assertIn("metadata->instance ? metadata->instance.get() : &weapon->weaponData", inspection)
        self.assertIn("RE::VTABLE::TESObjectWEAP__InstanceData[0]", inspection)
        self.assertIn("RE::VTABLE::TESObjectWEAP__Data[0]", inspection)
        self.assertIn("ammo->GetFormID(), origin_plugin(*ammo), ammo_metadata->name", inspection)
        self.assertIn("std::move(ammunition)", inspection)
        self.assertIn('if (!middle_high) return {Inspection::unavailable}', inspection)
        self.assertIn("middle_high->currentFurniture || middle_high->occupiedFurniture || middle_high->reservationSlot >= 0", inspection)
        self.assertIn("std::optional<std::vector<core::InventoryItemSnapshot>> inventory", inspection)
        self.assertIn("inventory_snapshot(*actor, std::min(request.deadline, started + std::chrono::milliseconds{2}))", inspection)
        self.assertIn('if (captured.second != "complete") return {Inspection::unavailable}', inspection)
        self.assertIn("count_vtable.address(), ammo_vtable.address()", inspection)
        self.assertIn("if (!metadata->reference_loaded_ammo)", inspection)
        self.assertIn("static_cast<std::uint64_t>(*metadata->reference_loaded_ammo) * metadata->reference_count > 2147483647U", inspection)
        self.assertIn("request.actor.playthrough_id != playthrough_id()", inspection)
        self.assertIn("manager->currentPlayerID == 0", inspection)
        for mutation in ("PickupObject(", "PickUpObject(", "PutCreatedPackage(", "SetRunOncePackage(", "RemoveItem(", "GetHandle("):
            self.assertNotIn(mutation, inspection)
        self.assertNotIn("flat_pickup_inspection.hpp", read("src/vr/plugin_entry.cpp"))

    def test_full_suite_runs_before_plugin_entry_gate(self) -> None:
        flat = read("scripts/build-flat.ps1")
        for suite in EXPECTED_SUITES:
            with self.subTest(script="flat", suite=suite):
                target = f"synth-{suite}-tests"
                self.assertIn(target, flat)
                self.assertLess(flat.index(target), flat.index("$Entry ="))
        self.assertIn("synth-protocol-native-tests", flat)
        self.assertIn("foreach ($TestSuite in $TestSuites)", flat)
        self.assertLess(
            flat.index("@('run', $TestSuite)"),
            flat.index("$Entry ="),
        )

        vr = read("scripts/build-vr.ps1")
        self.assertLess(
            vr.index("@('--build', $BuildDirectory, '--config', $Configuration)"),
            vr.index("$Entry ="),
        )
        self.assertLess(vr.index("-FilePath ctest"), vr.index("$Entry ="))

    def test_vr_script_passes_vcpkg_toolchain(self) -> None:
        vr = read("scripts/build-vr.ps1")
        self.assertIn("VCPKG_ROOT", vr)
        self.assertIn("scripts\\buildsystems\\vcpkg.cmake", vr)
        self.assertIn("-DCMAKE_TOOLCHAIN_FILE=", vr)
        # The VR package ships no spdlog.dll/fmt.dll, so they must link statically.
        self.assertEqual(vr.count("'-DVCPKG_TARGET_TRIPLET=x64-windows-static-md'"), 2)
        self.assertNotIn("'-DVCPKG_TARGET_TRIPLET=x64-windows'", vr)

    def test_vr_ctest_runs_after_vr_target_build(self) -> None:
        vr = read("scripts/build-vr.ps1")
        final_configure = vr.rindex("-DSYNTH_BUILD_VR=ON")
        final_build = vr.rindex("'--target', 'SYNTHVR'")
        final_ctest = vr.rindex("-FilePath ctest")
        self.assertLess(final_configure, final_build)
        self.assertLess(final_build, final_ctest)


class WaitPackageGates(unittest.TestCase):
    def test_native_menu_pause_is_owned_and_released_before_capture(self):
        adapter = read('src/fallout/flat/flat_menu_pause.hpp')
        host = read('src/flat/plugin_entry.cpp')
        self.assertIn('UI_MENU_FLAGS::kPausesGame', adapter)
        self.assertIn('UI_MESSAGE_TYPE::kForceHide', adapter)
        self.assertNotIn('freezeTime', adapter)
        self.assertNotIn('menuMode =', adapter)
        start = host.index('void pump_runtime_impl(bool& dub_checked)')
        pump = host[start:host.index('void pump_runtime() noexcept', start)]
        self.assertLess(pump.index('FlatMenuPause::sync'), pump.index('world_ready_for_capture'))
        self.assertIn('menu_mode ? std::nullopt : synth::ui::Chatbox::take_submission()', pump)
        self.assertIn('caption ? caption->facing', pump)

    def test_wait_requires_owned_alias_package_and_physical_completion(self):
        adapter=read('src/fallout/flat/flat_wait_package.hpp')
        script=read('papyrus/Source/SYNTHWait.psc')
        for forbidden in ('PutCreatedPackage','SetPlayerTeammate','ProcessLists::GetSingleton()'):
            self.assertNotIn(forbidden,adapter)
        self.assertIn('return pending(releasing?',adapter)
        self.assertIn('same_wait_request(command->second.request,request)',adapter)
        self.assertIn('value.package_owned=value.owned_package!=0&&value.owned_package==lease.package',adapter)
        self.assertIn('const auto active=active_package_id(actor)',adapter)
        self.assertIn('lease.settling&&lease.position_guard.anchored()&&',adapter)
        self.assertIn('lease.settle_clock.observe(state,now,runtime::WaitPhysicalProof::kHoldEscapeRadius)',adapter)
        self.assertIn('lease.position_guard.interrupted(state,now)',adapter)
        self.assertIn('lease.position_guard.observe_active_package(state,owner_current,now)',adapter)
        self.assertIn('lease.position_guard.pause(now-*paused_at_)',adapter)
        self.assertNotIn('!state.actor_available||!state.same_cell||!std::isfinite(state.distance)||state.distance>64',adapter)
        self.assertIn('result.wait->confirms_success(request)',adapter)
        self.assertIn('state.released()',adapter)
        self.assertIn('lease.hold_clock.expired(now)',adapter)
        self.assertIn('lease.hold_clock.pause(now-*paused_at_)',adapter)
        self.assertIn('holder.package == old',adapter)
        self.assertIn('if (owned) actor.currentProcess->SetRunOncePackage(nullptr, &actor)',adapter)
        hold=script.split('Bool Function HoldActor(',1)[1].split('EndFunction',1)[0]
        self.assertIn('Return False',hold)
        self.assertNotIn('SetRestrained',hold)
        self.assertNotIn('SetRestrained(True)',script)
        for method in ('Apply','ReleaseByFormIds','RefreshByFormIds'):
            function=script.split('Function '+method+'(',1)[1].split('EndFunction',1)[0]
            self.assertNotIn('SetRestrained',function)
            self.assertNotIn('ReleaseRestraint(',function)
        self.assertEqual(script.count('ReleaseRestraint(ticket, restraintOwner)'),1)
        # Only the separate meeting and editor travel entry points can teleport. No wait helper can call them.
        for name, moves in (('MeetArriveByFormIds', ['subject.MoveTo(spot']),
                            ('TravelByFormIds', ['player.MoveTo(subject', 'subject.MoveTo(spot', 'subject.MoveTo(player', 'subject.MoveTo(spot'])):
            self.assertNotIn(name.lower(), adapter.lower())
            self.assertEqual(len(re.findall(rf'(?i)\b{name}\s*\(', script)), 1)
            body = script.split('Function ' + name + '(', 1)[1].split('EndFunction', 1)[0]
            self.assertEqual(re.findall(r'(?i)\w+\s*\.\s*MoveTo\s*\(\w+', body), moves)
        self.assertEqual(len(re.findall(r'(?i)\.\s*MoveTo', script)), 5)
        for forbidden in ('anchor.MoveTo','SetPlayerTeammate','SetFactionRank'):
            self.assertNotIn(forbidden,script)

    def test_wait_dispatch_is_scalar_and_release_preserves_original_identity(self):
        adapter=read('src/fallout/flat/flat_wait_package.hpp')
        dispatch=adapter.split('bool queued{};',1)[1].split('NativeFaultRecorder::phase',1)[0]
        for method in ('ResetByFormId','ApplyByFormIds','RefreshByFormIds','ReleaseByFormIds'):
            self.assertIn('"'+method+'",callback,ticket',dispatch)
        self.assertIn('std::bit_cast<std::int32_t>(lease.form)',adapter)
        for borrowed in ('actor.get()', 'callback,ticket,owner)', 'owner,actor', 'anchor,cell'):
            self.assertNotIn(borrowed,dispatch)
        script=read('papyrus/Source/SYNTHWait.psc')
        for method in ('ApplyByFormIds','ResetByFormId','ReleaseByFormIds'):
            function=script.split('Function '+method+'(',1)[1].split('EndFunction',1)[0]
            signature=function.split(') Global',1)[0]
            for borrowed in ('Quest ','Actor ','ObjectReference ','Cell '):
                self.assertNotIn(borrowed,signature)
            self.assertLess(function.index('If Current(ticket)'),function.index('Game.GetForm'))
        release=script.split('Function ReleaseByFormIds(',1)[1].split('EndFunction',1)[0]
        self.assertIn('previous.GetFormID() == subjectId',release)
        self.assertIn('legacyOwner.GetReference() == None',release)
        self.assertIn('target.GetReference() == None && legacyOwner.GetReference() == None',release)
        self.assertIn('Function Reset(String ticket, Quest owner) Global',script)
        self.assertIn('Function Apply(String ticket, Int slot, Quest owner, Actor subject, ObjectReference anchor, Cell startCell,',script)

    def test_wait_vm_timeout_cannot_release_or_reuse_an_undrained_stack(self):
        source=read('src/fallout/flat/flat_wait_package.hpp')
        timeout=source.split('std::optional<Job> completed;bool draining{},warn{};',1)[1].split('if(completed)',1)[0]
        self.assertIn('if(!job_->receipt.done())',timeout)
        self.assertIn('job_->receipt.revoke_install()',timeout)
        self.assertIn('else {completed=std::move(job_);job_.reset();}',timeout)
        self.assertIn('if(draining)',timeout)
        self.assertIn('return;',timeout)
        callback=source.split('static void finished(',1)[1].split('static void observed(',1)[0]
        self.assertIn('job_->ticket==ticket',callback)
        self.assertIn('else recovery_requested_=true',callback)
        self.assertNotIn('job_.reset()',callback)
        self.assertIn('static void cancel_all()',source)
        self.assertIn('static void note_menu_pause(',source)

    def test_stale_wait_stack_cannot_clear_restraint_without_a_current_receipt(self):
        script=read('papyrus/Source/SYNTHWait.psc')
        hold=script.split('Bool Function HoldActor(',1)[1].split('EndFunction',1)[0]
        for branch in hold.split('If !Current(ticket)\n')[1:]:
            self.assertNotIn('SetRestrained(False)',branch.split('EndIf',1)[0],
                'Known blocking race: a restored/cancelled stack can clear newer or foreign restraint')
        legacy=script.split('Bool Function ReleaseRestraint(',1)[1].split('EndFunction',1)[0]
        before=legacy.split('previous.SetRestrained(False)',1)[0]
        self.assertIn('If !Current(ticket) || restraintOwner.GetReference() != previous',before)
        self.assertEqual(script.count('SetRestrained(False)'),1)

    def test_wait_reset_is_native_verified_before_admission(self):
        source=read('src/fallout/flat/flat_wait_package.hpp')
        inventory=source.split('static std::optional<AliasInventory> alias_inventory()',1)[1].split('static void request_recovery(',1)[0]
        self.assertIn('const TryReadLock lock{owner->aliasAccessLock}',inventory)
        self.assertIn('owner->aliasedHandles.size()>512',inventory)
        self.assertIn('references.size()>1',inventory)
        self.assertNotIn('GetAliasedRef',inventory)
        reset=source.split('if(completed->reset)',1)[1].split('} else {',1)[0]
        self.assertIn('initialized_=false;reset_verifying_=ok',reset)
        self.assertNotIn('initialized_=ok',source)
        self.assertIn('reset_clock_.observe(state,now)',source)
        self.assertIn('remember_recovery_actors(*inventory)',source)
        self.assertIn('if(owned&&*owned!=0){request_recovery(actor);return {};}',source)
        self.assertIn('if(!*aliases){request_recovery();return {};}',source)
        self.assertIn('reset&&reset_refresh_actor_!=0',source)
        self.assertIn('Unexpected saved Wait alias requires recovery',source)

    def test_manual_chat_captures_identity_before_pause_and_revalidates_on_send(self):
        for lane in ('flat', 'vr'):
            source = read(f'src/{lane}/plugin_entry.cpp')
            for method in ('refresh_dynamic_profiles', 'checkpoint_diary', 'submit_visual_capture'):
                self.assertNotIn(f'session->{method}(runtime->capture_', source)
                call = source.index(f'session->{method}(std::move(snapshot)')
                capture = source.rindex('auto snapshot = runtime->capture_snapshot(now);', 0, call)
                self.assertIn('const auto generation = runtime->generation();', source[capture-120:capture])
                # Flat PipVision also drops its HUD-hidden capture and requires the owning desktop input (#72, #163).
                guard = 'if (session.get() != owner || runtime->generation() != generation'
                if lane == 'flat' and method == 'submit_visual_capture':
                    guard += ' || !desktop_input.current()) { drop_pip_vision_capture(); return; }'
                else:
                    guard += ') return;'
                self.assertIn(guard, ' '.join(source[capture:call].split()))
        host = read('src/flat/plugin_entry.cpp')
        hotkey = host.split('hotkey_pressed(hotkeys.talk_to_npc)', 1)[1].split('hotkey_pressed(hotkeys.synth_control)', 1)[0]
        self.assertLess(hotkey.index('prepare_chat_target(snapshot)'), hotkey.index('Chatbox::request_open'))
        # The flat menu (#138) shares the nearby list, so the chatbox receives it by move.
        self.assertIn('auto nearby = target && !untargeted ? session->prepare_chat_targets(snapshot)', hotkey)
        self.assertIn('Chatbox::request_open(*target, std::move(nearby))', hotkey)
        self.assertIn('target.manual_chat', host)
        self.assertIn('target.manual_chat ? session->submit_text(snapshot, std::move(submission->text), &target, chat_composing)',
                      ' '.join(host.split()))
        self.assertIn('capture_actor_snapshot(now,target.form_id)', host)
        session = read('src/client/plugin_session.hpp')
        self.assertNotIn('std::optional<context::TargetContext> selected_target(', session)
        dialogue = read('src/client/player_dialogue.hpp')
        # Normal manual speech retains its listener. Commands use the separate pointed selector below.
        admission = dialogue.split('std::optional<TextTurn> admit_text(', 1)[1].split('void watch_autochat(', 1)[0]
        self.assertIn('const bool automatic = !everyone && retained && retained->automatic;', admission)
        self.assertIn('conversation_target(snapshot, controls, everyone || automatic ? nullptr : retained, &nearby, automatic)', admission)
        talk = dialogue.split('std::optional<context::TargetContext> conversation_target(', 1)[1]
        bound = talk.split('if (retained) {', 1)[1].split('if (everyone) {', 1)[0]
        for guard in ('retained->session.is_cancelled()', 'retained->session.generation() != snapshot.generation()',
                      '!retained->matches(actor)', '!direct_eligible(actor)', 'if (distance > range) return {};'):
            self.assertIn(guard, bound)
        self.assertRegex(bound, r'return \{\};\s*(?://[^\n]*)?\s*\}\s*$')
        selection = dialogue.split('std::optional<context::TargetContext> selected_target(', 1)[1]
        retained = selection.split('if (retained) {', 1)[1].split('if (snapshot.variant()', 1)[0]
        for guard in ('retained->session.is_cancelled()', 'retained->session.generation() != snapshot.generation()',
                      'snapshot.generation() != session_.generation()', 'retained->matches(actor)', 'eligible(actor)', 'maximum_distance'):
            self.assertIn(guard, retained)
        self.assertIn('return {}; // Never silently retarget', retained)
        self.assertIn('bool request_npc_diary(Snapshot snapshot, const integration::PromptTarget* retained = nullptr)', session)

    def test_chat_dispatch_and_control_retirement_have_one_owner(self):
        menu = read('src/ui/menu_framework_ui.hpp')
        self.assertNotIn('on_chatbox_hotkey', menu)
        self.assertIn('Register(binding.framework_id, 0, detail::on_hotkey)', menu)
        host = read('src/flat/plugin_entry.cpp')
        hotkey = host.split('hotkey_pressed(hotkeys.talk_to_npc)', 1)[1].split('hotkey_pressed(hotkeys.synth_control)', 1)[0]
        self.assertLess(hotkey.index('MenuFramework::available()'), hotkey.index('clipboard_text('))
        retirement = host.split('void retire_session(', 1)[1].split('void invalidate_sessions(', 1)[0]
        for reset in ('control_target.reset()', 'deferred_control_action.reset()', 'control_status_revision = 0'):
            self.assertIn(reset, retirement)

    def test_menu_pause_keeps_behavior_without_player_notifications(self):
        session = read('src/client/plugin_session.hpp')
        method = session[session.index('void set_runtime_paused(bool paused)'):session.index('bool runtime_paused() const')]
        self.assertNotIn('push_notification', method)
        self.assertIn('speech_.set_paused', method)
        self.assertIn('cancel_voice_capture()', method)
        cancel = session.split('void cancel_voice_capture() {', 1)[1].split('}', 1)[0]
        for step in ('private_voice_state_.reset()', 'set_open_mic_duck(false)', 'dialogue_.cancel_voice_capture()'):
            self.assertIn(step, cancel)
        cancellation = read('src/client/player_dialogue.hpp').split('void cancel_voice_capture()', 1)[1].split('void bind_voice_target(', 1)[0]
        for operation in ('microphone_.cancel()', 'open_mic_voice_detected_ = false',
                          'voice_target_.reset()', 'external_owner_.end("")'):
            self.assertIn(operation, cancellation)

    def test_conversation_holds_in_place_via_wait_package_without_explicit_wait_command(self):
        package = read('src/fallout/flat/flat_wait_package.hpp')
        speech = package.split('static void update_conversation(', 1)[1].split('static runtime::RuntimeActionResult apply(', 1)[0]
        self.assertNotIn('RuntimeActionName::wait_here', speech)
        self.assertNotIn('apply(*actor', speech)
        self.assertIn('slot->conversational=true', speech)
        self.assertIn('capture_conversation_hold(', speech)
        self.assertIn('close_conversational(', speech)
        self.assertIn('SYNTH conversation hold: begin', speech)
        self.assertIn('SYNTH conversation hold: release', package)
        # Wire invariant: conversation_held only reports true when legacy restrained, and wait_observation
        # does not misclassify an active conversational Wait hold as an untracked explicit Wait.
        held_fn = package.split('static bool conversation_held(', 1)[1].split('static void update_conversation(', 1)[0]
        self.assertIn('state.held(runtime::WaitPhysicalProof::kHoldEscapeRadius)&&state.restrained', held_fn)
        obs_fn = package.split('static std::optional<bool> wait_observation(', 1)[1].split('static bool conversation_actions_ready(', 1)[0]
        self.assertIn('lease.conversational', obs_fn)
        cleanup=package.split('static void close(',1)[1].split('static void complete_command(',1)[0]
        self.assertIn('lease.waiting=false', cleanup)
        self.assertIn('job_->receipt.revoke_install()', cleanup)

    def test_conversation_fallback_does_not_change_command_targeting(self):
        session = read('src/client/plugin_session.hpp')
        dialogue = read('src/client/player_dialogue.hpp')
        self.assertNotIn('conversation_target(', session)
        prepare_wrapper = dialogue.split('std::optional<integration::PromptTarget> prepare_chat_target(', 1)[1].split('prepare_chat_targets(', 1)[0]
        self.assertIn('prepare_actor_chat_target(', prepare_wrapper)
        prepare = dialogue.split('std::optional<integration::PromptTarget> prepare_actor_chat_target(', 1)[1].split('carried_object_npc_target(', 1)[0]
        self.assertIn('conversation_target(*snapshot, controls', prepare)
        voice = dialogue.split('std::optional<VoiceTurn> end_voice_capture(', 1)[1].split('pump_open_microphone(', 1)[0]
        self.assertIn('conversation_target(*snapshot, controls, &*retained,', voice)
        conversation = dialogue.split('std::optional<context::TargetContext> conversation_target(', 1)[1].split(
            'const config::Config& configuration_;', 1)[0]
        for guard in ('conversation_area_available()', 'retained->matches(actor)',
                      'retained->session.is_cancelled()', 'player_speech_audible', 'distance > range'):
            self.assertIn(guard, conversation)
        command = dialogue.split('std::optional<context::TargetContext> selected_target(', 1)[1].split(
            'std::optional<context::TargetContext> pointed_subject(', 1)[0]
        self.assertIn('selected.target || !automatic', command)
        self.assertIn('retained->conversation_mode', dialogue)


class ConversationApproachGates(unittest.TestCase):
    def test_owned_cleanup_pumps_without_a_network_session_after_world_dwell(self):
        source=read('src/flat/plugin_entry.cpp')
        retirement=source[source.index('void retire_session('):source.index('void invalidate_sessions(')]
        self.assertLess(retirement.index('FlatConversationApproach::update({},false)'),retirement.index('if (!session)'))
        pump=source[source.index('void pump_runtime_impl(bool& dub_checked)'):source.index('void pump_runtime() noexcept',source.index('void pump_runtime_impl(bool& dub_checked)'))]
        cleanup=pump.index('FlatConversationApproach::tick(now)')
        self.assertEqual(1,pump.count('FlatConversationApproach::tick(now)'))
        self.assertLess(pump.index('world_ready_for_capture()'),cleanup)
        self.assertLess(pump.index('if (!session && menu_mode)'),cleanup)
        self.assertLess(cleanup,pump.index('adopt_session_result(now)'))
        self.assertIn('!session || !session->connection_ready() || session->halting()',pump[:cleanup])

    def test_approach_is_player_input_only_and_actions_revoke_before_queueing(self):
        source=read('src/client/plugin_session.hpp')
        requests=read('src/client/dialogue_requests.hpp')
        self.assertEqual(2,requests.count('hold_conversation_actor(target,cancellation,controls.mode)'))
        self.assertIn('conversation_approach_mode(mode)',requests)
        self.assertNotIn('hold_conversation_actor',source)
        # Check each dispatch site independently so one callback cannot satisfy the other's guard.
        sections = source.split('// Continuations retain the same rollback owner', 1)[0].split(
            'const auto* action = std::get_if<protocol_native::Action>')
        self.assertEqual(len(sections), 3)
        for body, token in zip(sections[1:], ('token', 'cancellation')):
            self.assertEqual(body.count('actions_.enqueue('), 1)
            self.assertLess(body.index(f'conversation_holds_.suspend({token})'), body.index('actions_.enqueue('))
        self.assertIn('actions_.enqueue(*action, snapshot, response_binding(line, cancellation, owner), '
                      'early ? line.request_id : std::string{}, '
                      'prefetch ? prefetch->action_received() : line.action_received.value_or(tasks::TaskLanes::Clock::now()));',
                      " ".join(sections[2].split()))
        # The queue lock never spans the social release's native call; dispatch requires the same front.
        pump=source[source.index('void pump(std::uint64_t generation'):source.index('// Return copied presentation ownership')]
        self.assertNotIn('drain_social_action(',pump)
        self.assertIn('if (actions_.pump(runtime) != ActionExecution::Pump::idle) return;',pump)
        queue=read('src/client/action_execution.hpp')
        queue=queue[queue.index('Pump pump(runtime::IFalloutRuntime& runtime, bool early = false) {'):queue.index('private:')]
        self.assertIn('auto& queue = early ? early_actions_ : pending_actions_;', queue)
        self.assertEqual(2,queue.count('std::scoped_lock lock{action_mutex_};'))
        locks=[index for index in range(len(queue)) if queue.startswith('std::scoped_lock lock{action_mutex_};',index)]
        # Both locks belong to inner scopes. Social release must run in the outer function scope.
        for position, depth in ((locks[0], 2), (queue.index('release_social_(*actor, runtime)'), 1), (locks[1], 2)):
            self.assertEqual(queue[:position].count('{') - queue[:position].count('}'), depth)
        self.assertLess(locks[0], queue.index('front = queue.front().serial;'))
        self.assertLess(queue.index('front = queue.front().serial;'), queue.index('release_social_(*actor, runtime)'))
        self.assertLess(queue.index('release_social_(*actor, runtime)'), queue.index('runtime.conversation_actions_ready()'))
        self.assertLess(queue.index('runtime.conversation_actions_ready()'),locks[1])
        self.assertLess(locks[1],queue.index('queue.front().serial != *front) return Pump::blocked;'))
        self.assertLess(queue.index('queue.front().serial != *front'),queue.index('queue.pop_front()'))
        modes=read('src/client/conversation_holds.hpp')
        self.assertIn('entry.hold.approach_player = entry.hold.approach_player || approach_player',modes)
        # CHIM 4 ConversationManners parity: routine conversation modes & chat/PTT holds stay in place
        # (never setting approach_player=true for 0xB10 follow), with 45s reply hold, 10s post-speech release,
        # and 1024u walk-away release.
        mode_fn=modes.split('conversation_approach_mode(',1)[1].split('}',1)[0]
        self.assertIn('return false;',mode_fn)
        self.assertIn('REPLY_HOLD = std::chrono::seconds{45}',modes)
        self.assertIn('POST_SPEECH_RELEASE = std::chrono::seconds{10}',modes)
        self.assertIn('WALK_AWAY_DISTANCE = 1024.0',modes)
        chat_fn=modes.split('void hold_for_chat(',1)[1].split('void hold_for_ptt(',1)[0]
        ptt_fn=modes.split('void hold_for_ptt(',1)[1].split('void on_chat_closed(',1)[0]
        self.assertNotIn('approach_player = true',chat_fn)
        self.assertNotIn('approach_player = true',ptt_fn)

    def test_vm_timeout_does_not_drop_undrained_alias_ownership(self):
        source=read('src/fallout/flat/flat_conversation_approach.hpp')
        timeout=source[source.index('bool draining{}, report_timeout{}'):source.index('if (completed) {')]
        self.assertIn('if (!job_->receipt.done())',timeout)
        self.assertIn('job_->receipt.revoke_install()',timeout)
        self.assertIn('else {completed=std::move(job_);job_.reset();}',timeout)
        self.assertIn('if (draining)',timeout)
        self.assertIn('return; // No alias release or reuse',timeout)

    def test_unknown_saved_completion_requests_recovery_without_replacing_a_live_owner(self):
        source=read('src/fallout/flat/flat_conversation_approach.hpp')
        callback=source[source.index('static void finished('):source.index('static void observed(')]
        self.assertIn('job_->ticket==ticket',callback)
        self.assertIn('else recovery_requested_=true',callback)
        self.assertNotIn('job_.reset()',callback)
        recovery=source[source.index('if (recovery_requested_) {'):source.index('// EvaluatePackage may finish')]
        self.assertIn('if (job_ && !job_->receipt.done())',recovery)
        self.assertIn('job_->receipt.revoke_install()',recovery)
        self.assertIn('controller_.reset();initialized_=false',recovery)
        self.assertIn('if (recovery_requested_) return;',source)


class ReadableNoteGates(unittest.TestCase):
    def test_flat_only_capture_reaches_session_and_command_precedes_speech_routing(self):
        capabilities = read("src/client/context_publication.hpp").split("static std::vector<std::string> capabilities(", 1)[1].split("return result;", 1)[0]
        flat = capabilities.split("if (variant == core::RuntimeVariant::flat) {", 1)[1].split("if (variant == core::RuntimeVariant::vr)", 1)[0]
        for capability in ('"note.read.v1"', '"note.share.v1"'):
            self.assertIn(capability, flat)
            self.assertEqual(capabilities.count(capability), 1)
        self.assertNotIn("ReadableNotes", read("src/vr/plugin_entry.cpp"))
        host = read("src/flat/plugin_entry.cpp")
        self.assertNotIn("(void)synth::adapters::FlatReadableNotes::pump(", host)
        self.assertIn("pending_note_reads.push(std::move(*note_read));", host)
        self.assertIn("return session->observe_note_read(std::move(read));", host)
        self.assertLess(host.index("pending_note_reads.push("), host.index("if (!session && menu_mode) {"))
        # Capture runs while the world is ready, ahead of the startup dwell; dwell frames keep copied reads.
        pump = host.split("void pump_runtime_impl(bool& dub_checked) {", 1)[1].split('trace_pump_phase("dispatcher drain");', 1)[0]
        self.assertLess(pump.index("if (world_ready) {"), pump.index("pending_note_reads.push("))
        self.assertLess(pump.index("pending_note_reads.push("), pump.index("if (now < runtime_ready_after || !world_ready) {"))
        self.assertNotIn("pending_note_reads.clear()", host)
        # Observed dialogue and readable notes stay separate positional flags through host and session construction.
        self.assertIn("FlatVanillaDialogue::supported(), synth::adapters::FlatReadingEvents::available(), "
                      "runtime && runtime->location_catalog_available(), synth::adapters::FlatWorldEvents::available(), "
                      "synth::adapters::FlatReadableNotes::available(), runtime && runtime->orders_ready());", " ".join(host.split()))
        self.assertIn("request->observed_dialogue_available, orders, request->reading_events_available, "
                      "request->location_catalog_available, request->world_events_available, request->readable_notes_available, "
                      "request->vr_equipment, request->vr_exchange, request->vr_wait, request->vr_npc_actions, request->vr_combat_awareness);",
                      " ".join(read("src/client/plugin_session_host.hpp").split()))
        submit = read("src/client/plugin_session.hpp").split("[[nodiscard]] bool submit_text(Snapshot snapshot", 1)[1].split("// One-shot integrations", 1)[0]
        # Invented /slash chat parsers must stay removed; UI calls share_recent_note(), hypnosis_apply(), etc. directly.
        self.assertNotIn("ReadableNotes::parse(", submit)
        self.assertNotIn("PrivateNarrator::parse(", submit)
        self.assertNotIn("HypnosisCommand::parse(", submit)
        self.assertNotIn("ObjectNpcs::parse(", submit)
        self.assertNotIn("NamedPlaceCommand::parse(", submit)
        self.assertIn("dialogue_.admit_text(", submit)
        session = read("src/client/plugin_session.hpp")
        self.assertIn("bool share_recent_note(", session)
        self.assertIn("return dialogue_.selected_target(snapshot, false, &target).has_value();", session.split("ReadableNotes notes_{", 1)[1].split("}}};", 1)[0])
        self.assertIn("ReadableNotes::Recipient{std::move(actor), *retained, current_controls()()}", session)
        # A hard halt keeps the generation: a retiring session that saw any read taints its replacement.
        retire = host.split("void retire_session(bool discard_speech = false) noexcept {", 1)[1].split("void invalidate_sessions(", 1)[0]
        self.assertLess(retire.index("pending_note_reads.retire(session->unconfirmed_note_read());"), retire.index("session_host->retire(std::move(session));"))
        self.assertLess(retire.index("if (!session)"), retire.index("pending_note_reads.retire("))
        self.assertIn("return session->inherit_unconfirmed_note_read(generation);", host)


class PrismaControlMenuGates(unittest.TestCase):
    def test_synth_control_prefers_prismaui_with_framework_fallback(self) -> None:
        header = read("src/fallout/flat/flat_menu.hpp")
        prisma_on, prisma_off = header.split("#if defined(SYNTH_PRISMA_F4)", 1)[1].split("#else", 1)
        self.assertIn("bool available() noexcept;", prisma_on)
        self.assertIn("bool targeted() noexcept;", prisma_on)
        self.assertIn("inline bool available() noexcept { return false; }", prisma_off)
        self.assertIn("inline bool targeted() noexcept { return false; }", prisma_off)

        impl = read("src/fallout/flat/flat_menu.cpp")
        self.assertEqual(impl.count("bool available() noexcept {"), 1)
        self.assertIn("bool targeted() noexcept { return recipient && recipient->form_id != 0; }", impl)

        host = read("src/flat/plugin_entry.cpp")
        pump_call = host.split("flat_menu::pump(*session, menu_generation,", 1)[1].split("// Form zero", 1)[0]
        self.assertIn("flat_confirmation_view::active()", pump_call)
        self.assertNotIn("(everyone_audience && flat_menu::targeted())", pump_call)

        control_block = host.split("const auto open_synth_control = [&](bool open_master, std::uint32_t hinted_actor) {", 1)[1].split(
            "// In-game chat panel (P48):", 1)[0]
        prisma_branch, fallback_branch = control_block.split("if (flat_menu::available()) {", 1)[1].split(
            "\n            } else {\n", 1)
        self.assertIn("flat_menu::captures_input()", prisma_branch)
        self.assertIn("if (!session->connection_ready())", prisma_branch)
        self.assertIn("flat_menu::open(*snapshot, *target, nearby,", prisma_branch)
        self.assertIn("flat_menu::open_untargeted(*snapshot, *menu_session)", prisma_branch)
        self.assertNotIn("ControlMenu::request_open", prisma_branch)
        self.assertIn("ControlMenu::request_open(", fallback_branch)

        vr_host = read("src/vr/plugin_entry.cpp")
        self.assertNotIn("flat_menu", vr_host)
        self.assertNotIn("PrismaUI", vr_host)

        readme = read("packaging/README-flat.txt")
        self.assertNotIn("SYNTHControl    SYNTH Control menu; requires F4SE Menu Framework", readme)
        self.assertIn("PrismaUI", readme.split("  SYNTHControl", 1)[1].splitlines()[0])
        catalog = read("src/ui/settings_catalog.hpp")
        synth_ctrl_help = catalog.split('{"SYNTH Control",', 1)[1].split('"SYNTHControl"', 1)[0]
        self.assertIn("PrismaUI", synth_ctrl_help)
        self.assertIn("F4SE Menu Framework", synth_ctrl_help)
        self.assertNotIn("requires F4SE Menu Framework", catalog)
        ini = read("Data/F4SE/Plugins/SYNTH.ini")
        self.assertIn("PrismaUI", ini.split("[Hotkeys]", 1)[0].splitlines()[-2])
        cfg_js = read("Data/PrismaUI/views/SYNTH/config_manager.js")
        self.assertIn("PrismaUI", cfg_js.split("Hotkeys.SYNTHControl", 1)[1].splitlines()[0])


class PrismaInfoAndConfirmationGates(unittest.TestCase):
    def test_info_hud_and_confirmation_views_are_flat_only_and_leak_free(self) -> None:
        forbidden = ("CH" + "IM", "Sky" + "rim", "Tam" + "riel", "SK" + "SE", "Dragon " + "Break", "Sep" + "tims")
        for name in (
            "status_hud.html", "status_hud.css", "status_hud.js",
            "confirmation.html", "confirmation.css", "confirmation.js",
        ):
            text = read(f"Data/PrismaUI/views/SYNTH/{name}")
            self.assertNotIn("\r", text, f"CR byte found in {name}")
            for word in forbidden:
                self.assertNotIn(word, text, f"upstream token {word} in {name}")

        status_html = read("Data/PrismaUI/views/SYNTH/status_hud.html")
        for token in ('id="synth-status-hud"', 'id="target-row"', 'id="target-name"', 'id="voice-badge"',
                      'id="target-status"', 'id="mode-badge"', 'theme/layout.css', 'theme/default.css',
                      'theme/override.css', 'theme.js'):
            self.assertIn(token, status_html)

        status_js = read("Data/PrismaUI/views/SYNTH/status_hud.js")
        for token in ("window.synthStatusHudVersion = 1", "window.synthStatusHudSetState",
                      "SYNTH on", "SYNTH off", "Activating...", "Not in SYNTH", "Speaking", "Nobody"):
            self.assertIn(token, status_js)

        confirm_js = read("Data/PrismaUI/views/SYNTH/confirmation.js")
        for token in ("window.synthConfirmationVersion = 2", "window.synthConfirmationSetState",
                      "window.synthConfirmationAnswer", "ARM_DELAY_MS = 400", "Give Caps", "Allow Action?",
                      "Confirm Purchase", "Timeline Warning", "Delete History?", "Decide Later",
                      "Delete History", "Keep History", "Version Mismatch", "Incompatible Versions",
                      "SYNTH Connection Warning", "SYNTH Plugin Warning"):
            self.assertIn(token, confirm_js)

        confirm_hdr = read("src/fallout/flat/flat_confirmation_view.hpp")
        confirm_cpp = read("src/fallout/flat/flat_confirmation_view.cpp")
        for src in (confirm_hdr, confirm_cpp):
            self.assertIn("#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)", src)
        self.assertIn('kPageVersion = "2"', confirm_cpp)
        self.assertIn("SetViewRole(view, api::ViewRole::kPanel)", confirm_cpp)
        self.assertIn("bool pauses_game(", confirm_hdr)
        self.assertIn("trade::prompt().set_installed(true)", confirm_cpp)
        self.assertIn("actions::confirm::prompt().set_installed(true)", confirm_cpp)
        self.assertIn("prisma_confirmation_owned", confirm_cpp)

        fw = read("src/ui/menu_framework_ui.hpp")
        self.assertIn("prisma_info_hud_owned", fw)
        self.assertIn("prisma_info_hud_shown", fw)
        self.assertIn("prisma_confirmation_owned", fw)

        vr_host = read("src/vr/plugin_entry.cpp")
        cmake = read("CMakeLists.txt")
        for leak in ("flat_confirmation_view", "status_hud", "confirmation.html", "PrismaUI"):
            self.assertNotIn(leak, vr_host)
            self.assertNotIn(leak, cmake)

        ini = read("Data/F4SE/Plugins/SYNTH.ini")
        self.assertIn("ShowInfoHud=false", ini)
        self.assertIn("BaseUrl=http://127.0.0.1:8110/synth/", ini)

    def test_status_hud_and_confirmation_js_runtime_behavior(self) -> None:
        import shutil
        import subprocess
        node = shutil.which("node")
        if not node:
            self.skipTest("node not installed")
        views_dir = (ROOT / "Data/PrismaUI/views/SYNTH").as_posix()
        script = f"""
const fs = require('fs');
const vm = require('vm');
function makeEl(id, doc) {{
    const listeners = {{}};
    const classes = new Set();
    return {{
        id, hidden: false, textContent: '', title: '', dataset: {{}}, attrs: {{}}, focused: false,
        classList: {{
            toggle(c, v) {{ if (v === undefined) {{ if (classes.has(c)) classes.delete(c); else classes.add(c); }} else if (v) classes.add(c); else classes.delete(c); }},
            contains(c) {{ return classes.has(c); }}
        }},
        setAttribute(k, v) {{ this.attrs[k] = String(v); }},
        addEventListener(ev, fn) {{ (listeners[ev] = listeners[ev] || []).push(fn); }},
        click() {{ (listeners.click || []).forEach(fn => fn({{ target: this }})); }},
        focus() {{ this.focused = true; if (doc) doc.activeElement = this; }}
    }};
}}
// Test 1: status_hud.js
{{
    const els = {{}};
    for (const id of ['synth-status-hud','voice-badge','target-row','target-name','target-status','mode-badge']) els[id] = makeEl(id);
    els['synth-status-hud'].hidden = true;
    els['voice-badge'].hidden = true;
    const ctx = {{ window: {{}}, document: {{ getElementById: id => els[id] }} }};
    ctx.window = ctx;
    vm.runInNewContext(fs.readFileSync('{views_dir}/status_hud.js', 'utf8'), ctx);
    if (ctx.synthStatusHudVersion !== 1) throw new Error('bad status version');
    ctx.synthStatusHudSetState(JSON.stringify({{
        opening: '2', status: 'shown',
        facts: {{ speaking: true, target: {{ name: 'Piper', registration: 'active' }}, mode: 'Rotate', profile: null, corner: 0, stacked: true }}
    }}));
    if (els['synth-status-hud'].hidden) throw new Error('hud should be visible');
    if (els['target-name'].textContent !== 'Piper') throw new Error('bad target name');
    if (els['target-status'].textContent !== 'SYNTH on') throw new Error('bad registration');
    if (els['voice-badge'].hidden || els['voice-badge'].textContent !== 'Speaking') throw new Error('speaking badge missing');
    if (els['mode-badge'].textContent !== 'Rotate') throw new Error('bad mode');
    if (els['synth-status-hud'].dataset.corner !== 'tl') throw new Error('bad corner');
    if (!els['synth-status-hud'].classList.contains('stacked')) throw new Error('missing stacked');
    // Stale opening ignored
    ctx.synthStatusHudSetState(JSON.stringify({{ opening: '1', status: 'hidden', facts: null }}));
    if (els['synth-status-hud'].hidden) throw new Error('stale opening hid hud');
    // Nobody + quiet + null mode
    ctx.synthStatusHudSetState(JSON.stringify({{
        opening: '3', status: 'shown',
        facts: {{ speaking: false, target: null, mode: null, profile: null, corner: 1, stacked: false }}
    }}));
    if (els['target-name'].textContent !== 'Nobody' || els['target-status'].textContent !== '') throw new Error('bad nobody');
    if (!els['voice-badge'].hidden) throw new Error('speaking badge should hide');
    if (els['mode-badge'].textContent !== '\\u2014') throw new Error('bad dash');
}}
// Test 2: confirmation.js (arm delay, resting focus, Escape dismiss, all 9 kinds)
{{
    const els = {{}};
    const docListeners = {{}};
    let nowMs = 1000;
    const answers = [];
    function makeRichEl(id) {{
        const base = makeEl(id, doc);
        base.children = [];
        base.appendChild = node => {{ base.children.push(node); return node; }};
        return base;
    }}
    const doc = {{
        activeElement: null,
        getElementById: id => els[id],
        addEventListener(ev, fn) {{ (docListeners[ev] = docListeners[ev] || []).push(fn); }},
        createElement(tag) {{ return {{ tagName: tag.toUpperCase(), textContent: '' }}; }},
        createTextNode(text) {{ return {{ nodeType: 3, textContent: String(text) }}; }}
    }};
    for (const id of ['synth-confirmation','confirmation-title','confirmation-message','confirmation-cancel',
                      'confirmation-accept','confirmation-give','confirmation-delete','confirmation-keep',
                      'confirmation-allow','confirmation-close']) els[id] = makeRichEl(id);
    els['synth-confirmation'].hidden = true;
    const FakeDate = {{ now: () => nowMs }};
    const ctx = {{ window: {{}}, document: doc, Date: FakeDate, synthConfirmationAnswer: raw => answers.push(JSON.parse(raw)) }};
    ctx.window = ctx;
    vm.runInNewContext(fs.readFileSync('{views_dir}/confirmation.js', 'utf8'), ctx);
    if (ctx.synthConfirmationVersion !== 2) throw new Error('bad confirm version');
    ctx.synthConfirmationSetState(JSON.stringify({{ opening: '1', status: 'open', kind: 'trade', message: 'Buy Stimpak?' }}));
    if (els['synth-confirmation'].hidden) throw new Error('confirm should be open');
    if (doc.activeElement !== els['confirmation-cancel']) throw new Error('Cancel must have initial focus');
    // Arm delay blocks Buy at +100ms
    nowMs = 1100;
    els['confirmation-accept'].click();
    if (answers.length !== 0 || els['synth-confirmation'].hidden) throw new Error('arm delay failed');
    // Buy succeeds at +450ms
    nowMs = 1450;
    els['confirmation-accept'].click();
    if (answers.length !== 1 || answers[0].answer !== 'buy' || answers[0].opening !== '1') throw new Error('buy failed');
    // Payment + Escape dismisses immediately (even inside arm delay)
    nowMs = 2000;
    ctx.synthConfirmationSetState(JSON.stringify({{ opening: '2', status: 'open', kind: 'payment', message: 'Give 50 caps?' }}));
    if (els['confirmation-give'].hidden || !els['confirmation-accept'].hidden) throw new Error('wrong payment buttons');
    nowMs = 2050;
    (docListeners.keydown || []).forEach(fn => fn({{ key: 'Escape', preventDefault() {{}} }}));
    if (answers.length !== 2 || answers[1].answer !== 'cancel' || answers[1].opening !== '2') throw new Error('esc dismiss failed');
    // Action, Narrator, and Plugin Allow
    nowMs = 3000;
    ctx.synthConfirmationSetState(JSON.stringify({{ opening: '3', status: 'open', kind: 'action', message: 'Allow Hypnosis?' }}));
    nowMs = 3500;
    els['confirmation-allow'].click();
    if (answers.length !== 3 || answers[2].answer !== 'allow' || answers[2].opening !== '3') throw new Error('allow failed');
    nowMs = 3600;
    ctx.synthConfirmationSetState(JSON.stringify({{ opening: '31', status: 'open', kind: 'narrator', message: 'Allow Narrator Action?' }}));
    nowMs = 4050;
    els['confirmation-allow'].click();
    if (answers.length !== 4 || answers[3].answer !== 'allow' || answers[3].opening !== '31') throw new Error('narrator allow failed');
    nowMs = 4100;
    ctx.synthConfirmationSetState(JSON.stringify({{ opening: '32', status: 'open', kind: 'plugin', message: 'Allow Plugin Action?' }}));
    nowMs = 4550;
    els['confirmation-allow'].click();
    if (answers.length !== 5 || answers[4].answer !== 'allow' || answers[4].opening !== '32') throw new Error('plugin allow failed');
    // Rollback (Timeline Warning): Decide Later focus, bold lead line, arm delay on Delete History & Keep History
    nowMs = 5000;
    els['confirmation-message'].children = [];
    ctx.synthConfirmationSetState(JSON.stringify({{ opening: '40', status: 'open', kind: 'rollback', message: 'You went back 2 in-game days.\\n5 events came after.' }}));
    if (els['confirmation-title'].textContent !== 'Timeline Warning') throw new Error('bad rollback title');
    if (els['confirmation-cancel'].textContent !== 'Decide Later') throw new Error('bad rollback cancel label');
    if (els['confirmation-delete'].hidden || els['confirmation-delete'].textContent !== 'Delete History') throw new Error('bad rollback delete btn');
    if (els['confirmation-keep'].hidden || doc.activeElement !== els['confirmation-cancel']) throw new Error('bad rollback focus/keep');
    if (els['confirmation-message'].children.length < 2 || els['confirmation-message'].children[0].tagName !== 'STRONG') throw new Error('missing bold lead');
    nowMs = 5100;
    els['confirmation-keep'].click();
    if (answers.length !== 5) throw new Error('rollback arm delay failed');
    nowMs = 5500;
    els['confirmation-delete'].click();
    if (answers.length !== 6 || answers[5].answer !== 'delete' || answers[5].opening !== '40') throw new Error('rollback delete failed');
    // RollbackDelete (Delete History?): Cancel focus, Delete button sends confirmDelete after arm delay
    nowMs = 6000;
    ctx.synthConfirmationSetState(JSON.stringify({{ opening: '50', status: 'open', kind: 'rollbackDelete', message: 'This cannot be undone.\\nYour game save is not affected.' }}));
    if (els['confirmation-title'].textContent !== 'Delete History?' || els['confirmation-delete'].textContent !== 'Delete' || !els['confirmation-keep'].hidden) throw new Error('bad rollbackDelete');
    nowMs = 6100;
    els['confirmation-delete'].click();
    if (answers.length !== 6) throw new Error('rollbackDelete arm delay failed');
    nowMs = 6450;
    els['confirmation-delete'].click();
    if (answers.length !== 7 || answers[6].answer !== 'confirmDelete' || answers[6].opening !== '50') throw new Error('confirmDelete failed');
    // Warning kinds: version, incompatible, connection, pluginIssues
    let op = 60;
    for (const [k, expectedTitle] of [['version','Version Mismatch'],['incompatible','Incompatible Versions'],['connection','SYNTH Connection Warning'],['pluginIssues','SYNTH Plugin Warning']]) {{
        nowMs += 1000;
        ctx.synthConfirmationSetState(JSON.stringify({{ opening: String(op), status: 'open', kind: k, message: expectedTitle + '\\nDetails here.' }}));
        if (els['confirmation-title'].textContent !== expectedTitle) throw new Error('bad warning title ' + k);
        if (els['confirmation-cancel'].textContent !== 'OK' || !els['confirmation-delete'].hidden || !els['confirmation-keep'].hidden) throw new Error('bad warning buttons ' + k);
        if (els['confirmation-message'].textContent !== 'Details here.') throw new Error('duplicate lead line not trimmed for ' + k);
        els['confirmation-cancel'].click();
        if (answers[answers.length - 1].answer !== 'dismiss') throw new Error('warning dismiss failed ' + k);
        op += 1;
    }}
}}
console.log('js-runtime-ok');
"""
        proc = subprocess.run([node, "-e", script], capture_output=True, text=True, check=False)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertIn("js-runtime-ok", proc.stdout)

    def test_flat_perception_avoids_buggy_commonlib_get_ni_av_object(self) -> None:
        scan = read("src/fallout/flat/FlatPerceptionScan.cpp")
        self.assertNotIn("GetNiAVObject(", scan)
        self.assertIn("RE::bhkUtilFunctions::GetAVObjectFromBodyID", scan)
        self.assertIn("bodyId.m_value >= 0x7FFFFFFFu", scan)
        self.assertIn("world->m_bodyManager.m_bodies", scan)
        self.assertIn("if (!argCell.GetbhkWorld()) return std::nullopt;", scan)
        for folder in ("src/fallout/flat", "src/flat"):
            for path in sorted((ROOT / folder).rglob("*")):
                if path.is_file() and path.suffix in {".cpp", ".h", ".hpp"}:
                    self.assertNotIn(
                        "GetNiAVObject(",
                        path.read_text(encoding="utf-8"),
                        f"CommonLibF4 bhkPickData::GetNiAVObject (ID 2277764) faults on Flat: {path}",
                    )

    def test_prisma_backdrops_use_light_tint_and_slight_blur(self) -> None:
        theme = read("Data/PrismaUI/views/SYNTH/theme/default.css")
        self.assertIn("--synth-backdrop-blur:", theme)
        self.assertIn("--synth-wheel-blur:", theme)
        for token in (
            "--synth-backdrop",
            "--synth-wheel-backdrop",
            "--synth-dialog-backdrop",
            "--synth-dialog-backdrop-soft",
        ):
            match = re.search(rf"{re.escape(token)}:\s*rgba\([^,]+,[^,]+,[^,]+,\s*([0-9.]+)\)", theme)
            self.assertIsNotNone(match, f"{token} must use translucent rgba() tint")
            self.assertLessEqual(float(match.group(1)), 0.30, f"{token} is too dark")
        for css in (
            "Data/PrismaUI/views/SYNTH/menu.css",
            "Data/PrismaUI/views/SYNTH/confirmation.css",
            "Data/PrismaUI/views/SYNTH/config_manager.css",
            "Data/PrismaUI/views/SYNTH/plugins.css",
        ):
            self.assertIn("backdrop-filter: blur(", read(css), f"{css} missing subtle backdrop blur")

    def test_p5_ui_core_pausing_dock_browser_wheel_and_shortcuts(self) -> None:
        capture = read("src/fallout/commonlib_capture.hpp")
        self.assertIn("synth_own_pause_count()", capture)
        self.assertIn("external_menu_mode_active()", capture)

        host = read("src/flat/plugin_entry.cpp")
        self.assertIn("const bool pause_for_prisma =", host)
        self.assertIn("flat_menu::interact_resuming()", host)
        self.assertIn("external_menu_mode_active()", host)
        self.assertIn("pending_exchange", host)
        self.assertIn("synth_control_hold", host)

        for cpp in ("src/fallout/flat/flat_menu.cpp", "src/fallout/flat/flat_server_page.cpp",
                    "src/fallout/flat/flat_plugins_view.cpp"):
            text = read(cpp)
            self.assertIn("RequestPluginAPI", text, f"{cpp} missing direct V1 owner attribution")
            self.assertIn("SetViewRole", text, f"{cpp} missing PrismaUI ViewRole declaration")

        server_page = read("src/fallout/flat/flat_server_page.cpp")
        self.assertIn("RegisterConsoleCallback", server_page)
        self.assertIn("synthTheme", server_page)
        browser_html = read("Data/PrismaUI/views/SYNTH/browser.html")
        self.assertIn("Content-Security-Policy", browser_html)
        self.assertIn("frame-src 'self' http://127.0.0.1:* http://localhost:* http: https:", browser_html)
        self.assertIn("child-src 'self' http://127.0.0.1:* http://localhost:* http: https:", browser_html)
        browser_css = read("Data/PrismaUI/views/SYNTH/browser.css")
        self.assertIn("#browser-container.player-browser", browser_css)
        browser_js = read("Data/PrismaUI/views/SYNTH/browser.js")
        self.assertIn("securitypolicyviolation", browser_js)
        self.assertIn("Player Diary", browser_js)

        for view_html in (
            "index.html", "config_manager.html", "plugins.html",
            "confirmation.html", "status_hud.html", "recent.html", "startup.html",
        ):
            self.assertIn(
                "style-src 'self' 'unsafe-inline'",
                read(f"Data/PrismaUI/views/SYNTH/{view_html}"),
                f"{view_html} CSP must allow 'unsafe-inline' styles for theme.js",
            )

        cfg_html = read("Data/PrismaUI/views/SYNTH/config_manager.html")
        self.assertIn("img-src 'self' data: http: https:", cfg_html)
        self.assertIn('id="tab-globals" class="top-tab active"', cfg_html)
        cfg_css = read("Data/PrismaUI/views/SYNTH/config_manager.css")
        self.assertIn("grid-template-columns: repeat(5, minmax(0, 1fr))", cfg_css)

        status_html = read("Data/PrismaUI/views/SYNTH/status_hud.html")
        self.assertNotIn('id="profile-row"', status_html)
        status_css = read("Data/PrismaUI/views/SYNTH/status_hud.css")
        self.assertIn("var(--synth-hud-width, 190px)", status_css)

        import json
        dock_json = json.loads(read("Data/PrismaUI/views/Interface/SYNTH/dock.json"))
        self.assertEqual(dock_json["name"], "SYNTH")
        self.assertEqual(dock_json["image"], "dockimage.png")
        self.assertNotIn("nexus", dock_json)
        self.assertTrue((ROOT / "Data/PrismaUI/views/Interface/SYNTH/dockimage.png").is_file())

        index_html = read("Data/PrismaUI/views/SYNTH/index.html")
        self.assertIn('id="npc-switches"', index_html)
        self.assertIn('id="chat-spectator"', index_html)
        self.assertIn('id="chat-follow"', index_html)
        self.assertIn('src="help_tip.js"', index_html)
        for slash in ("/talk", "/diary", "/narrator", "/npc make", "/place", "/share-note", "/hypnosis"):
            self.assertNotIn(slash, index_html, f"slash command hint leaked in index.html: {slash}")

        menu_js = read("Data/PrismaUI/views/SYNTH/menu.js")
        self.assertNotIn("'/hypnosis", menu_js)
        self.assertNotIn("'/narrator", menu_js)
        self.assertNotIn("createElement('optgroup')", menu_js)
        self.assertNotIn("new window.SynthHelpTip(master)", menu_js)
        self.assertIn("function readShortcut(", menu_js)
        self.assertIn("function routeShortcut(", menu_js)
        self.assertIn("!chat.hidden && !drawer.hidden", menu_js)

        diaries_js = read("Data/PrismaUI/views/SYNTH/diaries.js")
        self.assertIn("background_life: 'Background Life'", diaries_js)
        self.assertIn("rows.length <= 200", diaries_js)

        startup_html = read("Data/PrismaUI/views/SYNTH/startup.html")
        self.assertIn('id="startup-socket"', startup_html)
        startup_js = read("Data/PrismaUI/views/SYNTH/startup.js")
        self.assertIn("'legacy'", startup_js)
        self.assertIn("'malformed'", startup_js)

    def test_p6_contracts_wheel_api_object_send_prisma_caps_and_exterior_cells(self) -> None:
        flat_menu = read("src/fallout/flat/flat_menu.cpp")
        # P0 #2: Every WheelApiWorker path starts with "/api/v1/" (no missing leading slash) and errors log a warning.
        self.assertNotIn('"api/v1/', flat_menu)
        self.assertIn('"/api/v1/edit/npc/wheel/settings?playthrough="', flat_menu)
        self.assertIn('"/api/v1/edit/npc/" + std::to_string(wheel_npc_id) + "/settings"', flat_menu)
        self.assertEqual(flat_menu.count('"/api/v1/edit/npc/spectator/settings"'), 2)
        self.assertIn('REX::WARN("SYNTH wheel_api request failed', flat_menu)

        # P0 #5: objectSend emits chatSendResult + outcome, never sendResult + status.
        obj_block = flat_menu.split('act->as_string() == "objectSend"', 1)[1].split("if (accepted && view", 1)[0]
        self.assertNotIn('"sendResult"', obj_block)
        self.assertNotIn('"status"', obj_block)
        self.assertIn('"chatSendResult"', obj_block)
        self.assertIn('"outcome"', obj_block)

        # P0 #6: PrismaUI payload caps match native menu_bridge_codec limits.
        menu_js = read("Data/PrismaUI/views/SYNTH/menu.js")
        receive_match = re.search(r"window\.synthReceive\s*=\s*json\s*=>\s*\{\s*if\s*\(typeof json !== 'string' \|\| json\.length > (\d+)\)", menu_js)
        self.assertIsNotNone(receive_match)
        self.assertGreaterEqual(int(receive_match.group(1)), 1114112)

        creator_js = read("Data/PrismaUI/views/SYNTH/character_creator.js")
        creator_match = re.search(r"JSON\.stringify\(JSON\.stringify\(payload\)\)\)\.length > (\d+)", creator_js)
        self.assertIsNotNone(creator_match)
        self.assertLessEqual(int(creator_match.group(1)), 30000)

        # P1 #2: Exterior cell border checks use same-worldspace area comparison, not raw GetParentCell() !=.
        actions = read("src/fallout/commonlib_actions.hpp")
        self.assertNotIn("participant->GetParentCell() != player->GetParentCell()", actions)
        self.assertIn("same_scene_area(*participant, *player)", actions)
        self.assertNotIn("ref->GetParentCell()!=actor.GetParentCell()", read("src/fallout/power_armor_order.hpp"))
        self.assertNotIn("ref->GetParentCell()!=actor.GetParentCell()", read("src/fallout/flat/flat_order_action.hpp"))
        self.assertNotIn("ref->GetParentCell()!=actor.GetParentCell()", read("src/fallout/flat/flat_npc_action.hpp"))


if __name__ == "__main__":
    unittest.main()
