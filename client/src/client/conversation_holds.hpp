#pragma once
#include "fallout/fallout_runtime.hpp"
#include <algorithm>
#include <chrono>
#include <cmath>
#include <mutex>
#include <optional>
#include <string_view>
#include <vector>

namespace synth::client {
[[nodiscard]] inline bool conversation_approach_mode(std::string_view mode) noexcept {
    return mode=="STANDARD" || mode=="WHISPER" || mode=="CLOSE" || mode=="SHOUT";
}

// Worker callbacks and game-thread chat/PTT input register copied identities. Only the game-thread
// runtime may apply the holds. Holds the addressed NPC while
// the player types (hold_for_chat) or holds PTT (hold_for_ptt), releasing on chat close without
// sending, walk-away (> WALK_AWAY_DISTANCE), or combat.
class ConversationHolds final {
    struct Entry {
        runtime::RuntimeConversationHold hold;
        core::SnapshotClock::time_point expires;
        bool chat_waiting{};
        bool ptt_holding{};
    };
    std::mutex mutex_;
    std::vector<Entry> entries_;
    bool suspended_{};

    static bool same_actor(const runtime::RuntimeActorIdentity& a, const runtime::RuntimeActorIdentity& b) noexcept {
        return a.form_id == b.form_id && a.origin_plugin == b.origin_plugin && a.playthrough_id == b.playthrough_id;
    }

public:
    static constexpr auto LISTEN_WAIT = std::chrono::seconds{20};
    static constexpr auto REPLY_HOLD = std::chrono::seconds{90};
    static constexpr double WALK_AWAY_DISTANCE = 1024.0;

    void clear() { std::scoped_lock lock{mutex_}; entries_.clear(); suspended_=false; }
    void suspend(const core::CancellationToken& token) {
        std::scoped_lock lock{mutex_}; if (!token.is_cancelled()) { suspended_=true; entries_.clear(); }
    }
    void add(runtime::RuntimeActorIdentity actor, core::CancellationToken token,
             core::SnapshotClock::time_point now=core::SnapshotClock::now(),bool approach_player=false) {
        std::scoped_lock lock{mutex_};
        if (suspended_ || token.is_cancelled() || actor.form_id==0 || actor.form_id==0x14 ||
            actor.origin_plugin.empty() || actor.playthrough_id.empty()) return;
        std::erase_if(entries_,[](const auto& entry){ return entry.hold.cancellation.is_cancelled(); });
        for (auto& entry:entries_) if (same_actor(entry.hold.actor, actor)) {
                entry.hold.approach_player=entry.hold.approach_player || approach_player;
                entry.expires = std::max(entry.expires, now + REPLY_HOLD);
                entry.chat_waiting = false;
                entry.ptt_holding = false;
                return;
            }
        if (entries_.size()<16) entries_.push_back({{std::move(actor),token,approach_player},now+REPLY_HOLD,false,false});
    }

    // Game thread: hold the addressed NPC facing the player while typing in the chat window.
    void hold_for_chat(runtime::RuntimeActorIdentity actor, core::CancellationToken token,
                       core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        std::scoped_lock lock{mutex_};
        if (suspended_ || token.is_cancelled() || actor.form_id == 0 || actor.form_id == 0x14 ||
            actor.origin_plugin.empty() || actor.playthrough_id.empty()) return;
        std::erase_if(entries_, [](const auto& entry) { return entry.hold.cancellation.is_cancelled() || entry.chat_waiting; });
        for (auto& entry : entries_) {
            if (same_actor(entry.hold.actor, actor)) {
                entry.hold.approach_player = true;
                entry.expires = std::max(entry.expires, now + LISTEN_WAIT);
                return;
            }
        }
        if (entries_.size() < 16)
            entries_.push_back({{std::move(actor), std::move(token), true}, now + LISTEN_WAIT, true, false});
    }

    // Game thread: hold the addressed NPC facing the player while push-to-talk is held.
    void hold_for_ptt(runtime::RuntimeActorIdentity actor, core::CancellationToken token,
                      core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        std::scoped_lock lock{mutex_};
        if (suspended_ || token.is_cancelled() || actor.form_id == 0 || actor.form_id == 0x14 ||
            actor.origin_plugin.empty() || actor.playthrough_id.empty()) return;
        std::erase_if(entries_, [](const auto& entry) { return entry.hold.cancellation.is_cancelled() || entry.ptt_holding; });
        for (auto& entry : entries_) {
            if (same_actor(entry.hold.actor, actor)) {
                entry.hold.approach_player = true;
                entry.expires = std::max(entry.expires, now + LISTEN_WAIT);
                return;
            }
        }
        if (entries_.size() < 16)
            entries_.push_back({{std::move(actor), std::move(token), true}, now + LISTEN_WAIT, false, true});
    }

    // Game thread: chat closed. Releases any chat-only hold when no line was sent; promotes to reply hold on send.
    void on_chat_closed(bool line_sent, core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        std::scoped_lock lock{mutex_};
        if (line_sent) {
            for (auto& entry : entries_) {
                if (entry.chat_waiting) {
                    entry.chat_waiting = false;
                    entry.expires = std::max(entry.expires, now + std::chrono::seconds{90});
                }
            }
            return;
        }
        std::erase_if(entries_, [](const auto& entry) { return entry.chat_waiting && !entry.ptt_holding; });
    }

    // Game thread: PTT ended. Releases any PTT-only hold when cancelled or empty; promotes to reply hold on send.
    void on_ptt_ended(bool line_sent, core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        std::scoped_lock lock{mutex_};
        if (line_sent) {
            for (auto& entry : entries_) {
                if (entry.ptt_holding) {
                    entry.ptt_holding = false;
                    entry.expires = std::max(entry.expires, now + std::chrono::seconds{90});
                }
            }
            return;
        }
        std::erase_if(entries_, [](const auto& entry) { return entry.ptt_holding && !entry.chat_waiting; });
    }

    // Game thread: player walked more than WALK_AWAY_DISTANCE away from a held actor.
    void release_for_walk_away(const runtime::RuntimeActorIdentity& actor, double distance) {
        if (std::isfinite(distance) && distance <= WALK_AWAY_DISTANCE) return;
        release(actor);
    }

    // Game thread: player entered combat — release all conversation holds immediately.
    void release_for_combat() {
        std::scoped_lock lock{mutex_};
        entries_.clear();
    }

    // A87-1: an NPC that ended the conversation leaves it at once; the other participants keep their holds.
    // Erasing an entry that is already gone does nothing, so a second end is harmless.
    void release(const runtime::RuntimeActorIdentity& actor) {
        std::scoped_lock lock{mutex_};
        std::erase_if(entries_,[&](const auto& entry){ return same_actor(entry.hold.actor, actor); });
    }
    [[nodiscard]] std::vector<runtime::RuntimeConversationHold> frame(bool busy, core::RuntimeGeneration generation,
            core::SnapshotClock::time_point now=core::SnapshotClock::now()) {
        std::scoped_lock lock{mutex_};
        std::erase_if(entries_,[&](const auto& entry){
            if (entry.hold.cancellation.is_cancelled() ||
                entry.hold.cancellation.generation()!=generation || now>=entry.expires) return true;
            return !busy && !entry.chat_waiting && !entry.ptt_holding;
        });
        std::vector<runtime::RuntimeConversationHold> result;
        if (!suspended_) for (const auto& entry:entries_) result.push_back(entry.hold);
        return result;
    }
};
} // namespace synth::client
