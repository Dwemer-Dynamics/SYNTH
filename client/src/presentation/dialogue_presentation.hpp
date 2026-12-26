#pragma once

#include "core/generation.hpp"
#include "core/cancellation.hpp"
#include "core/conversation_trace.hpp"
#include "presentation/scene_admission.hpp"

#include <algorithm>
#include <atomic>
#include <cstddef>
#include <deque>
#include <chrono>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <utility>

namespace synth::runtime { struct RuntimeFacingRequest; }

namespace synth::presentation {

// text_complete means the caption was active for its whole reading window (a text-only line, or voice that failed or
// was silent); the client reports it as text_presented. Cancelled or discarded captions never reach it.
// skipped is only ever reported to on_terminal, never stored: a line discarded before it started playing or
// reading, so the player heard none of it. A line discarded after it started is reported as discarded.
enum class DialogueDelivery { pending, playing, spoken, reading, text_complete, discarded, skipped };

// Bounded HUD notice for a confirmed NPC consume action (empty if either name is missing).
[[nodiscard]] inline std::string consume_notice_for(std::string_view actor_name, std::string_view item_name) {
    if (actor_name.empty() || item_name.empty()) return {};
    return "[SYNTH] " + std::string{actor_name} + " consumes " + std::string{item_name} + ".";
}

// Bounded HUD notice for a closing dialogue line's fixed action_feedback code.
// Never displays untrusted model text: item_missing re-checks the short plain item name.
[[nodiscard]] inline std::string format_action_feedback_notice(
    std::string_view code, std::string_view item_name, std::string_view speaker_name) {
    if (code == "unclear") return "SYNTH: Please be more specific about the action.";
    if (code == "unavailable") return "SYNTH: Could not process that action. Try again.";
    if (code != "item_missing" || speaker_name.empty() || item_name.empty() || item_name.size() > 40 ||
        item_name.front() == ' ' || item_name.back() == ' ') {
        return {};
    }
    const bool plain = std::ranges::all_of(item_name, [](char ch) {
        const auto byte = static_cast<unsigned char>(ch);
        return byte >= 0x80U || (byte >= 'a' && byte <= 'z') || (byte >= 'A' && byte <= 'Z') ||
               (byte >= '0' && byte <= '9') || ch == ' ' || ch == '\'' || ch == '-' || ch == '.';
    });
    if (!plain) return {};
    return "[SYNTH] " + std::string{speaker_name} + " has no " + std::string{item_name} + ".";
}

struct DialogueCaption final {
    std::uint64_t generation{};
    std::string speaker;
    std::string text;
    core::CancellationToken cancellation;
    std::shared_ptr<const runtime::RuntimeFacingRequest> facing;
    // Audio, fallback presentation and continuation share this one utterance outcome.
    std::shared_ptr<std::atomic<DialogueDelivery>> delivery{
        std::make_shared<std::atomic<DialogueDelivery>>(DialogueDelivery::pending)};
    std::shared_ptr<diagnostics::ConversationTrace> trace;
    std::string request_id, line_id;
    std::uint64_t context_sequence{};
    std::shared_ptr<SceneAdmission> admission;
    // Optional copy-only sink for the first terminal delivery (spoken, text_complete or discarded).
    // It runs inside playback/presentation teardown and must only enqueue a bounded copy.
    std::function<void(DialogueDelivery terminal, bool cancelled)> on_terminal;
    // Optional copy-only lifecycle hook invoked once on any terminal delivery without altering on_terminal presence.
    std::function<void()> on_finish{};
    // Optional copy-only action_feedback HUD notice hook, invoked once on terminal delivery without altering on_terminal.
    std::function<void(DialogueDelivery terminal, bool cancelled)> on_feedback{};
    // Copies share one publication boundary. A prepared parent can owe one terminal reply.
    struct TerminalState {
        std::atomic_bool reported{};
        std::atomic_bool finished{};
        std::atomic_bool feedback_reported{};
        std::mutex mutex;
        bool published{}, reply_interrupted{};
        std::shared_ptr<const DialogueCaption> reply;
    };
    std::shared_ptr<TerminalState> terminal_state{std::make_shared<TerminalState>()};
    // Presentation only, written by the game-thread present_caption_once: the caption has reached a
    // sink that cannot retract it. Shared like delivery so requeued or copied values keep it; it is
    // independent of delivery and receipts and never means delivered or heard.
    std::shared_ptr<std::atomic_bool> posted{std::make_shared<std::atomic_bool>(false)};

    // Consumed once by the flat game thread on presentation, even if a paused caption resumes later.
    mutable bool recent_npc_pending{};
    std::optional<std::uint64_t> spectator_revision{};
    mutable bool stumble_observed{};  // Game thread only. A text caption may resume after speech.
    std::weak_ptr<const DialogueCaption> preceding_player{};
    // speech.gesture.v1 (flat): the retained speaker and the idle (plugin and local FormID) it plays once as this line starts.
    struct Gesture { std::uint32_t speaker_form_id{}; std::string speaker_plugin, playthrough_id, cue, idle_plugin; std::uint32_t idle_form_id{}; };
    std::optional<Gesture> gesture{};
    // Optional server-resolved facial expression for a retained NPC speaker.
    struct Expression { std::uint32_t speaker_form_id{}; std::string emotion; float strength{0.9F}; bool clear_on_end{}; };
    std::optional<Expression> expression{};
    mutable bool gesture_attempted{};  // Game thread only, including interrupted text that resumes.
    mutable double reading_fraction{};  // Active reading time excludes pauses and voice interruptions.
    std::optional<std::uint64_t> drunk_until_ticks{};  // Only ordinary retained NPCs. Zero clears a previous reply.

    bool prepare_rechat{};  // Enrolled, negotiated parent. Never eligible for a directed cut.
    bool music_song_intro{}; // music.performance.v1: spoken intro preceding a sung performance.
    bool music_song{};       // music.performance.v1: full-duration sung performance (never silent text fallback).
    bool silent_player_echo{}; // Text-only player echo (no TTS audio).
    bool echo_holds_reply{};   // speak_player_lines=true: hold echo for full reading time and gate NPC replies.
    bool hide_subtitle{};      // Cheat Mode / compliance direction: never display as an in-world subtitle.
    // Optional origin timestamp when a local typed echo already began displaying at Send (avoids doubling hold).
    mutable std::optional<std::chrono::steady_clock::time_point> started_at{};

    // Both playback and captions check this without blocking the game thread or the media worker.
    [[nodiscard]] bool waiting_for_player() const noexcept {
        const auto player = preceding_player.lock();
        if (!player || player->cancellation.is_cancelled()) return false;
        const auto state = player->delivery->load(std::memory_order_acquire);
        // Playback destruction marks discarded before handing its retained caption to the fallback queue.
        // An actual discard releases the last owner or rejects the scene.
        return !player->scene_rejected() && state != DialogueDelivery::spoken && state != DialogueDelivery::text_complete;
    }

    [[nodiscard]] bool scene_ready(core::SnapshotClock::time_point now) const noexcept {
        return !waiting_for_player() && (!admission || admission->ready(now));
    }
    [[nodiscard]] bool scene_rejected() const noexcept {
        return admission && admission->rejected.load(std::memory_order_acquire);
    }

    // Record playback independently of the order in which receipts may be published.
    DialogueDelivery record_delivery(DialogueDelivery state) const noexcept {
        if (admission && state == DialogueDelivery::playing) admission->started.store(true, std::memory_order_release);
        const auto previous = delivery->exchange(state, std::memory_order_acq_rel);
        if (trace && previous != state && state != DialogueDelivery::pending) {
            try {
                const auto stage = state == DialogueDelivery::playing ? diagnostics::ConversationStage::playing :
                    state == DialogueDelivery::spoken ? diagnostics::ConversationStage::spoken :
                    state == DialogueDelivery::reading ? diagnostics::ConversationStage::reading :
                    state == DialogueDelivery::text_complete ? diagnostics::ConversationStage::text_complete : diagnostics::ConversationStage::discarded;
                trace->record(stage,generation,context_sequence,request_id,line_id);
            } catch (...) {} // Diagnostics cannot change delivery or escape an audio teardown callback.
        }
        return previous;
    }

    // Freeze playback now, but publish after the parent even when the borrowed voice must halt first.
    void finish_reply(const std::shared_ptr<const DialogueCaption>& child, bool interrupted) const noexcept {
        const auto state = interrupted ? DialogueDelivery::discarded : DialogueDelivery::spoken;
        child->record_delivery(state);
        if (child->on_finish && !child->terminal_state->finished.exchange(true, std::memory_order_acq_rel)) {
            try { child->on_finish(); } catch (...) {}
        }
        if (child->on_feedback && !child->terminal_state->feedback_reported.exchange(true, std::memory_order_acq_rel)) {
            try { child->on_feedback(state, interrupted); } catch (...) {}
        }
        if (!child->on_terminal || child->terminal_state->reported.exchange(true)) return;
        {
            std::scoped_lock lock{terminal_state->mutex};
            if (on_terminal && !terminal_state->published) {
                terminal_state->reply = child;
                terminal_state->reply_interrupted = interrupted;
                return;
            }
        }
        try { child->on_terminal(state, interrupted); } catch (...) {}
    }

    // An explicit playback cut can precede cancellation of the owning request.
    void mark_delivery(DialogueDelivery state, bool interrupted = false) const noexcept {
        const auto previous = record_delivery(state);
        if (on_finish && (state == DialogueDelivery::spoken || state == DialogueDelivery::text_complete ||
            state == DialogueDelivery::discarded) && !terminal_state->finished.exchange(true, std::memory_order_acq_rel)) {
            try { on_finish(); } catch (...) {}
        }
        if (on_feedback && (state == DialogueDelivery::spoken || state == DialogueDelivery::text_complete ||
            state == DialogueDelivery::discarded) && !terminal_state->feedback_reported.exchange(true, std::memory_order_acq_rel)) {
            const auto reported = state == DialogueDelivery::discarded && previous == DialogueDelivery::pending
                ? DialogueDelivery::skipped : state;
            const bool drained = prepare_rechat && state == DialogueDelivery::spoken;
            try { on_feedback(reported, !drained && (interrupted || cancellation.is_cancelled() || scene_rejected())); } catch (...) {}
        }
        if (on_terminal && (state == DialogueDelivery::spoken || state == DialogueDelivery::text_complete ||
            state == DialogueDelivery::discarded) && !terminal_state->reported.exchange(true, std::memory_order_acq_rel)) {
            const auto reported = state == DialogueDelivery::discarded && previous == DialogueDelivery::pending
                ? DialogueDelivery::skipped : state;
            // Playback already observed an empty buffer after Start. A turn replacement before
            // the next pump cannot retroactively interrupt that completed parent.
            const bool drained = prepare_rechat && state == DialogueDelivery::spoken;
            try { on_terminal(reported, !drained && (interrupted || cancellation.is_cancelled() || scene_rejected())); } catch (...) {}
            if (prepare_rechat) {
                std::shared_ptr<const DialogueCaption> reply;
                bool cut{};
                {
                    std::scoped_lock lock{terminal_state->mutex};
                    terminal_state->published = true;
                    reply = std::move(terminal_state->reply);
                    cut = terminal_state->reply_interrupted;
                }
                if (reply) try { reply->on_terminal(cut ? DialogueDelivery::discarded : DialogueDelivery::spoken, cut); } catch (...) {}
            }
        }
    }

    [[nodiscard]] bool delivered() const noexcept {
        const auto state = delivery->load(std::memory_order_acquire);
        return !cancellation.is_cancelled() && !scene_rejected() &&
            (state == DialogueDelivery::spoken || state == DialogueDelivery::text_complete);
    }
};

// Spoken captions travel with their audio; only text-only replies use a reading timer.
class DialogueCaptions final {
public:
    using Clock = std::chrono::steady_clock;
    using Caption = std::shared_ptr<const DialogueCaption>;

    // The host takes a shared value, releases this lock, then performs native capture.
    [[nodiscard]] Caption validation_candidate(Clock::time_point now) {
        std::unique_lock lock{mutex_,std::try_to_lock};
        if (!lock.owns_lock()) return {};
        const auto due = [now](const Caption& value) {
            return value && value->admission && !value->cancellation.is_cancelled() &&
                !value->scene_rejected() && !value->waiting_for_player() && !value->scene_ready(now);
        };
        if (due(active_)) return active_;
        return !pending_.empty() && due(pending_.front()) ? pending_.front() : Caption{};
    }

    void enqueue(Caption caption) {
        if (!caption || caption->text.empty() || caption->text.size() > 8192 ||
            caption->cancellation.is_cancelled()) return;
        if (caption->hide_subtitle) {
            caption->mark_delivery(DialogueDelivery::text_complete);
            return;
        }
        std::scoped_lock lock{mutex_};
        if (pending_.size() == 16) {
            pending_.front()->mark_delivery(DialogueDelivery::discarded);
            pending_.pop_front();
        }
        insert_ordered(std::move(caption));
    }

    // Playback errors are reported on the game thread; keep their caption pending on contention.
    void enqueue_failed(Caption& caption) {
        if (!caption) return;
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock()) return;
        if (pending_.size() == 16) {
            pending_.front()->mark_delivery(DialogueDelivery::discarded);
            pending_.pop_front();
        }
        insert_ordered(std::move(caption));
    }

    [[nodiscard]] Caption frame(std::uint64_t generation, Caption spoken, bool paused,
                                Clock::time_point now) {
        // A contended worker queue must never stall Fallout's update.
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock()) return {};
        const auto valid = [generation](const Caption& value) {
            return value && value->generation == generation && !value->cancellation.is_cancelled() && !value->scene_rejected();
        };
        std::erase_if(pending_, [&](const Caption& value) {
            if (valid(value)) return false;
            if (value) value->mark_delivery(DialogueDelivery::discarded);
            return true;
        });
        if (active_ && !valid(active_)) {
            active_->mark_delivery(DialogueDelivery::discarded);
            active_.reset();
        }
        const auto delta = last_frame_ == Clock::time_point{} || now < last_frame_
                             ? Clock::duration{} : now - last_frame_;
        last_frame_ = now;
        // A voiced reply preempting a silent player echo retires the echo immediately so it never
        // re-flashes after the NPC finishes and captions_idle() unblocks Rechat prefetch.
        if (!paused && valid(spoken) && active_ && active_->silent_player_echo) {
            active_->mark_delivery(DialogueDelivery::text_complete);
            active_.reset();
        }
        if (paused || valid(spoken)) {
            if (active_) expires_ += delta;
            return (paused || (spoken && spoken->hide_subtitle)) ? Caption{} : spoken;
        }
        if (active_ && !active_->scene_ready(now)) { expires_ += delta; return {}; }
        // A ready non-echo reply or a server-confirmed echo_holds_reply preempts a non-holding silent player echo
        // immediately so text-only replies never stall and held echoes take over cleanly.
        if (active_ && active_->silent_player_echo && !active_->echo_holds_reply &&
            !pending_.empty() && (!pending_.front()->silent_player_echo || pending_.front()->echo_holds_reply) &&
            pending_.front()->scene_ready(now)) {
            active_->mark_delivery(DialogueDelivery::text_complete);
            active_.reset();
        }
        if (active_ && now >= expires_) {
            active_->mark_delivery(DialogueDelivery::text_complete);
            active_.reset();
        }
        if (!active_ && !pending_.empty() && pending_.front()->scene_ready(now)) {
            active_ = std::move(pending_.front());
            pending_.pop_front();
            active_->mark_delivery(DialogueDelivery::reading);
            // Byte count is conservative for non-ASCII; preserve the complete text.
            const auto start_base = (active_->started_at && *active_->started_at <= now)
                ? *active_->started_at : now;
            expires_ = start_base + reading_duration();
            if (now >= expires_) {
                active_->mark_delivery(DialogueDelivery::text_complete);
                active_.reset();
            }
        }
        if (active_ && active_->gesture) {
            active_->reading_fraction = std::clamp(1.0 - std::chrono::duration<double, std::milli>(expires_ - now).count()
                / static_cast<double>(reading_duration().count()), 0.0, 1.0);
        }
        return active_;
    }

    // A contended presentation queue is busy, never permission to advance a conversation.
    [[nodiscard]] bool idle() {
        std::unique_lock lock{mutex_, std::try_to_lock};
        return lock.owns_lock() && !active_ && pending_.empty();
    }

    // Filler admission treats active or queued non-holding silent player echo previews
    // as idle so instant local typed echo never cancels FillerTurn before or after subtitle_frame().
    [[nodiscard]] bool idle_for_filler() {
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock()) return false;
        const auto non_holding_echo = [](const Caption& caption) noexcept {
            return caption && caption->silent_player_echo && !caption->echo_holds_reply;
        };
        if (active_ && !non_holding_echo(active_)) return false;
        for (const auto& queued : pending_) {
            if (!non_holding_echo(queued)) return false;
        }
        return true;
    }

private:
    // Keep optional silent mouth movement on the same timer as the active caption.
    // A silent player echo with speak_player_lines off keeps a short 2-second timer and does not hold replies.
    // With echo_holds_reply on, align the lower clamp to 2000ms to match LineTiming::readingTime().
    [[nodiscard]] std::chrono::milliseconds reading_duration() const noexcept {
        if (active_->silent_player_echo && !active_->echo_holds_reply) {
            return std::chrono::milliseconds{2000};
        }
        const std::size_t min_ms = active_->echo_holds_reply ? 2000U : 3000U;
        return std::chrono::milliseconds{std::clamp<std::size_t>(1500 + active_->text.size() * 55, min_ms, 30000)};
    }

    // A late player fallback must precede any text already waiting for that same player.
    void insert_ordered(Caption caption) {
        const auto before = std::find_if(pending_.begin(), pending_.end(), [&](const Caption& queued) {
            return queued->preceding_player.lock() == caption;
        });
        pending_.insert(before, std::move(caption));
    }

    std::mutex mutex_;
    std::deque<Caption> pending_;
    Caption active_;
    Clock::time_point expires_{};
    Clock::time_point last_frame_{};
};

// Game thread: hands the caption chosen by DialogueCaptions::frame to a sink that cannot retract its
// output (the VR HUD message) at most once per caption lifetime. frame() keeps FIFO, pause and scene
// admission; ownership is re-checked here, at display, so a cancelled, replaced, rejected or stale
// caption never reaches the sink. The posted mark lives on the caption itself, so a failed spoken
// line requeued as text, or a text caption resumed after any number of spoken ones, is not reposted
// and no owner history is kept. Delivery state is untouched: text completion stays with the reading
// window and heard receipts with playback. Once posted, a message cannot be withdrawn.
template <class Sink>
bool present_caption_once(const DialogueCaptions::Caption& caption, std::uint64_t generation, Sink&& sink) {
    if (!caption || caption->generation != generation || caption->text.empty() ||
        caption->cancellation.is_cancelled() || caption->scene_rejected() ||
          (caption->admission && caption->admission->companion_speaker_form_id != 0 &&
              !caption->scene_ready(core::SnapshotClock::now())) ||
        caption->posted->exchange(true, std::memory_order_acq_rel)) return false;
    if (caption->admission) caption->admission->started.store(true, std::memory_order_release);
    sink(*caption);
    return true;
}

// Bounded system-notification queue: any thread pushes copied text and the game-thread pump drains
// it. Dialogue never enters it, so cancelling a turn cannot leave its text stranded here.
class NotificationQueue final {
public:
    static constexpr std::size_t capacity = 16;

    void push(std::string message) {
        if (message.empty()) return;
        std::scoped_lock lock{mutex_};
        if (pending_.size() == capacity) pending_.pop_front();
        pending_.push_back(std::move(message));
    }

    template <class Present>
    void drain(Present&& present) {
        std::deque<std::string> drained;
        {
            std::scoped_lock lock{mutex_};
            drained.swap(pending_);
        }
        for (const auto& message : drained) present(message);
    }

private:
    std::mutex mutex_;
    std::deque<std::string> pending_;
};

struct Subtitle final {
    core::RuntimeGeneration generation;
    std::string speaker_id;
    std::string text;
};

enum class SubtitleResult { accepted, empty, too_long, stale_generation, terminal };

class PassiveSubtitles final {
public:
    PassiveSubtitles(core::RuntimeGeneration generation,
                     std::size_t maximum_entries = 4,
                     std::size_t maximum_text_bytes = 512)
        : generation_{generation},
          maximum_entries_{maximum_entries},
          maximum_text_bytes_{maximum_text_bytes} {
        if (!generation.valid() || maximum_entries == 0 || maximum_text_bytes == 0) {
            throw std::invalid_argument{"subtitle state requires valid non-zero bounds"};
        }
    }

    [[nodiscard]] SubtitleResult show(Subtitle subtitle) {
        if (terminal_) return SubtitleResult::terminal;
        if (subtitle.generation != generation_) return SubtitleResult::stale_generation;
        if (subtitle.text.empty()) return SubtitleResult::empty;
        if (subtitle.text.size() > maximum_text_bytes_) return SubtitleResult::too_long;
        if (entries_.size() == maximum_entries_) entries_.pop_front();
        entries_.push_back(std::move(subtitle));
        return SubtitleResult::accepted;
    }

    void bind_generation(core::RuntimeGeneration generation) {
        if (!generation.valid()) throw std::invalid_argument{"subtitle generation must be valid"};
        entries_.clear();
        generation_ = generation;
    }

    void hard_halt() noexcept { entries_.clear(); terminal_ = true; }
    [[nodiscard]] const std::deque<Subtitle>& entries() const noexcept { return entries_; }
    [[nodiscard]] bool terminal() const noexcept { return terminal_; }

private:
    core::RuntimeGeneration generation_;
    std::size_t maximum_entries_;
    std::size_t maximum_text_bytes_;
    std::deque<Subtitle> entries_;
    bool terminal_{};
};

enum class PresentationCapability { lipsync, facing };
enum class CapabilityState { unavailable, ready, failed };

struct CapabilityStatus final {
    CapabilityState lipsync{CapabilityState::unavailable};
    CapabilityState facing{CapabilityState::unavailable};
    std::string lipsync_error;
    std::string facing_error;
};

class OptionalPerformance final {
public:
    void ready(PresentationCapability capability) {
        state(capability) = CapabilityState::ready;
        error(capability).clear();
    }

    void fail(PresentationCapability capability, std::string message) {
        state(capability) = CapabilityState::failed;
        error(capability) = message.empty() ? "unspecified capability failure" : std::move(message);
    }

    [[nodiscard]] bool attempt(PresentationCapability capability) const noexcept {
        return state(capability) == CapabilityState::ready;
    }

    [[nodiscard]] bool audio_blocked() const noexcept { return false; }
    [[nodiscard]] const CapabilityStatus& status() const noexcept { return status_; }

    void clear() noexcept { status_ = {}; }

private:
    [[nodiscard]] CapabilityState& state(PresentationCapability capability) noexcept {
        return capability == PresentationCapability::lipsync ? status_.lipsync : status_.facing;
    }
    [[nodiscard]] const CapabilityState& state(PresentationCapability capability) const noexcept {
        return capability == PresentationCapability::lipsync ? status_.lipsync : status_.facing;
    }
    [[nodiscard]] std::string& error(PresentationCapability capability) noexcept {
        return capability == PresentationCapability::lipsync ? status_.lipsync_error : status_.facing_error;
    }

    CapabilityStatus status_;
};

struct HaltReport final {
    std::size_t subtitles_cleared{};
    bool optional_state_cleared{};
    bool terminal_cancellation{};
};

class PresentationState final {
public:
    explicit PresentationState(core::RuntimeGeneration generation) : subtitles_{generation} {}

    [[nodiscard]] HaltReport hard_halt() noexcept {
        const auto count = subtitles_.entries().size();
        subtitles_.hard_halt();
        optional_.clear();
        return {count, true, true};
    }

    PassiveSubtitles& subtitles() noexcept { return subtitles_; }
    OptionalPerformance& optional() noexcept { return optional_; }

private:
    PassiveSubtitles subtitles_;
    OptionalPerformance optional_;
};

}  // namespace synth::presentation
