#include "fallout/fake_fallout_runtime.hpp"
#include "fallout/game_thread_dispatcher.hpp"
#include "net/game_rpc_reads.hpp"
#include "net/http.hpp"
#include "net/fake_http.hpp"
#include "features/plugins/PluginSettingsClient.h"
#include "net/notify_wake.hpp"
#include "net/transport_state.hpp"
#if defined(_WIN32)
#include "net/winhttp_transport.hpp"
#undef near
#undef far
#endif

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <deque>
#include <exception>
#include <memory>
#include <mutex>
#include <thread>
#include <vector>
#include <iostream>
#include <stdexcept>
#include <string>
#include <utility>

namespace {

using synth::core::Game;
using synth::core::RuntimeGeneration;
using synth::core::RuntimeVariant;
using namespace synth::transport;

int assertions{};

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

Correlation correlation(std::string request,
                        std::uint64_t turn,
                        RuntimeVariant variant,
                        std::uint64_t runtime_generation = 1,
                        std::uint64_t response_generation = 1) {
    return {std::move(request),
            turn,
            Game::fallout4,
            variant,
            RuntimeGeneration::from_value(runtime_generation),
            ResponseGeneration::from_value(response_generation)};
}

LineEnvelope envelope(Correlation value, std::string line_id, std::size_t bytes = 10) {
    return {std::move(value), std::move(line_id), bytes};
}

DecodedLine start(Correlation value, std::string line_id = "start", std::size_t bytes = 10) {
    return ResponseStart{envelope(std::move(value), std::move(line_id), bytes)};
}

DecodedLine output(Correlation value, std::string line_id, std::size_t bytes = 10) {
    return OutputLine{envelope(std::move(value), std::move(line_id), bytes), "decoded text"};
}

DecodedLine terminal(Correlation value,
                     std::string line_id = "terminal",
                     RemoteTerminalStatus status = RemoteTerminalStatus::completed,
                     std::size_t bytes = 10) {
    return TerminalLine{envelope(std::move(value), std::move(line_id), bytes), status, {}};
}

void test_flat_and_vr_correlation() {
    for (const auto variant : {RuntimeVariant::flat, RuntimeVariant::vr}) {
        TransportState state;
        const auto expected = state.begin_turn("request", 7, Game::fallout4, variant,
                                               RuntimeGeneration::from_value(3));
        CHECK(expected.variant == variant);
        CHECK(expected.response_generation.value() == 1);
        CHECK(state.ingest(start(expected), RuntimeGeneration::from_value(3)) ==
              IngestResult::accepted);
        CHECK(state.ingest(output(expected, "text"), RuntimeGeneration::from_value(3)) ==
              IngestResult::accepted);
        CHECK(state.ingest(terminal(expected), RuntimeGeneration::from_value(3)) ==
              IngestResult::accepted);
        CHECK(state.active()->terminal_state()->reason == TerminalReason::remote_completed);
        CHECK(state.active()->terminal_transitions() == 1);
    }

    TransportState state;
    const auto flat = state.begin_turn("request", 1, Game::fallout4, RuntimeVariant::flat,
                                       RuntimeGeneration::from_value(1));
    auto wrong_variant = flat;
    wrong_variant.variant = RuntimeVariant::vr;
    CHECK(state.ingest(start(wrong_variant), RuntimeGeneration::from_value(1)) ==
          IngestResult::rejected_mismatched_correlation);
}

void test_malformed_order_and_duplicates() {
    const auto expected = correlation("order", 1, RuntimeVariant::flat);
    NdjsonStreamState missing_start{expected, {}};
    CHECK(missing_start.ingest(output(expected, "early"), RuntimeGeneration::from_value(1)) ==
          IngestResult::rejected_malformed_order);
    CHECK(missing_start.terminal_state()->reason == TerminalReason::malformed_stream);
    CHECK(missing_start.terminal_transitions() == 1);

    NdjsonStreamState duplicate{expected, {}};
    CHECK(duplicate.ingest(start(expected), RuntimeGeneration::from_value(1)) ==
          IngestResult::accepted);
    CHECK(duplicate.ingest(start(expected), RuntimeGeneration::from_value(1)) ==
          IngestResult::duplicate);
    CHECK(duplicate.accepted_lines() == 1);
    CHECK(!duplicate.terminal());

    NdjsonStreamState second_start{expected, {}};
    CHECK(second_start.ingest(start(expected), RuntimeGeneration::from_value(1)) ==
          IngestResult::accepted);
    CHECK(second_start.ingest(start(expected, "start-2"), RuntimeGeneration::from_value(1)) ==
          IngestResult::rejected_malformed_order);
    CHECK(second_start.terminal_transitions() == 1);
}

void test_output_after_terminal_and_exactly_once() {
    const auto expected = correlation("terminal", 1, RuntimeVariant::flat);
    NdjsonStreamState stream{expected, {}};
    CHECK(stream.ingest(start(expected), RuntimeGeneration::from_value(1)) ==
          IngestResult::accepted);
    CHECK(stream.ingest(terminal(expected), RuntimeGeneration::from_value(1)) ==
          IngestResult::accepted);
    CHECK(stream.ingest(output(expected, "late"), RuntimeGeneration::from_value(1)) ==
          IngestResult::rejected_after_terminal);
    CHECK(stream.ingest(terminal(expected, "terminal-2"), RuntimeGeneration::from_value(1)) ==
          IngestResult::rejected_after_terminal);
    CHECK(!stream.cancel("too late"));
    CHECK(stream.terminal_transitions() == 1);
    CHECK(stream.accepted_lines() == 2);
}

void test_stale_generations_and_mismatches() {
    const auto expected = correlation("generation", 4, RuntimeVariant::vr, 8, 9);
    NdjsonStreamState stream{expected, {}};

    CHECK(stream.ingest(start(expected), RuntimeGeneration::from_value(9)) ==
          IngestResult::rejected_stale_runtime_generation);

    auto stale_runtime = expected;
    stale_runtime.runtime_generation = RuntimeGeneration::from_value(7);
    CHECK(stream.ingest(start(stale_runtime), RuntimeGeneration::from_value(8)) ==
          IngestResult::rejected_stale_runtime_generation);

    auto stale_response = expected;
    stale_response.response_generation = ResponseGeneration::from_value(8);
    CHECK(stream.ingest(start(stale_response), RuntimeGeneration::from_value(8)) ==
          IngestResult::rejected_stale_response_generation);

    auto wrong_request = expected;
    wrong_request.request_id = "other";
    CHECK(stream.ingest(start(wrong_request), RuntimeGeneration::from_value(8)) ==
          IngestResult::rejected_mismatched_correlation);
    CHECK(stream.accepted_lines() == 0);
    CHECK(!stream.terminal());
}

void test_cancellation() {
    const auto expected = correlation("cancel", 2, RuntimeVariant::flat);
    NdjsonStreamState stream{expected, {}};
    CHECK(stream.cancel("player cancelled"));
    CHECK(stream.cancelled());
    CHECK(!stream.cancel());
    CHECK(stream.ingest(start(expected), RuntimeGeneration::from_value(1)) ==
          IngestResult::rejected_cancelled);
    CHECK(stream.terminal_transitions() == 1);

    NdjsonStreamState remote{expected, {}};
    CHECK(remote.ingest(start(expected), RuntimeGeneration::from_value(1)) ==
          IngestResult::accepted);
    CHECK(remote.ingest(terminal(expected, "cancelled", RemoteTerminalStatus::cancelled),
                        RuntimeGeneration::from_value(1)) == IngestResult::accepted);
    CHECK(remote.cancelled());
    CHECK(remote.terminal_transitions() == 1);
}

void test_line_and_stream_limits() {
    const auto expected = correlation("limits", 1, RuntimeVariant::flat);

    NdjsonStreamState line_bytes{expected, {.maximum_lines = 4,
                                           .maximum_line_bytes = 5,
                                           .maximum_stream_bytes = 20}};
    CHECK(line_bytes.ingest(start(expected, "large", 6), RuntimeGeneration::from_value(1)) ==
          IngestResult::rejected_limit);
    CHECK(line_bytes.terminal_state()->reason == TerminalReason::limit_exceeded);

    NdjsonStreamState lines{expected, {.maximum_lines = 2,
                                      .maximum_line_bytes = 10,
                                      .maximum_stream_bytes = 20}};
    CHECK(lines.ingest(start(expected, "s", 5), RuntimeGeneration::from_value(1)) ==
          IngestResult::accepted);
    CHECK(lines.ingest(output(expected, "o", 5), RuntimeGeneration::from_value(1)) ==
          IngestResult::accepted);
    CHECK(lines.ingest(terminal(expected, "t", RemoteTerminalStatus::completed, 5),
                       RuntimeGeneration::from_value(1)) == IngestResult::rejected_limit);
    CHECK(lines.accepted_lines() == 2);

    NdjsonStreamState bytes{expected, {.maximum_lines = 4,
                                      .maximum_line_bytes = 10,
                                      .maximum_stream_bytes = 12}};
    CHECK(bytes.ingest(start(expected, "s", 7), RuntimeGeneration::from_value(1)) ==
          IngestResult::accepted);
    CHECK(bytes.ingest(output(expected, "o", 6), RuntimeGeneration::from_value(1)) ==
          IngestResult::rejected_limit);
    CHECK(bytes.accepted_bytes() == 7);
    CHECK(bytes.terminal_transitions() == 1);

    check_throws<std::invalid_argument>([&] {
        (void)NdjsonStreamState{expected, {.maximum_lines = 0,
                                          .maximum_line_bytes = 1,
                                          .maximum_stream_bytes = 1}};
    });
}

void test_superseded_turns_and_response_generation() {
    TransportState state;
    const auto runtime = RuntimeGeneration::from_value(4);
    const auto first = state.begin_turn("request-1", 10, Game::fallout4, RuntimeVariant::flat,
                                        runtime);
    CHECK(state.ingest(start(first), runtime) == IngestResult::accepted);

    const auto second = state.begin_turn("request-2", 11, Game::fallout4, RuntimeVariant::flat,
                                         runtime);
    CHECK(second.response_generation.value() == first.response_generation.value() + 1);
    CHECK(state.active()->correlation() == second);
    CHECK(state.ingest(output(first, "old"), runtime) ==
          IngestResult::rejected_stale_response_generation);

    auto old_turn_current_generation = second;
    old_turn_current_generation.turn = 10;
    CHECK(state.ingest(start(old_turn_current_generation), runtime) ==
          IngestResult::rejected_superseded_turn);
    CHECK(state.ingest(start(second), runtime) == IngestResult::accepted);
    CHECK(state.ingest(terminal(second), runtime) == IngestResult::accepted);
    CHECK(state.active()->terminal_transitions() == 1);

    TransportState no_turn;
    CHECK(no_turn.ingest(start(second), runtime) == IngestResult::rejected_no_active_turn);
}

void test_value_validation() {
    check_throws<std::invalid_argument>([] { (void)ResponseGeneration::from_value(0); });
    check_throws<std::invalid_argument>([] {
        (void)ResponseGeneration::from_value(maximum_wire_integer + 1);
    });
    check_throws<std::invalid_argument>([] {
        (void)NdjsonStreamState{correlation("", 1, RuntimeVariant::flat), {}};
    });
    check_throws<std::invalid_argument>([] {
        (void)NdjsonStreamState{correlation("request", 0, RuntimeVariant::flat), {}};
    });
}

// ---- Optional wake-up channel -------------------------------------------------------------------------------------

using namespace std::chrono_literals;
using Clock = std::chrono::steady_clock;

// A scripted connection: frames are pushed by the test, receive() blocks like a socket until one arrives.
class FakeConnection final : public INotifyConnection {
public:
    void push(std::string frame) {
        {
            std::scoped_lock lock{mutex_};
            frames_.push_back(std::move(frame));
        }
        changed_.notify_all();
    }
    void close_remote() {
        {
            std::scoped_lock lock{mutex_};
            closed_ = true;
        }
        changed_.notify_all();
    }
    [[nodiscard]] ReceiveResult receive(std::string& frame) override {
        std::unique_lock lock{mutex_};
        changed_.wait(lock, [&] { return !frames_.empty() || closed_ || aborted_; });
        if (aborted_) return ReceiveResult::failed;
        if (!frames_.empty()) {
            frame = std::move(frames_.front());
            frames_.pop_front();
            return ReceiveResult::frame;
        }
        return ReceiveResult::closed;
    }
    [[nodiscard]] bool send(std::string_view frame) override {
        std::scoped_lock lock{mutex_};
        sent_.emplace_back(frame);
        return true;
    }
    [[nodiscard]] std::vector<std::string> sent() {
        std::scoped_lock lock{mutex_};
        return sent_;
    }
    void abort() noexcept override {
        {
            std::scoped_lock lock{mutex_};
            aborted_ = true;
        }
        changed_.notify_all();
    }

private:
    std::mutex mutex_;
    std::condition_variable changed_;
    std::deque<std::string> frames_;
    std::vector<std::string> sent_;
    bool closed_{};
    bool aborted_{};
};

// Forwards to a connection the test keeps hold of, so frames can be pushed after the channel owns it.
class Forwarding final : public INotifyConnection {
public:
    explicit Forwarding(std::shared_ptr<FakeConnection> target) : target_{std::move(target)} {}
    [[nodiscard]] ReceiveResult receive(std::string& frame) override { return target_->receive(frame); }
    [[nodiscard]] bool send(std::string_view frame) override { return target_->send(frame); }
    void abort() noexcept override { target_->abort(); }

private:
    std::shared_ptr<FakeConnection> target_;
};

class FakeTransport final : public INotifyTransport {
public:
    // Connections handed out in order; once exhausted (or when none were queued) connect() fails.
    void queue(std::shared_ptr<FakeConnection> connection) {
        std::scoped_lock lock{mutex_};
        queue_.push_back(std::move(connection));
    }
    [[nodiscard]] std::unique_ptr<INotifyConnection> connect(std::string_view, std::uint16_t) override {
        std::scoped_lock lock{mutex_};
        attempts_.push_back(Clock::now());
        if (queue_.empty()) return nullptr;
        auto next = std::move(queue_.front());
        queue_.pop_front();
        return std::make_unique<Forwarding>(std::move(next));
    }
    [[nodiscard]] std::vector<Clock::time_point> attempts() {
        std::scoped_lock lock{mutex_};
        return attempts_;
    }

private:
    std::mutex mutex_;
    std::deque<std::shared_ptr<FakeConnection>> queue_;
    std::vector<Clock::time_point> attempts_;
};

constexpr const char* welcome_frame = R"({"schema":"synth.notify.hint.v1","type":"welcome"})";
constexpr const char* wake_frame = R"({"schema":"synth.notify.hint.v1","type":"wake","topic":"speech"})";

template <class Predicate>
bool eventually(Predicate&& predicate, std::chrono::milliseconds limit = 3000ms) {
    const auto deadline = Clock::now() + limit;
    while (Clock::now() < deadline) {
        if (predicate()) return true;
        std::this_thread::sleep_for(2ms);
    }
    return predicate();
}

void test_notify_hint_parsing() {
    CHECK(parse_notify_hint(welcome_frame) == HintKind::welcome);
    CHECK(parse_notify_hint(wake_frame) == HintKind::wake);
    // A hint is closed: extra keys (any message content), wrong shapes and unknown values are all ignored.
    CHECK(!parse_notify_hint(R"({"schema":"synth.notify.hint.v1","type":"wake","topic":"speech","text":"hi"})"));
    CHECK(!parse_notify_hint(R"({"schema":"synth.notify.hint.v1","type":"wake"})"));
    CHECK(!parse_notify_hint(R"({"schema":"synth.notify.hint.v1","type":"welcome","topic":"speech"})"));
    CHECK(!parse_notify_hint(R"({"schema":"synth.notify.hint.v1","type":"wake","topic":"dialogue"})"));
    // The catalog sync hint is a wake of its own topic; speech wakes keep theirs, and a near miss is ignored.
    const auto sync = parse_notify_frame(R"({"schema":"synth.notify.hint.v1","type":"wake","topic":"location_catalog.sync_requested"})");
    CHECK(sync && sync->kind == HintKind::wake && sync->topic == WakeTopic::location_catalog_sync);
    CHECK(parse_notify_frame(wake_frame) && parse_notify_frame(wake_frame)->topic == WakeTopic::speech);
    CHECK(!parse_notify_hint(R"({"schema":"synth.notify.hint.v1","type":"wake","topic":"location_catalog"})"));
    CHECK(!parse_notify_hint(R"({"schema":"synth.notify.hint.v1","type":"message_available","topic":"location_catalog.sync_requested","message_id":3})"));
    CHECK(!parse_notify_hint(R"({"schema":"synth.notify.hint.v2","type":"wake","topic":"speech"})"));
    CHECK(!parse_notify_hint(R"({"type":"wake","topic":"speech"})"));
    CHECK(!parse_notify_hint(R"(["wake"])"));
    CHECK(!parse_notify_hint("not json"));
    CHECK(!parse_notify_hint(""));
    CHECK(!parse_notify_hint(std::string(300, ' ') + wake_frame));

    // message_available names one queued message by id and nothing else.
    const std::string available = R"({"schema":"synth.notify.hint.v1","type":"message_available","message_id":123})";
    CHECK(parse_notify_hint(available) == HintKind::message_available);
    const auto frame = parse_notify_frame(available);
    CHECK(frame && frame->kind == HintKind::message_available && frame->message_id == 123);
    CHECK(parse_notify_frame(wake_frame) && parse_notify_frame(wake_frame)->message_id == 0);
    CHECK(!parse_notify_frame(R"({"schema":"synth.notify.hint.v1","type":"message_available"})"));
    CHECK(!parse_notify_frame(R"({"schema":"synth.notify.hint.v1","type":"message_available","message_id":0})"));
    CHECK(!parse_notify_frame(R"({"schema":"synth.notify.hint.v1","type":"message_available","message_id":-4})"));
    CHECK(!parse_notify_frame(R"({"schema":"synth.notify.hint.v1","type":"message_available","message_id":"7"})"));
    CHECK(!parse_notify_frame(R"({"schema":"synth.notify.hint.v1","type":"message_available","message_id":9007199254740992})"));
    CHECK(!parse_notify_frame(R"({"schema":"synth.notify.hint.v1","type":"message_available","message_id":7,"text":"hi"})"));
    CHECK(!parse_notify_frame(R"({"schema":"synth.notify.hint.v1","type":"message_available","message_id":7,"topic":"speech"})"));
    CHECK(!parse_notify_frame(R"({"schema":"synth.notify.hint.v1","type":"wake","topic":"speech","message_id":7})"));
    CHECK(!parse_notify_frame(R"({"schema":"synth.notify.hint.v1","type":"welcome","message_id":7})"));

    // A queued message polls at 250ms beside a live channel and quickly (100ms fallback) without one.
    WakeSignal signal;
    CHECK(signal.message_poll_interval() == std::chrono::milliseconds{100});
    signal.set_connected(true);
    CHECK(signal.message_poll_interval() == std::chrono::milliseconds{250});
    signal.set_connected(false);
    CHECK(signal.message_poll_interval() == std::chrono::milliseconds{100});
}

void test_wake_signal_ends_a_wait_and_is_never_lost() {
    WakeSignal signal;
    CHECK(!signal.connected());
    CHECK(signal.poll_interval() == 100ms);
    signal.set_connected(true);
    CHECK(signal.poll_interval() == 250ms);
    signal.set_connected(false);

    // Nothing arrives: the wait ends at its deadline, which is plain polling.
    const auto seen = signal.epoch();
    CHECK(!signal.wait_until(Clock::now() + 30ms, seen));
    // A hint that lands between reading the epoch and waiting is not lost.
    signal.notify();
    const auto start = Clock::now();
    CHECK(signal.wait_until(start + 5s, seen));
    CHECK(Clock::now() - start < 1s);
    // A hint from another thread ends a long wait early.
    const auto before = signal.epoch();
    std::thread sender{[&] {
        std::this_thread::sleep_for(20ms);
        signal.notify();
    }};
    const auto waited = Clock::now();
    CHECK(signal.wait_until(waited + 10s, before));
    CHECK(Clock::now() - waited < 2s);
    sender.join();
}

void test_a_hint_wakes_the_poll_through_the_channel() {
    FakeTransport transport;
    auto connection = std::make_shared<FakeConnection>();
    transport.queue(connection);
    WakeSignal signal;
    std::vector<std::string> logs;
    std::mutex log_mutex;
    NotifyChannel channel{transport, signal, [&](std::string_view line) {
        std::scoped_lock lock{log_mutex};
        logs.emplace_back(line);
    }};
    const auto seen = signal.epoch();
    channel.start("127.0.0.1", 8111);
    // A wake before the welcome is not trusted; the welcome itself wakes once (state may have changed while down).
    connection->push(wake_frame);
    connection->push(welcome_frame);
    CHECK(eventually([&] { return signal.connected(); }));
    CHECK(signal.epoch() == seen + 1);
    const auto after_welcome = signal.epoch();
    std::thread sender{[&] {
        std::this_thread::sleep_for(20ms);
        connection->push("not a hint");
        connection->push(wake_frame);
    }};
    const auto start = Clock::now();
    CHECK(signal.wait_until(start + 10s, after_welcome));
    CHECK(Clock::now() - start < 2s);
    sender.join();
    channel.stop();
    CHECK(!signal.connected());
    std::scoped_lock lock{log_mutex};
    CHECK(logs.empty()); // Connecting is silent; only an outage is reported.
}

void test_absent_channel_leaves_polling_unchanged() {
    FakeTransport transport; // Every connect fails: the server is old or the channel is not running.
    WakeSignal signal;
    std::atomic_int logged{};
    NotifyChannel channel{transport, signal, [&](std::string_view) { ++logged; }, {1ms, 4ms}};
    const auto seen = signal.epoch();
    channel.start("127.0.0.1", 8111);
    CHECK(eventually([&] { return transport.attempts().size() >= 4; }));
    CHECK(signal.epoch() == seen);
    CHECK(!signal.connected());
    CHECK(signal.poll_interval() == 100ms);
    CHECK(!signal.wait_until(Clock::now() + 20ms, seen)); // The poll sleeps its full interval, as before.
    CHECK(logged == 1);                                    // One line for the whole outage, not one per retry.
    const auto started = Clock::now();
    channel.stop();
    CHECK(Clock::now() - started < 2s);
}

void test_reconnect_backs_off_and_does_not_spin() {
    ReconnectBackoff backoff{20ms, 80ms};
    CHECK(backoff.next() == 20ms);
    CHECK(backoff.next() == 40ms);
    CHECK(backoff.next() == 80ms);
    CHECK(backoff.next() == 80ms);
    backoff.reset();
    CHECK(backoff.next() == 20ms);

    // A channel that is never reachable: each gap is at least the scheduled delay, and the attempts stay few.
    FakeTransport transport;
    WakeSignal signal;
    NotifyChannel channel{transport, signal, {}, {20ms, 80ms}};
    channel.start("127.0.0.1", 8111);
    std::this_thread::sleep_for(450ms);
    channel.stop();
    const auto attempts = transport.attempts();
    CHECK(attempts.size() >= 4 && attempts.size() <= 9);
    const std::chrono::milliseconds expected[] = {20ms, 40ms, 80ms, 80ms};
    for (std::size_t i = 0; i < 4; ++i) CHECK(attempts[i + 1] - attempts[i] >= expected[i] - 2ms);
}

void test_a_connection_that_never_welcomes_does_not_reset_the_backoff() {
    FakeTransport transport;
    for (int i = 0; i < 4; ++i) {
        auto connection = std::make_shared<FakeConnection>();
        connection->close_remote(); // Accepts, then closes without a welcome frame.
        transport.queue(connection);
    }
    WakeSignal signal;
    NotifyChannel channel{transport, signal, {}, {20ms, 80ms}};
    channel.start("127.0.0.1", 8111);
    CHECK(eventually([&] { return transport.attempts().size() >= 4; }));
    channel.stop();
    const auto attempts = transport.attempts();
    CHECK(attempts[1] - attempts[0] >= 18ms);
    CHECK(attempts[2] - attempts[1] >= 38ms);
    CHECK(attempts[3] - attempts[2] >= 78ms);
    CHECK(!signal.connected());
}

void test_a_dropped_channel_returns_to_plain_polling_and_reconnects() {
    FakeTransport transport;
    auto first = std::make_shared<FakeConnection>();
    auto second = std::make_shared<FakeConnection>();
    transport.queue(first);
    transport.queue(second);
    WakeSignal signal;
    std::atomic_int logged{};
    NotifyChannel channel{transport, signal, [&](std::string_view) { ++logged; }, {5ms, 20ms}};
    channel.start("127.0.0.1", 8111);
    first->push(welcome_frame);
    CHECK(eventually([&] { return signal.connected(); }));
    first->close_remote();
    CHECK(eventually([&] { return !signal.connected(); }));
    CHECK(signal.poll_interval() == 100ms); // Back to the short interval the moment the channel is gone.
    second->push(welcome_frame);
    CHECK(eventually([&] { return signal.connected(); }));
    CHECK(logged == 1); // The loss was reported once.
    channel.stop();
}

void test_stop_ends_a_blocked_receive_and_shutdown_refuses_restart() {
    FakeTransport transport;
    auto connection = std::make_shared<FakeConnection>();
    transport.queue(connection);
    WakeSignal signal;
    NotifyChannel channel{transport, signal, {}, {5ms, 20ms}};
    channel.start("127.0.0.1", 8111);
    connection->push(welcome_frame);
    CHECK(eventually([&] { return signal.connected(); }));
    const auto started = Clock::now();
    channel.stop(); // The thread is blocked in receive(); abort() must release it.
    CHECK(Clock::now() - started < 2s);
    CHECK(!signal.connected());
    channel.shutdown();
    const auto attempts = transport.attempts().size();
    channel.start("127.0.0.1", 8111);
    std::this_thread::sleep_for(30ms);
    CHECK(transport.attempts().size() == attempts);
}

const std::string rpc_token(64, 'a');
constexpr const char* hello_ack_frame = R"({"schema":"synth.rpc.v1","type":"hello_ack"})";
constexpr const char* ping_request_frame = R"({"schema":"synth.rpc.v1","type":"request","id":1,"method":"ping","params":{},"deadline_ms":2000})";

synth::json::Value empty_params() { return synth::json::Value{synth::json::Value::Object{}}; }

void test_rpc_frame_parsing_is_strict() {
    const auto request = parse_rpc_frame(ping_request_frame);
    CHECK(request && std::holds_alternative<RpcRequest>(*request));
    CHECK(std::get<RpcRequest>(*request).id == 1 && std::get<RpcRequest>(*request).method == "ping");
    CHECK(parse_rpc_frame(hello_ack_frame) && std::holds_alternative<RpcHelloAck>(*parse_rpc_frame(hello_ack_frame)));
    CHECK(!parse_rpc_frame(R"({"schema":"synth.rpc.v1","type":"request","id":7,"method":"game.console","params":{},"deadline_ms":2000})"));
    CHECK(!parse_rpc_frame(R"({"schema":"synth.rpc.v1","type":"request","id":0,"method":"ping","params":{},"deadline_ms":2000})"));
    CHECK(!parse_rpc_frame(R"({"schema":"synth.rpc.v1","type":"request","id":4294967296,"method":"ping","params":{},"deadline_ms":2000})"));
    CHECK(!parse_rpc_frame(R"({"schema":"synth.rpc.v1","type":"request","id":1,"method":"ping","params":{},"deadline_ms":99})"));
    CHECK(!parse_rpc_frame(R"({"schema":"synth.rpc.v1","type":"request","id":1,"method":"ping","params":[],"deadline_ms":2000})"));
    CHECK(!parse_rpc_frame(R"({"schema":"synth.rpc.v1","type":"request","id":1,"method":"ping","params":{},"deadline_ms":2000,"extra":1})"));
    CHECK(!parse_rpc_frame(R"({"schema":"synth.rpc.v1","type":"hello_ack","extra":1})"));
    CHECK(!parse_rpc_frame(R"({"schema":"synth.rpc.v2","type":"hello_ack"})"));
    CHECK(!parse_rpc_frame(welcome_frame));
    CHECK(!parse_rpc_frame(std::string(maximum_rpc_frame_bytes + 1, ' ')));
    CHECK(!parse_rpc_frame("not json"));
    CHECK(valid_rpc_token(rpc_token) && !valid_rpc_token("abc") && !valid_rpc_token(std::string(64, 'G')));
}

void test_rpc_answers_only_registered_methods_and_fails_closed() {
    const auto table = basic_rpc_methods({"0.1.0", "flat", "1.11.0"});
    const auto pong = table.handle("ping", empty_params());
    CHECK(pong.ok && pong.result.find("pong") && pong.result.find("pong")->as_bool());
    const auto info = table.handle("session.info", empty_params());
    CHECK(info.ok && info.result.find("runtime_variant")->as_string() == "flat");
    CHECK(synth::json::write(*info.result.find("methods")) == R"(["ping","session.info"])");
    CHECK(table.handle("ping", synth::json::Value{synth::json::Value::Object{{"x", 1}}}).error == "invalid_params");
    // Game-state methods are on the closed list but not registered: unavailable, never an attempt to read the game.
    CHECK(table.handle("inventory.player", empty_params()).error == "method_unavailable");
    CHECK(table.handle("world.nearby_items", empty_params()).error == "method_unavailable");
    CHECK(table.handle("not.a.method", empty_params()).error == "method_unavailable");
    RpcMethodTable throwing;
    throwing.add("ping", [](const synth::json::Value&) -> RpcResult { throw std::runtime_error{"boom"}; });
    throwing.add("shell", [](const synth::json::Value&) { return RpcResult::success(synth::json::Value::Object{}); }); // Not on the list: ignored.
    CHECK(throwing.handle("ping", empty_params()).error == "failed");
    CHECK(throwing.handle("shell", empty_params()).error == "method_unavailable");
    CHECK(rpc_response_frame(3, RpcResult::failure("busy")) == R"({"schema":"synth.rpc.v1","type":"response","id":3,"ok":false,"error":"busy"})");
}

void test_the_channel_binds_rpc_after_the_welcome_and_answers_requests() {
    FakeTransport transport;
    auto connection = std::make_shared<FakeConnection>();
    transport.queue(connection);
    WakeSignal signal;
    NotifyChannel channel{transport, signal};
    channel.set_rpc(RpcBinding{"session:flat:test", rpc_token, basic_rpc_methods({"0.1.0", "flat", "1.11.0"}).handler()});
    channel.start("127.0.0.1", 8111);
    // A request before the welcome and before the hello_ack is never answered.
    connection->push(ping_request_frame);
    connection->push(welcome_frame);
    CHECK(eventually([&] { return connection->sent().size() == 1; }));
    CHECK(connection->sent()[0] == std::string{R"({"schema":"synth.rpc.v1","type":"hello","session_id":"session:flat:test","token":")"} + rpc_token + R"("})");
    connection->push(ping_request_frame);
    std::this_thread::sleep_for(30ms);
    CHECK(connection->sent().size() == 1); // Not ready until the server acknowledged the hello.
    connection->push(hello_ack_frame);
    connection->push(R"({"schema":"synth.rpc.v1","type":"request","id":3,"method":"ping","params":{},"deadline_ms":2000})");
    connection->push(R"({"schema":"synth.rpc.v1","type":"request","id":4,"method":"inventory.player","params":{},"deadline_ms":2000})");
    connection->push(R"({"schema":"synth.rpc.v1","type":"request","id":5,"method":"shell","params":{},"deadline_ms":2000})"); // Malformed: ignored.
    CHECK(eventually([&] { return connection->sent().size() == 3; }));
    CHECK(connection->sent()[1] == R"({"schema":"synth.rpc.v1","type":"response","id":3,"ok":true,"result":{"pong":true}})");
    CHECK(connection->sent()[2] == R"({"schema":"synth.rpc.v1","type":"response","id":4,"ok":false,"error":"method_unavailable"})");
    // Wake hints keep working on the same connection.
    const auto seen = signal.epoch();
    connection->push(wake_frame);
    CHECK(signal.wait_until(Clock::now() + 3s, seen));
    channel.stop();
}

void test_without_a_binding_the_channel_never_sends() {
    FakeTransport transport;
    auto connection = std::make_shared<FakeConnection>();
    transport.queue(connection);
    WakeSignal signal;
    NotifyChannel channel{transport, signal};
    channel.start("127.0.0.1", 8111);
    connection->push(welcome_frame);
    CHECK(eventually([&] { return signal.connected(); }));
    connection->push(hello_ack_frame);
    connection->push(ping_request_frame);
    std::this_thread::sleep_for(30ms);
    CHECK(connection->sent().empty());
    // Binding after the fact drops the connection (the caller starts it again).
    channel.set_rpc(RpcBinding{"s", rpc_token, {}});
    CHECK(eventually([&] { return !signal.connected(); }));
    channel.shutdown();
}


// ---- Game reads (game_rpc_reads.hpp) ----

namespace core = synth::core;
using synth::json::Value;

const core::WorldPose rpc_pose{{}, core::UnitVector3::from({1, 0, 0}), core::UnitVector3::from({0, 0, 1})};

core::InventoryItemSnapshot item(std::uint32_t form_id, std::string name, std::uint32_t count = 1) {
    return {form_id, "Fallout4.esm", std::move(name), count, 10, 1.5, 43, false};
}

core::ActorSnapshot carrying(std::uint32_t form_id, std::string name, std::vector<core::InventoryItemSnapshot> items,
                             std::string observation = "complete") {
    return core::ActorSnapshot{form_id, std::move(name), {}, "Fallout4.esm", "save-a"}.with_inventory(std::move(items),
                                                                                                         std::move(observation));
}

std::shared_ptr<const core::RuntimeSnapshot> rpc_scene(RuntimeVariant variant, core::ActorSnapshot player,
                                                       std::vector<core::ActorSnapshot> actors = {}) {
    core::QuestSnapshot quest{0x0001ED97, "Fallout4.esm", "Out of Time", "MQ102", 10, 1, {"Go to Sanctuary"}, "complete", true};
    core::NearbyItemSnapshot near{0x0010C2A1, 0x0004835D, 0x0000003C, std::nullopt, "Fallout4.esm", "Fallout4.esm",
                                  "10mm Pistol", {}, 212.5, 4.2, 1, 53, 43, false, true, false};
    core::NearbyItemSnapshot far = near;
    far.reference_id = 0x0010C2A2;
    far.distance = 3000.0;
    std::optional<core::TimedPose> hmd;
    if (variant == RuntimeVariant::vr) hmd.emplace(rpc_pose, core::SnapshotClock::now(), std::chrono::milliseconds{50}, 1);
    return std::make_shared<const core::RuntimeSnapshot>(
        Game::fallout4, variant, RuntimeGeneration::from_value(1), 1, core::SnapshotClock::now(), rpc_pose, hmd, std::nullopt,
        std::nullopt, std::move(player), std::move(actors), 42, std::nullopt, std::vector<core::LoadedPlugin>{},
        std::vector<core::QuestSnapshot>{quest}, std::vector<core::NearbyItemSnapshot>{near, far},
        std::vector<core::PointOfInterestSnapshot>{}, "complete", "complete", std::string{}, "complete");
}

// A reader that answers every read with one fixed capture and records what it was asked.
struct FixedReader {
    std::shared_ptr<const core::RuntimeSnapshot> scene;
    std::shared_ptr<std::vector<GameRead>> asked = std::make_shared<std::vector<GameRead>>();
    GameReader reader() const {
        return [scene = scene, asked = asked](GameRead read, std::uint32_t, std::chrono::milliseconds) {
            asked->push_back(read);
            return GameReadOutcome{GameReadStatus::ok, scene};
        };
    }
};

Value params(Value::Object members) { return Value{std::move(members)}; }

void test_session_info_lists_every_registered_method() {
    GameStateProbe probe;
    FixedReader fixed{rpc_scene(RuntimeVariant::flat, carrying(0x14, "Player", {}))};
    const auto table = game_rpc_methods({"0.1.0", "flat", "1.11.0"}, {"session:flat:a", fixed.reader(), &probe, {}});
    const auto info = table.handle("session.info", empty_params());
    CHECK(info.ok);
    CHECK(synth::json::write(*info.result.find("methods")) ==
          R"(["actor.inventory","game.state","inventory.player","ping","quests.active","session.info","world.nearby_items"])");
    // Without a reader only the methods that need no game thread are registered (and listed).
    const auto bare = game_rpc_methods({"0.1.0", "vr", "1.2.72"}, {"session:vr:a", {}, &probe, {}});
    CHECK(synth::json::write(*bare.handle("session.info", empty_params()).result.find("methods")) == R"(["game.state","ping","session.info"])");
    CHECK(bare.handle("inventory.player", empty_params()).error == "method_unavailable");
}

void test_each_game_read_answers_its_closed_shape() {
    const auto player = carrying(0x14, "Player", {item(0x0000000F, "Bottle Cap", 412), item(0x0004835D, "10mm Pistol")});
    const auto piper = carrying(0x0001A4D7, "Piper", {item(0x0004835D, "10mm Pistol")});
    FixedReader fixed{rpc_scene(RuntimeVariant::flat, player, {piper})};
    bool tracking = true;
    const auto table = game_rpc_methods({"0.1.0", "flat", "1.11.0"},
                                        {"session:flat:a", fixed.reader(), nullptr, [&] { return tracking; }});

    const auto inventory = table.handle("inventory.player", empty_params());
    CHECK(inventory.ok && synth::json::write(inventory.result) ==
          R"({"items":[{"form_id":"0x0000000F","origin_plugin":"Fallout4.esm","display_name":"Bottle Cap","count":412,"value":10,"weight":1.5,"form_type":43,"equipped":false},{"form_id":"0x0004835D","origin_plugin":"Fallout4.esm","display_name":"10mm Pistol","count":1,"value":10,"weight":1.5,"form_type":43,"equipped":false}],"inventory_observation":"complete","caps":412,"truncated":false})");
    CHECK(fixed.asked->back() == GameRead::player_inventory);
    CHECK(table.handle("inventory.player", params({{"x", std::uint64_t{1}}})).error == "invalid_params");

    const auto nearby = table.handle("world.nearby_items", params({{"radius", std::uint64_t{1500}}, {"limit", std::uint64_t{12}}}));
    CHECK(nearby.ok && nearby.result.find("items")->as_array().size() == 1); // The far item is outside the radius.
    CHECK(nearby.result.find("items")->as_array()[0].find("reference_id")->as_string() == "0x0010C2A1");
    CHECK(nearby.result.find("nearby_items_observation")->as_string() == "complete" && !nearby.result.find("truncated")->as_bool());
    const auto limited = table.handle("world.nearby_items", params({{"limit", std::uint64_t{1}}}));
    CHECK(limited.ok && limited.result.find("truncated")->as_bool() &&
          limited.result.find("nearby_items_observation")->as_string() == "partial");
    CHECK(table.handle("world.nearby_items", params({{"limit", std::uint64_t{51}}})).error == "invalid_params");
    CHECK(table.handle("world.nearby_items", params({{"radius", std::int64_t{-1}}})).error == "invalid_params");
    CHECK(table.handle("world.nearby_items", params({{"console", "kill"}})).error == "invalid_params");

    const auto quests = table.handle("quests.active", params({{"playthrough_id", "save-a"}, {"request_id", "req-42"}}));
    CHECK(quests.ok && quests.result.find("session_id")->as_string() == "session:flat:a");
    CHECK(quests.result.find("playthrough_id")->as_string() == "save-a" && quests.result.find("request_id")->as_string() == "req-42");
    CHECK(quests.result.find("quests")->as_array()[0].find("tracked")->as_bool());
    tracking = false;
    CHECK(!table.handle("quests.active", empty_params()).result.find("quests")->as_array()[0].find("tracked"));
    CHECK(!table.handle("quests.active", empty_params()).result.find("request_id"));
    CHECK(table.handle("quests.active", params({{"playthrough_id", "save-b"}})).error == "failed"); // Another playthrough.
    CHECK(table.handle("quests.active", params({{"playthrough_id", ""}})).error == "invalid_params");

    const auto actor = table.handle("actor.inventory", params({{"form_id", "0x0001A4D7"}, {"origin_plugin", "Fallout4.esm"},
                                                               {"playthrough_id", "save-a"}, {"request_id", "req-43"}}));
    CHECK(actor.ok && fixed.asked->back() == GameRead::actor);
    CHECK(synth::json::write(*actor.result.find("actor")) ==
          R"({"form_id":"0x0001A4D7","origin_plugin":"Fallout4.esm","playthrough_id":"save-a","display_name":"Piper"})");
    CHECK(actor.result.find("items")->as_array().size() == 1 && !actor.result.find("caps") &&
          actor.result.find("request_id")->as_string() == "req-43");
    CHECK(table.handle("actor.inventory", params({{"form_id", "0x0001A4D7"}, {"origin_plugin", "Fallout4.esm"},
                                                  {"playthrough_id", "save-b"}})).error == "failed");
    CHECK(table.handle("actor.inventory", params({{"form_id", "0x0001a4d7"}, {"origin_plugin", "Fallout4.esm"},
                                                  {"playthrough_id", "save-a"}})).error == "invalid_params");
    CHECK(table.handle("actor.inventory", params({{"form_id", "0x0001A4D7"}, {"origin_plugin", "Fallout4.esm"}})).error ==
          "invalid_params");
    CHECK(table.handle("actor.inventory", params({{"form_id", "0x0001A4D7"}, {"origin_plugin", "Fallout4.esm"},
                                                  {"playthrough_id", "save-a"}, {"console", "kill"}})).error == "invalid_params");
    const auto self = table.handle("actor.inventory", params({{"form_id", "0x00000014"}, {"origin_plugin", "Fallout4.esm"},
                                                              {"playthrough_id", "save-a"}}));
    CHECK(self.ok && fixed.asked->back() == GameRead::player_inventory && self.result.find("caps")->as_uint64() == 412);

    // An unobserved inventory is reported as such, never as an empty one.
    FixedReader menu{rpc_scene(RuntimeVariant::flat, core::ActorSnapshot{0x14, "Player", {}, "Fallout4.esm", "save-a"})};
    const auto unobserved = game_rpc_methods({"0.1.0", "flat", "1.11.0"}, {"s", menu.reader(), nullptr, {}})
                                .handle("inventory.player", empty_params());
    CHECK(unobserved.ok && unobserved.result.find("inventory_observation")->as_string() == "unavailable" &&
          unobserved.result.find("items")->as_array().empty());
}

void test_results_fit_one_frame_and_vr_keeps_32_items() {
    std::vector<core::InventoryItemSnapshot> many;
    for (std::uint32_t index = 1; index <= 512; ++index) many.push_back(item(0x00100000 + index, std::string(200, 'n')));
    FixedReader flat{rpc_scene(RuntimeVariant::flat, carrying(0x14, "Player", many))};
    const auto flat_result = game_rpc_methods({"0.1.0", "flat", "1.11.0"}, {"s", flat.reader(), nullptr, {}})
                                 .handle("inventory.player", empty_params());
    CHECK(flat_result.ok && flat_result.result.find("truncated")->as_bool());
    CHECK(flat_result.result.find("inventory_observation")->as_string() == "partial");
    const auto kept = flat_result.result.find("items")->as_array().size();
    CHECK(kept > 10 && kept < 512);
    CHECK(rpc_response_frame(4'294'967'295U, flat_result).size() <= maximum_rpc_frame_bytes);

    std::vector<core::InventoryItemSnapshot> forty;
    for (std::uint32_t index = 1; index <= 40; ++index) forty.push_back(item(0x00200000 + index, "Stimpak"));
    FixedReader vr{rpc_scene(RuntimeVariant::vr, carrying(0x14, "Player", forty))};
    const auto vr_result = game_rpc_methods({"0.1.0", "vr", "1.2.72"}, {"s", vr.reader(), nullptr, {}})
                               .handle("inventory.player", empty_params());
    CHECK(vr_result.ok && vr_result.result.find("items")->as_array().size() == 32 && vr_result.result.find("truncated")->as_bool());
    std::vector<core::InventoryItemSnapshot> small(forty.begin(), forty.begin() + 32);
    FixedReader vr_small{rpc_scene(RuntimeVariant::vr, carrying(0x14, "Player", small))};
    CHECK(!game_rpc_methods({"0.1.0", "vr", "1.2.72"}, {"s", vr_small.reader(), nullptr, {}})
               .handle("inventory.player", empty_params())
               .result.find("truncated")
               ->as_bool());
}

// Runs one call on a separate "channel" thread and reports the outcome and how long the channel thread was held.
struct ChannelCall {
    RpcResult result = RpcResult::failure("failed");
    Clock::duration took{};
    std::thread thread;

    ChannelCall(const RpcMethodTable& table, std::chrono::milliseconds deadline) {
        thread = std::thread{[this, &table, deadline] {
            const auto started = Clock::now();
            result = table.handle("inventory.player", empty_params(), deadline);
            took = Clock::now() - started;
        }};
    }
    ChannelCall(const ChannelCall&) = delete;
    ChannelCall& operator=(const ChannelCall&) = delete;
    ~ChannelCall() {
        if (thread.joinable()) thread.join();
    }
    void join() { thread.join(); }
};

void test_game_reads_wait_on_the_game_thread_at_most_the_deadline() {
    using synth::runtime::DispatchResult;
    using synth::runtime::FakeFalloutRuntime;
    using synth::runtime::GameThreadDispatcher;
    FakeFalloutRuntime fallout{RuntimeVariant::flat}; // This thread is the game thread.
    GameThreadDispatcher dispatcher{fallout, 2};
    std::atomic_bool stopping{false};
    const auto table = game_rpc_methods(
        {"0.1.0", "flat", "1.11.0"},
        {"s", dispatched_game_reader(dispatcher, [&] { return fallout.generation(); }, [&] { return stopping.load(); },
                                     RuntimeVariant::flat),
         nullptr, {}});

    {   // The game thread never drains: the read answers busy just before the deadline instead of holding the channel thread.
        ChannelCall call{table, 200ms};
        call.join();
        CHECK(call.result.error == "busy" && call.took < 200ms && call.took >= 100ms);
    }
    (void)dispatcher.drain(); // The late capture runs and is dropped: nobody waits for it any more.

    {   // The game thread drains while the channel thread waits: the capture comes back.
        ChannelCall call{table, 2'000ms};
        const auto until = Clock::now() + 2s;
        while (dispatcher.health().pending == 0 && Clock::now() < until) std::this_thread::sleep_for(1ms);
        CHECK(dispatcher.drain() == 1);
        call.join();
        CHECK(call.result.ok && call.result.result.find("inventory_observation"));
    }

    // A full queue is busy at once; a stale generation and a stopping session fail at once.
    CHECK(dispatcher.try_enqueue(fallout.generation(), [](synth::runtime::IFalloutRuntime&) {}) == DispatchResult::accepted);
    CHECK(dispatcher.try_enqueue(fallout.generation(), [](synth::runtime::IFalloutRuntime&) {}) == DispatchResult::accepted);
    {
        ChannelCall call{table, 2'000ms};
        call.join();
        CHECK(call.result.error == "busy" && call.took < 100ms);
    }
    (void)dispatcher.drain();
    const auto stale = game_rpc_methods(
        {"0.1.0", "flat", "1.11.0"},
        {"s", dispatched_game_reader(dispatcher, [] { return RuntimeGeneration::from_value(99); }, {}, RuntimeVariant::flat),
         nullptr, {}});
    CHECK(stale.handle("inventory.player", empty_params(), 2'000ms).error == "failed");
    stopping = true;
    {
        ChannelCall call{table, 2'000ms};
        call.join();
        CHECK(call.result.error == "failed" && call.took < 100ms);
    }
    CHECK(dispatcher.health().pending == 0);
}

void test_game_state_answers_without_the_game_thread() {
    GameStateProbe probe;
    const auto table = game_rpc_methods({"0.1.0", "flat", "1.11.0"}, {"s", {}, &probe, {}});
    const auto state = [&] { return table.handle("game.state", empty_params()).result; };
    CHECK(state().find("state")->as_string() == "paused"); // No frame seen yet.
    probe.observe_frame(GameStateProbe::Clock::now(), false, false);
    CHECK(state().find("state")->as_string() == "running" && !state().find("menu_open")->as_bool());
    CHECK(state().find("frame_age_ms")->as_uint64() < 1'000);
    probe.observe_frame(GameStateProbe::Clock::now(), true, false);
    CHECK(state().find("state")->as_string() == "paused" && state().find("menu_open")->as_bool());
    probe.observe_frame(GameStateProbe::Clock::now(), false, true); // SYNTH's own menu pause.
    CHECK(state().find("state")->as_string() == "paused" && !state().find("menu_open")->as_bool());
    probe.observe_frame(GameStateProbe::Clock::now() - 3s, false, false); // The game thread stopped running frames.
    CHECK(state().find("state")->as_string() == "paused" && state().find("frame_age_ms")->as_uint64() >= 2'000);
    CHECK(table.handle("game.state", params({{"verbose", true}})).error == "invalid_params");
}

void test_a_slow_game_read_never_stops_wake_hints() {
    FakeTransport transport;
    auto connection = std::make_shared<FakeConnection>();
    transport.queue(connection);
    WakeSignal signal;
    NotifyChannel channel{transport, signal};
    // A reader whose game thread never answers: it holds the channel thread for at most the deadline.
    GameReader stuck = [](GameRead, std::uint32_t, std::chrono::milliseconds deadline) {
        std::this_thread::sleep_for(deadline - 20ms);
        return GameReadOutcome{GameReadStatus::busy, nullptr};
    };
    channel.set_rpc(RpcBinding{"session:flat:test", rpc_token,
                               game_rpc_methods({"0.1.0", "flat", "1.11.0"}, {"session:flat:test", stuck, nullptr, {}}).handler()});
    channel.start("127.0.0.1", 8111);
    connection->push(welcome_frame);
    CHECK(eventually([&] { return connection->sent().size() == 1; }));
    connection->push(hello_ack_frame);
    connection->push(R"({"schema":"synth.rpc.v1","type":"request","id":9,"method":"inventory.player","params":{},"deadline_ms":200})");
    const auto seen = signal.epoch();
    connection->push(wake_frame);
    CHECK(signal.wait_until(Clock::now() + 2s, seen)); // Handled right after the read gave up.
    CHECK(eventually([&] { return connection->sent().size() == 2; }));
    CHECK(connection->sent()[1] == R"({"schema":"synth.rpc.v1","type":"response","id":9,"ok":false,"error":"busy"})");
    channel.stop();
}

void test_actor_perception_keeps_the_eye_cone_and_answers_flat_only() {
    using synth::NpcPerception;
    const NpcPerception::Point eye{0, 0, 0};
    const auto ahead = NpcPerception::place(eye, 0.0, {0, 500, 0}, 110, 2048);
    CHECK(ahead && ahead->bearing == "ahead" && ahead->height == "level" && ahead->distance == 500.0);
    CHECK(NpcPerception::place(eye, 0.0, {300, 300, 0}, 110, 2048)->bearing == "right");        // 45 degrees clockwise.
    CHECK(NpcPerception::place(eye, 0.0, {-200, 500, 0}, 110, 2048)->bearing == "ahead_left");  // About 22 degrees.
    CHECK(NpcPerception::place(eye, 0.0, {0, 500, 300}, 110, 2048)->height == "above");
    CHECK(!NpcPerception::place(eye, 0.0, {0, -500, 0}, 110, 2048));                              // Behind.
    CHECK(!NpcPerception::place(eye, 0.0, {500, 100, 0}, 110, 2048));                             // 79 degrees: outside.
    CHECK(!NpcPerception::place(eye, 0.0, {0, 3000, 0}, 110, 2048));                              // Out of range.
    // Facing east (yaw pi/2), a target to the east is ahead.
    CHECK(NpcPerception::place(eye, 1.5707963, {800, 0, 0}, 110, 2048)->bearing == "ahead");
    CHECK(NpcPerception::cleanName("  Iron\x01 <b>Sword</b>  ") == "Iron bSword/b");
    CHECK(NpcPerception::cleanName(std::string(100, 'x')).size() == NpcPerception::MAX_NAME);

    NpcPerception::Scan scan{0x0001A4D7, "Fallout4.esm", "playthrough-7f3a", "Piper", {}, false, false, 110, 2048};
    scan.tags.push_back({"door", "Diamond City Market", "right", "level", 740, {"locked"}, 0, {}});
    scan.tags.push_back({"person", "Nate", "ahead", "level", 210.5, {"player"}, 0x14, "Fallout4.esm"});
    scan.tags.push_back({"item", "10mm Pistol", "ahead_left", "below", 96, {"in_reach"}, 0, {}});
    NpcPerception::finish(scan);
    CHECK(scan.tags[0].displayName == "10mm Pistol" && !scan.truncated);
    auto many = scan;
    for (int index = 0; index < 30; ++index) many.tags.push_back({"item", "Can", "ahead", "level", 1000.0 + index, {}, 0, {}});
    NpcPerception::finish(many);
    CHECK(many.tags.size() == NpcPerception::MAX_TAGS && many.truncated);

    std::vector<GameRead> asked;
    GameReader reader = [&](GameRead read, std::uint32_t form_id, std::chrono::milliseconds) {
        asked.push_back(read);
        if (form_id != scan.formId) return GameReadOutcome{GameReadStatus::failed, nullptr};
        return GameReadOutcome{GameReadStatus::ok, nullptr, scan};
    };
    const auto table = game_rpc_methods({"0.1.0", "flat", "1.11.0"}, {"s", reader, nullptr, {}, true});
    const auto args = [](std::string form, std::string plugin) {
        return params({{"form_id", std::move(form)}, {"origin_plugin", std::move(plugin)}, {"playthrough_id", "playthrough-7f3a"},
                       {"request_id", "req-44"}});
    };
    const auto seen = table.handle("actor.perception", args("0x0001A4D7", "Fallout4.esm"));
    CHECK(seen.ok && asked.back() == GameRead::perception);
    // The same result as protocol/v2/fixtures/notify/valid/rpc-response-actor-perception.json.
    CHECK(synth::json::write(seen.result) ==
          R"({"actor":{"form_id":"0x0001A4D7","origin_plugin":"Fallout4.esm","playthrough_id":"playthrough-7f3a","display_name":"Piper"},"tags":[{"kind":"item","display_name":"10mm Pistol","bearing":"ahead_left","distance":96,"height":"below","flags":["in_reach"]},{"kind":"person","display_name":"Nate","bearing":"ahead","distance":210.5,"height":"level","flags":["player"],"form_id":"0x00000014","origin_plugin":"Fallout4.esm"},{"kind":"door","display_name":"Diamond City Market","bearing":"right","distance":740,"height":"level","flags":["locked"]}],"perception_observation":"complete","fov_degrees":110,"range":2048,"truncated":false,"request_id":"req-44"})");
    CHECK(table.handle("actor.perception", args("0x0001A4D7", "SYNTH.esp")).error == "failed");      // Another actor.
    CHECK(table.handle("actor.perception", args("0x00000099", "Fallout4.esm")).error == "failed");    // Not loaded.
    CHECK(table.handle("actor.perception", args("0x00000014", "Fallout4.esm")).error == "invalid_params"); // Never the player.
    CHECK(table.handle("actor.perception", params({{"form_id", "0x0001A4D7"}, {"origin_plugin", "Fallout4.esm"},
                                                   {"playthrough_id", "playthrough-7f3a"}, {"radius", std::uint64_t{9}}}))
              .error == "invalid_params");
    // VR (or any session without the scan) neither lists nor answers the method.
    const auto vr = game_rpc_methods({"0.1.0", "vr", "1.2.72"}, {"s", reader, nullptr, {}, false});
    CHECK(vr.handle("actor.perception", args("0x0001A4D7", "Fallout4.esm")).error == "method_unavailable");
    CHECK(synth::json::write(*vr.handle("session.info", empty_params()).result.find("methods")).find("actor.perception") ==
          std::string::npos);
}

void test_p2_c2_http_origin_patch_and_plugin_client() {
    using namespace synth;
    using namespace synth::client;

    // 1. HttpMethod::patch and delete_ names + server_origin_from_base_url.
    CHECK(http_method_name(HttpMethod::get) == "GET");
    CHECK(http_method_name(HttpMethod::post) == "POST");
    CHECK(http_method_name(HttpMethod::put) == "PUT");
    CHECK(http_method_name(HttpMethod::patch) == "PATCH");
    CHECK(http_method_name(HttpMethod::delete_) == "DELETE");

    CHECK(server_origin_from_base_url("http://127.0.0.1:8110/synth/") == "http://127.0.0.1:8110");
    CHECK(server_origin_from_base_url("http://example.com:80/synth/") == "http://example.com");
    CHECK(server_origin_from_base_url("https://example.com:443/synth/") == "https://example.com");
    CHECK(server_origin_from_base_url("https://SYNTH.Local:8443/synth/") == "https://synth.local:8443");
    CHECK(server_origin_from_base_url("http://[::1]:8110/synth/") == "http://[::1]:8110");
    CHECK(server_origin_from_base_url("https://[::1]:443/synth/") == "https://[::1]");
    CHECK(server_origin_from_base_url("http://user:pass@127.0.0.1:8110/synth/").empty());
    CHECK(server_origin_from_base_url("ftp://127.0.0.1:8110/synth/").empty());
    CHECK(server_origin_from_base_url("http://127.0.0.1:0/synth/").empty());
    CHECK(server_origin_from_base_url("http://127.0.0.1:70000/synth/").empty());

    // 2. Wake topic extensions.settings_changed parse & WakeSignal counter.
    {
        const auto wake = transport::parse_notify_frame(
            R"({"schema":"synth.notify.hint.v1","type":"wake","topic":"extensions.settings_changed"})");
        CHECK(wake.has_value() && wake->kind == transport::HintKind::wake &&
              wake->topic == transport::WakeTopic::extensions_settings_changed);
        CHECK(!transport::parse_notify_frame(
            R"({"schema":"synth.notify.hint.v1","type":"wake","topic":"extensions.settings_changed","extra":1})").has_value());
        transport::WakeSignal signal;
        CHECK(signal.plugin_settings_refresh_requests() == 0);
        signal.request_plugin_settings_refresh();
        CHECK(signal.plugin_settings_refresh_requests() == 1);
    }

    // 3. PluginSettingsClient strict id validation & endpoints via FakeHttpTransport.
    CHECK(PluginSettingsClient::is_valid_plugin_id("a"));
    CHECK(PluginSettingsClient::is_valid_plugin_id("my-plugin-2"));
    CHECK(!PluginSettingsClient::is_valid_plugin_id(""));
    CHECK(!PluginSettingsClient::is_valid_plugin_id("My-Plugin"));
    CHECK(!PluginSettingsClient::is_valid_plugin_id("-bad"));
    CHECK(!PluginSettingsClient::is_valid_plugin_id("bad-"));
    CHECK(!PluginSettingsClient::is_valid_plugin_id("bad--id"));
    CHECK(!PluginSettingsClient::is_valid_plugin_id("bad/id"));
    CHECK(!PluginSettingsClient::is_valid_plugin_id("../escape"));
    CHECK(!PluginSettingsClient::is_valid_plugin_id(std::string(65, 'a')));
    CHECK(PluginSettingsClient::plugin_id_to_snake("my-cool-plugin") == "my_cool_plugin");

    FakeHttpServer server;
    FakeHttpTransport transport{server};

    // Invalid id refused before sending.
    CHECK(PluginSettingsClient::get_settings(transport, "../bad").invalid_argument);
    CHECK(PluginSettingsClient::set_enabled(transport, "BAD", true).invalid_argument);
    CHECK(PluginSettingsClient::patch_settings(transport, "bad..id", json::Value{json::Value::Object{}}).invalid_argument);
    CHECK(server.requests().empty());

    // GET summary
    server.enqueue({FakeScenarioKind::respond, {200, "application/json", R"({"ok":true,"plugins":[]})"}});
    const auto sum = PluginSettingsClient::get_summaries(transport);
    CHECK(sum.ok());
    CHECK(server.requests().back().method == HttpMethod::get);
    CHECK(server.requests().back().target == "/api/v1/extensions?fields=summary");
    CHECK(server.requests().back().request_marker == "plugins");
    CHECK(server.requests().back().send_server_origin);
    CHECK(!server.requests().back().secret_body);

    // GET sync
    server.enqueue({FakeScenarioKind::respond, {200, "application/json", R"({"ok":true,"plugins":[],"status":{},"settings":{}})"}});
    CHECK(PluginSettingsClient::get_sync_snapshot(transport).ok());
    CHECK(server.requests().back().target == "/api/v1/extensions?fields=sync");

    // GET settings?for=game
    server.enqueue({FakeScenarioKind::respond, {200, "application/json", R"({"ok":true,"plugin":{"id":"demo"},"sections":[],"connectors":{}})"}});
    CHECK(PluginSettingsClient::get_settings(transport, "demo").ok());
    CHECK(server.requests().back().target == "/api/v1/extensions/demo/settings?for=game");

    // PATCH settings?for=game sets secret_body = true, method = patch, Origin & X-Synth-Request: plugins.
    json::Value::Object patch;
    patch.emplace_back("api_key", std::string{"super-secret"});
    patch.emplace_back("limit", std::int64_t{42});
    server.enqueue({FakeScenarioKind::respond, {200, "application/json", R"({"ok":true,"plugin":{"id":"demo"},"sections":[],"connectors":{},"changed":["api_key","limit"]})"}});
    const auto patched = PluginSettingsClient::patch_settings(transport, "demo", json::Value{std::move(patch)});
    CHECK(patched.ok() && patched.secret_body);
    CHECK(server.requests().back().method == HttpMethod::patch);
    CHECK(server.requests().back().target == "/api/v1/extensions/demo/settings?for=game");
    CHECK(server.requests().back().content_type == "application/json");
    CHECK(server.requests().back().request_marker == "plugins");
    CHECK(server.requests().back().send_server_origin);
    CHECK(server.requests().back().secret_body);

    // Oversized PATCH (> 64 KiB) rejected locally without sending.
    const auto count_before = server.requests().size();
    json::Value::Object huge;
    huge.emplace_back("blob", std::string(70000, 'x'));
    const auto oversized_patch = PluginSettingsClient::patch_settings(transport, "demo", json::Value{std::move(huge)});
    CHECK(oversized_patch.invalid_argument && oversized_patch.secret_body);
    CHECK(server.requests().size() == count_before);

    // POST enable / disable / scan
    server.enqueue({FakeScenarioKind::respond, {200, "application/json", R"({"ok":true,"plugin":{"id":"demo","enabled":true,"state":"enabled"}})"}});
    CHECK(PluginSettingsClient::set_enabled(transport, "demo", true).ok());
    CHECK(server.requests().back().method == HttpMethod::post);
    CHECK(server.requests().back().target == "/api/v1/extensions/demo/enable");
    CHECK(server.requests().back().body == "{}");

    server.enqueue({FakeScenarioKind::respond, {200, "application/json", R"({"ok":true,"plugin":{"id":"demo","enabled":false,"state":"disabled"}})"}});
    CHECK(PluginSettingsClient::set_enabled(transport, "demo", false).ok());
    CHECK(server.requests().back().target == "/api/v1/extensions/demo/disable");

    server.enqueue({FakeScenarioKind::respond, {200, "application/json", R"({"ok":true,"scanned":{},"plugins":[]})"}});
    CHECK(PluginSettingsClient::scan(transport).ok());
    CHECK(server.requests().back().target == "/api/v1/extensions/scan");
    CHECK(server.requests().back().body == "{}");

    // Oversized response rejected by bounded response guard.
    server.enqueue({FakeScenarioKind::oversized, {}, PluginSettingsClient::kMaxSummaryBytes + 1});
    const auto too_big = PluginSettingsClient::get_summaries(transport);
    CHECK(!too_big.ok() && too_big.transport_failure == TransportFailure::response_too_large);
}

#if defined(_WIN32)
void test_winhttp_direct_menu_request_gate() {
    using synth::client::HttpMethod;
    using synth::client::HttpRequest;
    using synth::client::WinHttpTransport;

    const auto base_request = [](std::string target, std::size_t body_bytes,
                                 std::uint32_t timeout_ms, std::size_t max_response_bytes) {
        HttpRequest req;
        req.method = HttpMethod::post;
        req.target = std::move(target);
        req.content_type = "application/json";
        req.accept = "application/json";
        req.body = std::string(body_bytes, 'x');
        req.timeout_ms = timeout_ms;
        req.maximum_response_bytes = max_response_bytes;
        return req;
    };

    // P0 #1: POST /api/v1/character/creator must pass the real WinHttpTransport validation gate
    // up to 40960 B body, 10000 ms timeout, and 262144 B response cap.
    CHECK(WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/character/creator", 64, 10000, 262144)));
    CHECK(WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/character/creator", 40960, 10000, 262144)));
    CHECK(!WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/character/creator", 40961, 10000, 262144)));
    CHECK(!WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/character/creator", 64, 10001, 262144)));
    CHECK(!WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/character/creator", 64, 10000, 262145)));
    CHECK(!WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/character/creator", 0, 10000, 262144)));
    auto wrong_method = base_request("/api/v1/character/creator", 64, 10000, 262144);
    wrong_method.method = HttpMethod::get;
    CHECK(!WinHttpTransport::allows_direct_menu_request(wrong_method));

    // P0 #1: POST /api/v1/context/exchange must allow bodies up to 2048 B (matching synth_client & exchange.php).
    CHECK(WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/context/exchange", 1024, 8000, 2048)));
    CHECK(WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/context/exchange", 1500, 8000, 2048)));
    CHECK(WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/context/exchange", 2048, 8000, 2048)));
    CHECK(!WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/context/exchange", 2049, 8000, 2048)));
    CHECK(!WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/context/exchange", 1024, 8001, 2048)));

    // Unlisted route stays blocked at the wire gate.
    CHECK(!WinHttpTransport::allows_direct_menu_request(
        base_request("/api/v1/character/unknown", 64, 8000, 16384)));
}
#endif

}  // namespace

int main() {
    try {
        test_flat_and_vr_correlation();
        test_malformed_order_and_duplicates();
        test_output_after_terminal_and_exactly_once();
        test_stale_generations_and_mismatches();
        test_cancellation();
        test_line_and_stream_limits();
        test_superseded_turns_and_response_generation();
        test_value_validation();
        test_notify_hint_parsing();
        test_wake_signal_ends_a_wait_and_is_never_lost();
        test_a_hint_wakes_the_poll_through_the_channel();
        test_absent_channel_leaves_polling_unchanged();
        test_reconnect_backs_off_and_does_not_spin();
        test_a_connection_that_never_welcomes_does_not_reset_the_backoff();
        test_a_dropped_channel_returns_to_plain_polling_and_reconnects();
        test_stop_ends_a_blocked_receive_and_shutdown_refuses_restart();
        test_rpc_frame_parsing_is_strict();
        test_rpc_answers_only_registered_methods_and_fails_closed();
        test_the_channel_binds_rpc_after_the_welcome_and_answers_requests();
        test_without_a_binding_the_channel_never_sends();
        test_session_info_lists_every_registered_method();
        test_each_game_read_answers_its_closed_shape();
        test_actor_perception_keeps_the_eye_cone_and_answers_flat_only();
        test_results_fit_one_frame_and_vr_keeps_32_items();
        test_game_reads_wait_on_the_game_thread_at_most_the_deadline();
        test_game_state_answers_without_the_game_thread();
        test_a_slow_game_read_never_stops_wake_hints();
        test_p2_c2_http_origin_patch_and_plugin_client();
#if defined(_WIN32)
        test_winhttp_direct_menu_request_gate();
#endif
        std::cout << "transport tests passed (" << assertions << " assertions)\n";
        return 0;
    } catch (const std::exception& error) {
        std::cerr << error.what() << '\n';
        return 1;
    }
}
