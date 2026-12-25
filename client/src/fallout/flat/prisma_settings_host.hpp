#pragma once

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
#include "core/cancellation.hpp"
#include "ui/prisma_settings.hpp"

#include <atomic>
#include <chrono>
#include <memory>
#include <mutex>
#include <utility>
#include <windows.h>

namespace synth::adapters::mcm {
using Bridge = ui::PrismaSettings;
using Page = Bridge::PageToken;

// PostLoad selects one owner. Only that owner constructs, dispatches and retires the bridge.
enum class Owner { unavailable, render, pool };
inline std::atomic<Owner> owner{Owner::unavailable};
inline bool registry_ready{};
inline std::mutex mutex;
inline std::optional<Page> focused;
inline core::CancellationToken session;
inline std::optional<bool> pending_ready;
inline std::optional<std::string> pending, reply;
inline std::chrono::steady_clock::time_point pending_deadline{};
inline bool busy{}, scheduled{};
inline PTP_SIMPLE_CALLBACK worker{};

inline std::optional<Page> live() {
    std::scoped_lock lock{mutex};
    return session.is_cancelled() ? std::nullopt : focused;
}

// Called with mutex held. A pool worker is needed only without the framework.
inline void wake() noexcept {
    if (owner.load() != Owner::pool || scheduled) return;
    scheduled = TrySubmitThreadpoolCallback(worker, nullptr, nullptr) != FALSE;
    if (!scheduled) focused.reset();
}

inline void revoke() noexcept {
    std::scoped_lock lock{mutex};
    if (!focused) return;
    focused.reset();
    pending.reset();
    reply.reset();
    wake();
}

// Only the game thread can submit new edits. Leave an unread reply with its owner.
inline bool ready_for_web(Page page) {
    std::scoped_lock lock{mutex};
    return page == focused && !session.is_cancelled() && !busy && !pending && !reply;
}

// Navigation consumes one idle editor. It cannot race a write or take an unread reply.
inline bool leave_for_utilities(Page page, std::uint64_t revision, std::string_view command) {
    if (!revision || command != R"({"type":"settings.utilities.v1","opening":")" + std::to_string(page.opening) +
        R"(","generation":")" + std::to_string(page.generation) +
        R"(","revision":")" + std::to_string(revision) + R"("})") return false;
    std::scoped_lock lock{mutex};
    if (page != focused || session.is_cancelled() || busy || pending || reply) return false;
    focused.reset();
    wake();
    return true;
}

// The NPC editor's moves leave Settings as Utilities does, without the Utilities command: only when nothing is in flight.
inline bool leave_for_move(Page page) {
    std::scoped_lock lock{mutex};
    if (page != focused || session.is_cancelled() || busy || pending || reply) return false;
    focused.reset();
    wake();
    return true;
}

inline void begin(Page page, core::CancellationToken source, std::chrono::steady_clock::time_point expires,
                  std::optional<bool> ready) {
    std::scoped_lock lock{mutex};
    focused = page;
    session = std::move(source);
    pending_ready = ready;
    reply.reset();
    pending_deadline = expires;
    pending.emplace();  // Only native initial delivery may dispatch empty input.
    wake();
}

inline bool submit(Page page, std::string raw, std::chrono::steady_clock::time_point expires,
                   std::optional<bool> argReady) {
    std::scoped_lock lock{mutex};
    if (page != focused || session.is_cancelled() || busy || pending || reply || raw.empty()) return false;
    pending_deadline = expires;
    pending_ready = argReady;
    pending.emplace(std::move(raw));
    wake();
    return focused.has_value();
}

inline std::optional<std::string> take(Page page) {
    std::scoped_lock lock{mutex};
    if (page != focused || session.is_cancelled()) return std::string{}; // revoked
    return std::exchange(reply, std::nullopt);
}

[[nodiscard]] inline bool is_server_proxy_command(std::string_view raw) noexcept {
    try {
        const auto parsed = json::parse(raw, {Bridge::maximum_command, 8, 16384, 256, 256});
        const auto* op = parsed.is_object() ? parsed.find("op") : nullptr;
        return op && op->is_string() && op->as_string() == "server";
    } catch (...) {
        return false;
    }
}

struct SettingsThreadpoolState {
    std::optional<Bridge> bridge;
    std::optional<Page> current;
    TP_CALLBACK_ENVIRON env{};
    PTP_CLEANUP_GROUP cleanup_group{};

    SettingsThreadpoolState() noexcept {
        InitializeThreadpoolEnvironment(&env);
        cleanup_group = CreateThreadpoolCleanupGroup();
        if (cleanup_group) {
            SetThreadpoolCallbackCleanupGroup(&env, cleanup_group, nullptr);
        }
    }

    ~SettingsThreadpoolState() {
        if (cleanup_group) {
            CloseThreadpoolCleanupGroupMembers(cleanup_group, TRUE, nullptr);
            CloseThreadpoolCleanupGroup(cleanup_group);
            cleanup_group = nullptr;
        }
        DestroyThreadpoolEnvironment(&env);
    }
};

// Never hold the mailbox lock during device discovery, registry calls, HTTP calls or persistence.
// Server catalog proxy operations are offloaded to a Windows threadpool callback bound to a cleanup
// group when running on the render thread so network I/O never stalls rendering and teardown drains
// any in-flight callback before destroying bridge state.
template<class Store>
void dispatch() noexcept {
    static SettingsThreadpoolState state;
    struct AsyncServerJob {
        std::string raw;
        std::chrono::steady_clock::time_point expires;
        std::optional<bool> ready;
        bool reg_ready{};
    };
    std::unique_lock lock{mutex};
    if (busy) return;
    for (;;) {
        if (state.current != focused) {
            if (state.bridge) state.bridge->retire();
            state.bridge.reset();
            state.current = focused;
        }
        if (!focused || !pending) {
            scheduled = false;
            return;
        }
        if (!state.bridge) {
            try {
                state.bridge.emplace(*focused, pending_ready);
            } catch (...) {
                focused.reset();
                pending.reset();
                scheduled = false;
                return;
            }
        }
        const auto expires = pending_deadline;
        const auto ready = pending_ready;
        auto raw = std::move(*pending);
        pending.reset();
        busy = true;
        const bool is_server_op = is_server_proxy_command(raw);
        if (is_server_op && owner.load() == Owner::render && state.cleanup_group) {
            auto* job = new (std::nothrow) AsyncServerJob{std::move(raw), expires, ready, registry_ready};
            if (!job) {
                busy = false;
                focused.reset();
                return;
            }
            const auto submitted = TrySubmitThreadpoolCallback(
                [](PTP_CALLBACK_INSTANCE, void* ctx) noexcept {
                    std::unique_ptr<AsyncServerJob> task{static_cast<AsyncServerJob*>(ctx)};
                    Store store{task->reg_ready};
                    auto data = state.bridge->dispatch(task->raw, store, [expires = task->expires]() -> std::optional<Page> {
                        const auto page = live();
                        return std::chrono::steady_clock::now() < expires ? page : std::nullopt;
                    }, task->ready);
                    std::scoped_lock done_lock{mutex};
                    busy = false;
                    if (state.current == focused) {
                        if (!state.bridge->active()) focused.reset();
                        else reply.emplace(std::move(data));
                    }
                },
                job, &state.env);
            if (!submitted) {
                delete job;
                busy = false;
                focused.reset();
            }
            return;
        }
        lock.unlock();
        Store store{registry_ready};
        // A delayed worker must recheck this command's original deadline before each mutation.
        auto data = state.bridge->dispatch(raw, store, [expires]() -> std::optional<Page> {
            const auto page = live();
            return std::chrono::steady_clock::now() < expires ? page : std::nullopt;
        }, ready);
        lock.lock();
        busy = false;
        if (state.current == focused) {
            if (!state.bridge->active()) focused.reset();
            else reply.emplace(std::move(data));
        }
        // A replacement during dispatch needs another pool pass. Render waits one frame.
        if (owner.load() == Owner::render) return;
    }
}
}  // namespace synth::adapters::mcm
#endif
