#pragma once

#include "client/menu_bridge_codec.hpp"

#include <chrono>
#include <mutex>

namespace synth::adapters::flat_menu::hud {
using Opening = core::MenuBridge::Opening;
using Action = client::MenuBridgeCodec::HudAction;
using Clock = std::chrono::steady_clock;

struct Work {
    Opening opening;
    core::CancellationToken session;
    Action action;
    Clock::time_point expires;
};
struct Answer {
    Opening opening;
    std::uint64_t request;
    const char* status{"unavailable"};
    std::optional<config::HudCorners> pair{};
};

// One render consumer. A recovery read can replace a timed-out request even during I/O.
inline std::mutex gate;
inline std::optional<Work> pending;
inline std::optional<Answer> reply;

inline void retire() {
    std::scoped_lock lock{gate};
    pending.reset();
    reply.reset();
}

inline void submit(Opening opening, core::CancellationToken session, Action action) {
    std::scoped_lock lock{gate};
    reply.reset();
    pending = Work{opening, session, action, Clock::now() + std::chrono::seconds{5}};
}

inline std::optional<Answer> take() {
    std::scoped_lock lock{gate};
    return std::exchange(reply, std::nullopt);
}

// Called only on the flat framework render owner. Never hold the mailbox lock over settings I/O.
template<class Store>
void dispatch(bool blocked, bool registry_ready) {
    std::unique_lock lock{gate};
    if (blocked || (pending && pending->session.is_cancelled())) {
        pending.reset();
        reply.reset();
        return;
    }
    if (!pending) return;
    const auto job = *pending;
    const auto& edit = job.action;
    const auto current = [&] {
        return pending && pending->opening == job.opening && pending->action.request == edit.request &&
            pending->session.same_owner(job.session) && !job.session.is_cancelled();
    };
    const auto valid = [&] {
        std::scoped_lock check{gate};
        return current() && job.session.generation() == job.opening.generation && Clock::now() < job.expires;
    };
    lock.unlock();
    Answer result{job.opening, edit.request};
    try {
        if (valid()) {
            Store store{registry_ready};
            const auto guard = store.lock();
            if (!edit.panel) {
                result.pair = store.load().hud_corners;
                result.status = "ready";
            } else {
                const auto saved = store.save_corner(edit.expected, *edit.panel, std::string_view{&edit.digit, 1}, valid);
                if (saved == ui::HudSave::saved) {
                    result.pair = edit.expected;
                    if (*edit.panel == ui::HudPanel::recent) result.pair->recent = edit.digit == '1';
                    else (*edit.panel == ui::HudPanel::context ? result.pair->context : result.pair->status) =
                        static_cast<unsigned>(edit.digit - '0');
                    result.status = "saved";
                } else if (saved == ui::HudSave::write_failed) {
                    result.pair = edit.expected;
                    result.status = "write_failed";
                } else if (valid()) {
                    result.pair = store.load().hud_corners;
                    result.status = saved == ui::HudSave::stale ? "stale" : "unconfirmed";
                }
            }
        }
    } catch (const std::exception&) {
        result = Answer{job.opening, edit.request};
    }
    lock.lock();
    if (current()) {
        pending.reset();
        reply = result;
    }
}
}  // namespace synth::adapters::flat_menu::hud
