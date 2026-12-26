#pragma once

#include "protocol/json.hpp"
#include "net/game_rpc.hpp"

#include <algorithm>
#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <exception>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <thread>
#include <utility>

// Optional wake-up channel (protocol v2 capability notify.wake). A frame is a content-free hint that the server's
// stored speech state changed; it only shortens a wait. Polling remains the default and the fallback: nothing here
// is required for correctness, and every failure path leaves the client polling exactly as it did without it.
namespace synth::transport {

// Shared by the channel thread (writer) and the speech poll loop (waiter).
class WakeSignal final {
public:
    using Clock = std::chrono::steady_clock;

    [[nodiscard]] std::uint64_t epoch() const {
        std::scoped_lock lock{mutex_};
        return epoch_;
    }

    void notify() {
        {
            std::scoped_lock lock{mutex_};
            ++epoch_;
        }
        changed_.notify_all();
    }

    // Waits until a notification newer than `seen` arrives or the deadline passes. Read epoch() before the work that
    // the wait follows, so a hint that lands in between is never lost.
    [[nodiscard]] bool wait_until(Clock::time_point deadline, std::uint64_t seen) {
        std::unique_lock lock{mutex_};
        return changed_.wait_until(lock, deadline, [&] { return epoch_ != seen; });
    }

    // The server asked for a location catalog export (wake topic location_catalog.sync_requested). Counted, not queued:
    // the session compares the count with the one it last acted on, so a burst of hints asks for one export.
    void request_location_sync() noexcept { location_sync_requests_.fetch_add(1, std::memory_order_acq_rel); }
    // The Narration page queued a private narrator update (wake topic narrator.offer); counted like location syncs.
    void request_narrator_refresh() noexcept { narrator_refresh_requests_.fetch_add(1, std::memory_order_acq_rel); }
    [[nodiscard]] std::uint64_t narrator_refresh_requests() const noexcept {
        return narrator_refresh_requests_.load(std::memory_order_acquire);
    }
    // The NPC editor asked for an NPC profile update now (wake topic profile.refresh_requested); counted like location syncs.
    void request_profile_refresh() noexcept { profile_refresh_requests_.fetch_add(1, std::memory_order_acq_rel); }
    [[nodiscard]] std::uint64_t profile_refresh_requests() const noexcept {
        return profile_refresh_requests_.load(std::memory_order_acquire);
    }
    // The NPC editor changed an object NPC's settings (wake topic object_npc.settings_changed); counted like location syncs.
    void request_object_npc_settings_refresh() noexcept {
        object_npc_settings_requests_.fetch_add(1, std::memory_order_acq_rel);
    }
    [[nodiscard]] std::uint64_t object_npc_settings_refresh_requests() const noexcept {
        return object_npc_settings_requests_.load(std::memory_order_acquire);
    }
    // An extension's settings or enabled state changed (wake topic extensions.settings_changed); counted like location syncs.
    void request_plugin_settings_refresh() noexcept {
        plugin_settings_requests_.fetch_add(1, std::memory_order_acq_rel);
    }
    [[nodiscard]] std::uint64_t plugin_settings_refresh_requests() const noexcept {
        return plugin_settings_requests_.load(std::memory_order_acquire);
    }
    [[nodiscard]] std::uint64_t location_sync_requests() const noexcept {
        return location_sync_requests_.load(std::memory_order_acquire);
    }

    void set_connected(bool value) noexcept { connected_.store(value, std::memory_order_release); }
    [[nodiscard]] bool connected() const noexcept { return connected_.load(std::memory_order_acquire); }

    // How long a poll loop sleeps between checks: short on its own, longer while the channel is live and will cut the
    // wait short. A dropped channel returns the loop to the short interval at once.
    [[nodiscard]] std::chrono::milliseconds poll_interval() const noexcept {
        return connected() ? std::chrono::milliseconds{250} : std::chrono::milliseconds{100};
    }

    // The same for a queued message: a live channel pushes `message_available`, so the loop keeps a tight 250 ms
    // safety poll beside it; a dropped channel returns the loop to the short 100 ms interval at once (the poll fallback).
    [[nodiscard]] std::chrono::milliseconds message_poll_interval() const noexcept {
        return connected() ? std::chrono::milliseconds{250} : std::chrono::milliseconds{100};
    }

private:
    mutable std::mutex mutex_;
    std::condition_variable changed_;
    std::uint64_t epoch_{};
    std::atomic_bool connected_{};
    std::atomic<std::uint64_t> location_sync_requests_{};
    std::atomic<std::uint64_t> narrator_refresh_requests_{};
    std::atomic<std::uint64_t> profile_refresh_requests_{};
    std::atomic<std::uint64_t> object_npc_settings_requests_{};
    std::atomic<std::uint64_t> plugin_settings_requests_{};
};

enum class HintKind : unsigned char { welcome, wake, message_available };
// What a wake hint is about: stored speech changed, the server wants the location catalog exported again, the Narration
// page queued a narrator update, the NPC editor asked for a profile update now, an object NPC's settings changed, or
// an extension's settings/state changed.
enum class WakeTopic : unsigned char {
    speech,
    location_catalog_sync,
    narrator_offer,
    profile_refresh,
    object_npc_settings,
    extensions_settings_changed
};

struct Hint final {
    HintKind kind{HintKind::welcome};
    std::uint64_t message_id{}; // Only for message_available: the queued message to fetch.
    WakeTopic topic{WakeTopic::speech}; // Only for wake.
};

// Strict reading of protocol/v2/schemas/notify-hint.schema.json; anything else is ignored by the caller.
[[nodiscard]] inline std::optional<Hint> parse_notify_frame(std::string_view frame) noexcept {
    constexpr std::size_t maximum_frame_bytes = 256;
    constexpr std::uint64_t maximum_message_id = 9'007'199'254'740'991ULL;
    if (frame.empty() || frame.size() > maximum_frame_bytes) return std::nullopt;
    try {
        const auto value = json::parse(frame);
        if (!value.is_object()) return std::nullopt;
        const auto* schema = value.find("schema");
        const auto* type = value.find("type");
        const auto* topic = value.find("topic");
        const auto* message_id = value.find("message_id");
        if (!schema || !schema->is_string() || schema->as_string() != "synth.notify.hint.v1") return std::nullopt;
        if (!type || !type->is_string()) return std::nullopt;
        const auto members = value.as_object().size();
        if (type->as_string() == "welcome") {
            if (members != 2 || topic || message_id) return std::nullopt;
            return Hint{HintKind::welcome, 0};
        }
        if (type->as_string() == "wake") {
            if (members != 3 || message_id || !topic || !topic->is_string()) return std::nullopt;
            if (topic->as_string() == "speech") return Hint{HintKind::wake, 0, WakeTopic::speech};
            if (topic->as_string() == "location_catalog.sync_requested") return Hint{HintKind::wake, 0, WakeTopic::location_catalog_sync};
            if (topic->as_string() == "narrator.offer") return Hint{HintKind::wake, 0, WakeTopic::narrator_offer};
            if (topic->as_string() == "profile.refresh_requested") return Hint{HintKind::wake, 0, WakeTopic::profile_refresh};
            if (topic->as_string() == "object_npc.settings_changed") return Hint{HintKind::wake, 0, WakeTopic::object_npc_settings};
            if (topic->as_string() == "extensions.settings_changed") return Hint{HintKind::wake, 0, WakeTopic::extensions_settings_changed};
            return std::nullopt;
        }
        if (type->as_string() == "message_available") {
            if (members != 3 || topic || !message_id) return std::nullopt;
            std::uint64_t id{};
            if (const auto* unsigned_id = std::get_if<std::uint64_t>(&message_id->storage())) id = *unsigned_id;
            else if (const auto* signed_id = std::get_if<std::int64_t>(&message_id->storage()); signed_id && *signed_id > 0)
                id = static_cast<std::uint64_t>(*signed_id);
            if (id == 0 || id > maximum_message_id) return std::nullopt;
            return Hint{HintKind::message_available, id};
        }
    } catch (...) {
        return std::nullopt;
    }
    return std::nullopt;
}

[[nodiscard]] inline std::optional<HintKind> parse_notify_hint(std::string_view frame) noexcept {
    const auto hint = parse_notify_frame(frame);
    if (!hint) return std::nullopt;
    return hint->kind;
}

// Delay before each reconnect: starts at `initial`, doubles per consecutive failure up to `maximum`, and restarts
// from `initial` only after a connection proved itself with a welcome frame.
class ReconnectBackoff final {
public:
    using Milliseconds = std::chrono::milliseconds;

    ReconnectBackoff(Milliseconds initial, Milliseconds maximum)
        : initial_{std::max(initial, Milliseconds{1})}, maximum_{std::max(maximum, initial_)}, next_{initial_} {}

    [[nodiscard]] Milliseconds next() noexcept {
        const auto current = next_;
        next_ = std::min(next_ * 2, maximum_);
        return current;
    }

    void reset() noexcept { next_ = initial_; }

private:
    Milliseconds initial_;
    Milliseconds maximum_;
    Milliseconds next_;
};

enum class ReceiveResult : unsigned char { frame, closed, failed };

class INotifyConnection {
public:
    virtual ~INotifyConnection() = default;
    // Blocks for one complete text frame; closed and failed both end the connection. abort() may be called from
    // another thread and must make a blocked receive return promptly.
    [[nodiscard]] virtual ReceiveResult receive(std::string& frame) = 0;
    // Sends one text frame (game RPC only; the wake-up channel itself sends nothing). May be invoked from
    // the reader thread or the dedicated RPC worker thread (serialized by NotifyChannel::LiveConnection::send_mutex).
    // A transport that cannot send reports false, and the RPC part then stays unused.
    [[nodiscard]] virtual bool send(std::string_view /*frame*/) { return false; }
    virtual void abort() noexcept = 0;
};

class INotifyTransport {
public:
    virtual ~INotifyTransport() = default;
    // Returns nullptr when the channel cannot be reached; the attempt must be bounded by a short connect timeout.
    [[nodiscard]] virtual std::unique_ptr<INotifyConnection> connect(std::string_view host, std::uint16_t port) = 0;
};

struct NotifyTiming final {
    std::chrono::milliseconds initial_delay{1'000};
    std::chrono::milliseconds maximum_delay{60'000};
};

// One background thread that keeps a connection to the channel and turns each wake hint into WakeSignal::notify().
// It never touches game state and never blocks a caller: start() and stop() only manage the thread.
class NotifyChannel final {
public:
    using Log = std::function<void(std::string_view)>;

    NotifyChannel(INotifyTransport& transport, WakeSignal& signal, Log log = {}, NotifyTiming timing = {})
        : transport_{transport}, signal_{signal}, log_{std::move(log)}, timing_{timing} {}

    NotifyChannel(const NotifyChannel&) = delete;
    NotifyChannel& operator=(const NotifyChannel&) = delete;
    ~NotifyChannel() { shutdown(); }

    // Idempotent for the same endpoint; a different endpoint replaces the running connection. Ignored after shutdown().
    void start(std::string host, std::uint16_t port) {
        std::unique_lock lock{mutex_};
        if (closed_) return;
        if (thread_.joinable() && host_ == host && port_ == port) return;
        stop_locked(lock);
        if (closed_) return;
        host_ = std::move(host);
        port_ = port;
        stopping_ = false;
        thread_ = std::thread{[this, host = host_, port = port_] { run(host, port); }};
    }

    // Binds game RPC to this channel (capability rpc.game): after each welcome the channel sends `hello` with the session's token and
    // dispatches incoming RPC requests onto a dedicated bounded background worker so the WebSocket reader loop never stalls wake hints.
    // A changed or removed binding drops a running connection, so the caller starts the channel again afterwards; with no binding the channel never sends anything.
    void set_rpc(std::optional<RpcBinding> binding) {
        std::unique_lock lock{mutex_};
        if (closed_ || (binding.has_value() == rpc_.has_value() && (!binding || *binding == *rpc_))) return;
        rpc_ = std::move(binding);
        if (thread_.joinable()) stop_locked(lock);
    }

    // Returns the client to plain polling: the connection is dropped and the thread ends.
    void stop() {
        std::unique_lock lock{mutex_};
        stop_locked(lock);
    }

    // stop() that also refuses any later start(), for session teardown.
    void shutdown() {
        std::unique_lock lock{mutex_};
        closed_ = true;
        stop_locked(lock);
    }

private:
    static constexpr std::size_t maximum_pending_rpc = 16;

    struct LiveConnection final {
        std::shared_ptr<INotifyConnection> connection;
        std::mutex send_mutex;
        std::atomic_bool alive{true};

        explicit LiveConnection(std::shared_ptr<INotifyConnection> conn) noexcept
            : connection{std::move(conn)} {}

        [[nodiscard]] bool send(std::string_view frame) {
            if (!alive.load(std::memory_order_acquire) || !connection) return false;
            std::scoped_lock lock{send_mutex};
            if (!alive.load(std::memory_order_acquire)) return false;
            return connection->send(frame);
        }

        void close() noexcept {
            alive.store(false, std::memory_order_release);
            if (connection) connection->abort();
        }
    };

    struct RpcJob final {
        std::shared_ptr<LiveConnection> live;
        RpcBinding binding;
        RpcRequest request;
    };

    void stop_locked(std::unique_lock<std::mutex>& lock) {
        stopping_ = true;
        if (connection_) connection_->close();
        wake_.notify_all();
        if (thread_.joinable()) {
            auto thread = std::move(thread_);
            lock.unlock();
            thread.join();
            lock.lock();
        }
        std::thread rpc_thread;
        {
            std::scoped_lock rpc_lock{rpc_mutex_};
            rpc_stopping_ = true;
            rpc_queue_.clear();
            rpc_thread = std::move(rpc_thread_);
        }
        rpc_cv_.notify_all();
        if (rpc_thread.joinable()) {
            lock.unlock();
            rpc_thread.join();
            lock.lock();
        }
        {
            std::scoped_lock rpc_lock{rpc_mutex_};
            rpc_stopping_ = false;
        }
        signal_.set_connected(false);
    }

    [[nodiscard]] bool stopping() const {
        std::scoped_lock lock{mutex_};
        return stopping_;
    }

    [[nodiscard]] std::optional<RpcBinding> rpc_binding() const {
        std::scoped_lock lock{mutex_};
        return rpc_;
    }

    void rpc_worker_loop() {
        for (;;) {
            RpcJob job;
            {
                std::unique_lock lock{rpc_mutex_};
                rpc_cv_.wait(lock, [this] { return rpc_stopping_ || !rpc_queue_.empty(); });
                if (rpc_stopping_) return;
                job = std::move(rpc_queue_.front());
                rpc_queue_.pop_front();
            }
            if (!job.live || !job.live->alive.load(std::memory_order_acquire)) continue;
            RpcResult outcome = RpcResult::failure("method_unavailable");
            if (job.binding.handler) {
                try {
                    outcome = job.binding.handler(
                        job.request.method, job.request.params,
                        std::chrono::milliseconds{job.request.deadline_ms});
                } catch (...) {
                    outcome = RpcResult::failure("failed");
                }
            }
            if (!job.live->alive.load(std::memory_order_acquire)) continue;
            if (!job.live->send(rpc_response_frame(job.request.id, outcome))) {
                job.live->close();
            }
        }
    }

    // One RPC frame from the server. hello_ack sets ready immediately on the reader loop; RPC requests are
    // queued onto the dedicated rpc_thread_ so game-thread waits never delay wake / message_available hints.
    bool dispatch_rpc_frame(const std::shared_ptr<LiveConnection>& live, const RpcBinding& binding,
                            std::string_view frame, bool& ready) {
        const auto parsed = parse_rpc_frame(frame);
        if (!parsed) return true;
        if (std::holds_alternative<RpcHelloAck>(*parsed)) {
            ready = true;
            return true;
        }
        if (!ready) return true;
        const auto& request = std::get<RpcRequest>(*parsed);
        bool accepted = false;
        {
            std::scoped_lock lock{rpc_mutex_};
            if (!rpc_stopping_) {
                if (!rpc_thread_.joinable()) {
                    rpc_thread_ = std::thread{[this] { rpc_worker_loop(); }};
                }
                if (rpc_queue_.size() < maximum_pending_rpc) {
                    rpc_queue_.push_back(RpcJob{live, binding, request});
                    accepted = true;
                }
            }
        }
        if (accepted) {
            rpc_cv_.notify_one();
            return true;
        }
        // Bounded queue saturated: fail fast without blocking the WS reader loop.
        return live->send(rpc_response_frame(request.id, RpcResult::failure("busy")));
    }

    void say(std::string_view message) const {
        if (log_) log_(message);
    }

    // Waits out a reconnect delay; false when stop() cut it short.
    [[nodiscard]] bool sleep(std::chrono::milliseconds delay) {
        std::unique_lock lock{mutex_};
        return !wake_.wait_for(lock, delay, [&] { return stopping_; });
    }

    void run(const std::string& host, std::uint16_t port) {
        ReconnectBackoff backoff{timing_.initial_delay, timing_.maximum_delay};
        bool reported_unavailable = false;
        while (!stopping()) {
            std::shared_ptr<INotifyConnection> connection;
            try {
                connection = transport_.connect(host, port);
            } catch (...) {
                connection.reset();
            }
            bool welcomed = false;
            if (connection) {
                auto live = std::make_shared<LiveConnection>(std::move(connection));
                {
                    std::scoped_lock lock{mutex_};
                    if (stopping_) break;
                    connection_ = live;
                }
                std::string frame;
                const auto rpc = rpc_binding();
                bool rpc_ready = false;
                while (live->connection->receive(frame) == ReceiveResult::frame) {
                    const auto parsed = parse_notify_frame(frame);
                    const auto hint = parsed ? std::optional{parsed->kind} : std::nullopt;
                    if (!hint) {
                        // Not a hint: with game RPC bound it may be the hello_ack or a request; anything else is ignored.
                        if (rpc && welcomed && !dispatch_rpc_frame(live, *rpc, frame, rpc_ready)) break;
                        continue;
                    }
                    if (*hint == HintKind::welcome) {
                        if (!welcomed) {
                            welcomed = true;
                            backoff.reset();
                            signal_.set_connected(true);
                            reported_unavailable = false;
                            if (rpc && !live->send(rpc_hello_frame(*rpc))) break;
                        }
                        // Anything that happened while the channel was down is found by one extra look.
                        signal_.notify();
                    } else if (welcomed && *hint == HintKind::wake && parsed->topic == WakeTopic::location_catalog_sync) {
                        // Not a speech change: speech waits stay as they are, and the session decides whether to export.
                        signal_.request_location_sync();
                    } else if (welcomed && *hint == HintKind::wake && parsed->topic == WakeTopic::narrator_offer) {
                        // Not a speech change either: the session reads the narrator state in its next quiet moment.
                        signal_.request_narrator_refresh();
                    } else if (welcomed && *hint == HintKind::wake && parsed->topic == WakeTopic::profile_refresh) {
                        // Nor this: the game thread sends one requested profile refresh on its next frame.
                        signal_.request_profile_refresh();
                    } else if (welcomed && *hint == HintKind::wake && parsed->topic == WakeTopic::object_npc_settings) {
                        // Nor this: the game thread refreshes object NPC settings on its next frame.
                        signal_.request_object_npc_settings_refresh();
                    } else if (welcomed && *hint == HintKind::wake && parsed->topic == WakeTopic::extensions_settings_changed) {
                        // Nor this: the game thread refreshes cached plugin settings on its next frame.
                        signal_.request_plugin_settings_refresh();
                    } else if (welcomed) {
                        signal_.notify();
                    }
                }
                live->close();
                {
                    std::scoped_lock lock{mutex_};
                    connection_.reset();
                }
                signal_.set_connected(false);
                if (welcomed && !stopping()) {
                    say("SYNTH: wake-up channel lost; polling continues.");
                    reported_unavailable = true;
                }
            } else if (!reported_unavailable) {
                say("SYNTH: wake-up channel unavailable; polling continues.");
                reported_unavailable = true;
            }
            // Always wait before the next attempt, even after a connection that ended at once: no busy loop.
            if (!sleep(backoff.next())) break;
        }
        signal_.set_connected(false);
    }

    INotifyTransport& transport_;
    WakeSignal& signal_;
    Log log_;
    NotifyTiming timing_;
    mutable std::mutex mutex_;
    std::condition_variable wake_;
    std::thread thread_;
    std::shared_ptr<LiveConnection> connection_;
    std::string host_;
    std::uint16_t port_{};
    bool stopping_{};
    bool closed_{};
    std::optional<RpcBinding> rpc_;
    std::mutex rpc_mutex_;
    std::condition_variable rpc_cv_;
    std::deque<RpcJob> rpc_queue_;
    std::thread rpc_thread_;
    bool rpc_stopping_{};
};

}  // namespace synth::transport
