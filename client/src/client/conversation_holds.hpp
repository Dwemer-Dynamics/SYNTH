#pragma once
#include "fallout/fallout_runtime.hpp"
#include <algorithm>
#include <array>
#include <chrono>
#include <cmath>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace synth::client {
// CHIM 4 ConversationManners parity: routine conversation modes (STANDARD, WHISPER, CLOSE, SHOUT)
// hold the NPC in place via FlatWaitPackage and NEVER activate the 0xB10 approach/follow package.
// Moving closer to the player happens only on explicit ComeCloser or Follow actions.
[[nodiscard]] inline bool conversation_approach_mode(std::string_view) noexcept {
    return false;
}

// Worker callbacks and game-thread chat/PTT input register copied identities. Only the game-thread
// runtime may apply the holds. Holds the addressed NPC in place while the player types
// (hold_for_chat), holds PTT (hold_for_ptt), or awaits/listens to a reply, releasing on chat close
// without sending, PTT cancel, walk-away (> WALK_AWAY_DISTANCE), combat, end_conversation,
// new listener, or cleanly after POST_SPEECH_RELEASE once speech ends.
class ConversationHolds final {
    struct Entry {
        runtime::RuntimeConversationHold hold;
        core::SnapshotClock::time_point expires;
        bool chat_waiting{};
        bool ptt_holding{};
        bool seen_busy{};
        std::optional<core::SnapshotClock::time_point> release_after;
    };
    struct ReasonSlot {
        std::uint32_t form_id{};
        const char* reason{};
    };
    struct ReasonStore {
        std::mutex mutex;
        std::array<ReasonSlot, 16> slots{};
        std::size_t next{};
    };
    static ReasonStore& reason_store() {
        static ReasonStore store;
        return store;
    }
    static void record_static_reason(std::uint32_t form_id, const char* reason) {
        if (form_id == 0 || !reason) return;
        auto& store = reason_store();
        std::scoped_lock lock{store.mutex};
        for (auto& slot : store.slots) {
            if (slot.form_id == form_id) {
                slot.reason = reason;
                return;
            }
        }
        store.slots[store.next] = ReasonSlot{form_id, reason};
        store.next = (store.next + 1) % store.slots.size();
    }
    static void clear_static_reason(std::uint32_t form_id) {
        if (form_id == 0) return;
        auto& store = reason_store();
        std::scoped_lock lock{store.mutex};
        for (auto& slot : store.slots) {
            if (slot.form_id == form_id) slot = {};
        }
    }

    mutable std::mutex mutex_;
    std::vector<Entry> entries_;
    bool suspended_{};
    std::chrono::seconds post_speech_release_{POST_SPEECH_RELEASE};
    std::string last_release_reason_;

    static bool same_actor(const runtime::RuntimeActorIdentity& a, const runtime::RuntimeActorIdentity& b) noexcept {
        return a.form_id == b.form_id && a.origin_plugin == b.origin_plugin && a.playthrough_id == b.playthrough_id;
    }
    void note_release_locked(std::uint32_t form_id, const char* reason) {
        if (!reason) return;
        last_release_reason_ = reason;
        record_static_reason(form_id, reason);
    }

public:
    static constexpr auto LISTEN_WAIT = std::chrono::seconds{20};
    // CHIM 4 REPLY_WAIT_SECONDS (45s): longest an addressed NPC waits for a reply.
    static constexpr auto REPLY_HOLD = std::chrono::seconds{45};
    // CHIM 4 HeadTrackingReleaseSeconds default (10s): post-speech hold release after the NPC finishes speaking.
    static constexpr auto POST_SPEECH_RELEASE = std::chrono::seconds{10};
    static constexpr double WALK_AWAY_DISTANCE = 1024.0;

    // Consumes the most recent release reason recorded for a game-thread log message.
    [[nodiscard]] static const char* take_release_reason(std::uint32_t form_id) {
        if (form_id == 0) return nullptr;
        auto& store = reason_store();
        std::scoped_lock lock{store.mutex};
        for (auto& slot : store.slots) {
            if (slot.form_id == form_id) {
                const char* reason = slot.reason;
                slot = {};
                return reason;
            }
        }
        return nullptr;
    }

    void set_post_speech_release(std::chrono::seconds duration) {
        std::scoped_lock lock{mutex_};
        post_speech_release_ = std::clamp(duration, std::chrono::seconds{0}, std::chrono::seconds{60});
    }
    [[nodiscard]] std::chrono::seconds post_speech_release() const {
        std::scoped_lock lock{mutex_};
        return post_speech_release_;
    }
    [[nodiscard]] std::string last_release_reason() const {
        std::scoped_lock lock{mutex_};
        return last_release_reason_;
    }

    void clear() {
        std::scoped_lock lock{mutex_};
        entries_.clear();
        suspended_ = false;
    }
    void suspend(const core::CancellationToken& token) {
        std::scoped_lock lock{mutex_};
        if (!token.is_cancelled()) {
            for (const auto& entry : entries_) note_release_locked(entry.hold.actor.form_id, "action_suspend");
            suspended_ = true;
            entries_.clear();
        }
    }
    void add(runtime::RuntimeActorIdentity actor, core::CancellationToken token,
             core::SnapshotClock::time_point now = core::SnapshotClock::now(), bool approach_player = false) {
        std::scoped_lock lock{mutex_};
        if (suspended_ || token.is_cancelled() || actor.form_id == 0 || actor.form_id == 0x14 ||
            actor.origin_plugin.empty() || actor.playthrough_id.empty()) return;
        std::erase_if(entries_, [](const auto& entry) { return entry.hold.cancellation.is_cancelled(); });
        clear_static_reason(actor.form_id);
        for (auto& entry : entries_) {
            if (same_actor(entry.hold.actor, actor)) {
                entry.hold.approach_player = entry.hold.approach_player || approach_player;
                entry.hold.cancellation = std::move(token);
                entry.expires = std::max(entry.expires, now + REPLY_HOLD);
                entry.chat_waiting = false;
                entry.ptt_holding = false;
                entry.release_after.reset();
                return;
            }
        }
        if (entries_.size() < 16)
            entries_.push_back({{std::move(actor), std::move(token), approach_player}, now + REPLY_HOLD, false, false, false, std::nullopt});
    }

    // Game thread: hold the addressed NPC in place while typing in the chat window (never activates 0xB10 follow).
    void hold_for_chat(runtime::RuntimeActorIdentity actor, core::CancellationToken token,
                       core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        std::scoped_lock lock{mutex_};
        if (suspended_ || token.is_cancelled() || actor.form_id == 0 || actor.form_id == 0x14 ||
            actor.origin_plugin.empty() || actor.playthrough_id.empty()) return;
        std::erase_if(entries_, [&](const auto& entry) {
            if (entry.hold.cancellation.is_cancelled()) return true;
            if (!same_actor(entry.hold.actor, actor)) {
                note_release_locked(entry.hold.actor.form_id, "new_listener");
                return true;
            }
            return false;
        });
        clear_static_reason(actor.form_id);
        for (auto& entry : entries_) {
            if (same_actor(entry.hold.actor, actor)) {
                entry.hold.cancellation = std::move(token);
                entry.expires = std::max(entry.expires, now + LISTEN_WAIT);
                entry.chat_waiting = true;
                entry.release_after.reset();
                return;
            }
        }
        if (entries_.size() < 16)
            entries_.push_back({{std::move(actor), std::move(token), false}, now + LISTEN_WAIT, true, false, false, std::nullopt});
    }

    // Game thread: hold the addressed NPC in place while push-to-talk is held (never activates 0xB10 follow).
    void hold_for_ptt(runtime::RuntimeActorIdentity actor, core::CancellationToken token,
                      core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        std::scoped_lock lock{mutex_};
        if (suspended_ || token.is_cancelled() || actor.form_id == 0 || actor.form_id == 0x14 ||
            actor.origin_plugin.empty() || actor.playthrough_id.empty()) return;
        std::erase_if(entries_, [&](const auto& entry) {
            if (entry.hold.cancellation.is_cancelled()) return true;
            if (!same_actor(entry.hold.actor, actor)) {
                note_release_locked(entry.hold.actor.form_id, "new_listener");
                return true;
            }
            return false;
        });
        clear_static_reason(actor.form_id);
        for (auto& entry : entries_) {
            if (same_actor(entry.hold.actor, actor)) {
                entry.hold.cancellation = std::move(token);
                entry.expires = std::max(entry.expires, now + LISTEN_WAIT);
                entry.ptt_holding = true;
                entry.release_after.reset();
                return;
            }
        }
        if (entries_.size() < 16)
            entries_.push_back({{std::move(actor), std::move(token), false}, now + LISTEN_WAIT, false, true, false, std::nullopt});
    }

    // Game thread: chat closed. Releases any chat-only hold when no line was sent; promotes to reply hold on send.
    void on_chat_closed(bool line_sent, core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        std::scoped_lock lock{mutex_};
        if (line_sent) {
            for (auto& entry : entries_) {
                if (entry.chat_waiting) {
                    entry.chat_waiting = false;
                    entry.expires = std::max(entry.expires, now + REPLY_HOLD);
                    entry.release_after.reset();
                }
            }
            return;
        }
        std::erase_if(entries_, [&](const auto& entry) {
            if (entry.chat_waiting && !entry.ptt_holding) {
                note_release_locked(entry.hold.actor.form_id, "chat_closed");
                return true;
            }
            return false;
        });
    }

    // Game thread: PTT ended. Releases any PTT-only hold when cancelled or empty; promotes to reply hold on send.
    void on_ptt_ended(bool line_sent, core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        std::scoped_lock lock{mutex_};
        if (line_sent) {
            for (auto& entry : entries_) {
                if (entry.ptt_holding) {
                    entry.ptt_holding = false;
                    entry.expires = std::max(entry.expires, now + REPLY_HOLD);
                    entry.release_after.reset();
                }
            }
            return;
        }
        std::erase_if(entries_, [&](const auto& entry) {
            if (entry.ptt_holding && !entry.chat_waiting) {
                note_release_locked(entry.hold.actor.form_id, "chat_closed");
                return true;
            }
            return false;
        });
    }

    // Game thread: player walked more than WALK_AWAY_DISTANCE away from a held actor.
    void release_for_walk_away(const runtime::RuntimeActorIdentity& actor, double distance) {
        if (std::isfinite(distance) && distance <= WALK_AWAY_DISTANCE) return;
        std::scoped_lock lock{mutex_};
        std::erase_if(entries_, [&](const auto& entry) {
            if (same_actor(entry.hold.actor, actor)) {
                note_release_locked(entry.hold.actor.form_id, "player_left");
                return true;
            }
            return false;
        });
    }

    // Game thread: player entered combat — release all conversation holds immediately.
    void release_for_combat() {
        std::scoped_lock lock{mutex_};
        for (const auto& entry : entries_) note_release_locked(entry.hold.actor.form_id, "combat");
        entries_.clear();
    }

    // A87-1: an NPC that ended the conversation leaves it at once; the other participants keep their holds.
    // Erasing an entry that is already gone does nothing, so a second end is harmless.
    void release(const runtime::RuntimeActorIdentity& actor) {
        std::scoped_lock lock{mutex_};
        std::erase_if(entries_, [&](const auto& entry) {
            if (same_actor(entry.hold.actor, actor)) {
                note_release_locked(entry.hold.actor.form_id, "end_conversation");
                return true;
            }
            return false;
        });
    }
    [[nodiscard]] std::vector<runtime::RuntimeConversationHold> frame(bool busy, core::RuntimeGeneration generation,
            core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        std::scoped_lock lock{mutex_};
        std::erase_if(entries_, [&](auto& entry) {
            if (entry.hold.cancellation.is_cancelled() ||
                entry.hold.cancellation.generation() != generation || now >= entry.expires) {
                note_release_locked(entry.hold.actor.form_id, "reply_done");
                return true;
            }
            if (busy) {
                entry.seen_busy = true;
                entry.release_after.reset();
                return false;
            }
            if (entry.chat_waiting || entry.ptt_holding) return false;
            if (!entry.seen_busy) {
                note_release_locked(entry.hold.actor.form_id, "reply_done");
                return true;
            }
            if (!entry.release_after) entry.release_after = now + post_speech_release_;
            if (now >= *entry.release_after) {
                note_release_locked(entry.hold.actor.form_id, "reply_done");
                return true;
            }
            return false;
        });
        std::vector<runtime::RuntimeConversationHold> result;
        if (!suspended_) for (const auto& entry : entries_) result.push_back(entry.hold);
        return result;
    }
};
} // namespace synth::client
