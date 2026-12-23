// Voice Silent Game Lines (dialogue.silent_lines.v1, protocol/v2/README.md).
//
// Flat only. Some game lines, mostly from mods, have a subtitle but no voice file. When the server's init grant says the
// feature is on, the flat pump hands every line on screen to this class, which asks the server for a silent one in the
// NPC's own voice and plays it. The game keeps its own timing and skips past a silent line quickly, so up to
// `waiting_limit` lines wait here and are spoken in order.
//
// Threads. Every method runs on the game thread except the lane tasks, which only park the server's answer in a shared
// slot. Requests go to the session's own "silent_line" lane, never the dialogue lanes.
//
// A line waits for its voice from the moment no other SYNTH voice plays; after the grant's wait it stays silent. The next line
// the same NPC says aloud, a new player line, an interruption or a load ends the current line and drops waiting ones.
#pragma once

#include "client/synth_client.hpp"
#include "core/cancellation.hpp"
#include "core/event_witness.hpp"
#include "core/task_lanes.hpp"
#include "protocol/silent_line_codec.hpp"

#include <algorithm>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::client {

class SilentLineVoice final {
public:
    using Clock = std::chrono::steady_clock;
    using Audio = std::shared_ptr<const std::vector<std::byte>>;
    static constexpr std::string_view lane = "silent_line";
    static constexpr std::size_t waiting_limit = 3;
    static constexpr auto request_timeout = std::chrono::seconds{12};
    // The same line counts as said again once it has been off the screen this long.
    static constexpr auto repeat_after = std::chrono::seconds{3};
    // Time to fetch a voice the server already has, on top of the player's own wait.
    static constexpr auto answer_allowance = std::chrono::milliseconds{250};
    // However busy SYNTH is, an older line belongs to a moment that has passed.
    static constexpr auto longest_wait = std::chrono::seconds{15};
    static constexpr auto longest_hold = std::chrono::seconds{15};

    struct Dependencies final {
        SynthClient& client;
        tasks::TaskLanes& lanes; // Must hold a lane named `lane`.
        core::CancellationToken cancellation;
        std::function<bool(Audio, const core::DialogueLine&, std::uint64_t)> play; // Queues the voice of one line.
        std::function<void()> stop; // Ends the line `play` queued.
        std::function<bool()> idle; // No SYNTH voice is playing or queued.
    };

    // What the flat sampler read this pump.
    struct Observed final {
        const core::DialogueLine* line{}; // A nearby NPC's line on screen, or none.
        std::optional<bool> silent; // Whether that line has no voice file; empty while that is not certain yet.
        bool dialogue_open{}; // The player's own dialogue menu.
        unsigned player_info{}; // The player's line on screen, 0 for none.
    };

    explicit SilentLineVoice(Dependencies dependencies) : dependencies_{std::move(dependencies)} {}

    SilentLineVoice(const SilentLineVoice&) = delete;
    SilentLineVoice& operator=(const SilentLineVoice&) = delete;

    // Every pump while the server's grant is on. `free_to_speak` is false while SYNTH has something of its own to say,
    // the player is speaking or the line belongs to an authored dub. True while Hold Next Choice must hold new presses.
    [[nodiscard]] bool observe(std::uint64_t generation, const protocol_native::SilentLines& grant, const Observed& seen,
                               bool free_to_speak, Clock::time_point now) {
        if (generation_ != generation) {
            clear();
            generation_ = generation;
            handled_ = {};
            player_info_ = 0;
        }
        // Time without a pump (a pause) does not count as the line having left the screen.
        if (now - last_pump_ > std::chrono::seconds{1}) last_seen_ += now - last_pump_;
        last_pump_ = now;
        if (dependencies_.idle()) playing_.reset();
        else last_end_ = now;
        if (seen.player_info != 0 && seen.player_info != player_info_) clear();
        if (seen.player_info != 0 || seen.line) player_info_ = seen.player_info;
        if (seen.line && seen.silent) {
            const auto& line = *seen.line;
            if (line != handled_ || now - last_seen_ >= repeat_after) {
                handled_ = line;
                if (!*seen.silent) drop_speaker(line.speaker.form_id);
                else if ((seen.dialogue_open || grant.scenes) && free_to_speak && waiting_.size() < waiting_limit)
                    submit(line, seen.dialogue_open, now);
            }
        }
        if (seen.line && *seen.line == handled_) last_seen_ = now;
        speak_next(grant, free_to_speak, now);
        const bool holding = grant.hold_choice && seen.dialogue_open &&
            (playing_ ? playing_->menu : !waiting_.empty() && waiting_.front().menu);
        if (!holding) hold_since_.reset();
        else if (!hold_since_) hold_since_ = now;
        return hold_since_ && now - *hold_since_ < longest_hold;
    }

    void clear() {
        waiting_.clear();
        if (std::exchange(playing_, std::nullopt)) dependencies_.stop();
    }

private:
    // One request's answer, written once by the lane worker and taken by the game thread.
    struct AnswerSlot final {
        std::mutex mutex;
        bool answered{};
        Audio audio;
    };
    struct Waiting final {
        core::DialogueLine line;
        std::shared_ptr<AnswerSlot> slot;
        Clock::time_point seen;
        bool menu{};
    };
    struct Playing final {
        std::uint32_t speaker{};
        bool menu{};
    };

    // The NPC is speaking for itself again.
    void drop_speaker(std::uint32_t form_id) {
        std::erase_if(waiting_, [form_id](const Waiting& entry) { return entry.line.speaker.form_id == form_id; });
        if (playing_ && playing_->speaker == form_id) {
            playing_.reset();
            dependencies_.stop();
        }
    }

    // Starts the first waiting line whose voice is here. A late voice is dropped; the server keeps it for the next time.
    void speak_next(const protocol_native::SilentLines& grant, bool free_to_speak, Clock::time_point now) {
        while (!playing_ && !waiting_.empty()) {
            auto& next = waiting_.front();
            if (now >= std::max(next.seen, last_end_) + std::chrono::milliseconds{grant.wait_ms} + answer_allowance ||
                now - next.seen >= longest_wait) {
                waiting_.pop_front();
                continue;
            }
            {
                std::scoped_lock lock{next.slot->mutex};
                if (!next.slot->answered) return;
            }
            // Answered slots are never written again.
            if (next.slot->audio) {
                if (!free_to_speak || !dependencies_.idle()) return;
                if (dependencies_.play(next.slot->audio, next.line, generation_))
                    playing_ = Playing{next.line.speaker.form_id, next.menu};
            }
            waiting_.pop_front();
        }
    }

    void submit(const core::DialogueLine& line, bool menu, Clock::time_point now) {
        try {
            auto slot = std::make_shared<AnswerSlot>();
            const auto result = dependencies_.lanes.try_submit(lane, tasks::TaskClass::background,
                tasks::TaskLanes::Clock::now() + request_timeout, dependencies_.cancellation,
                [client = &dependencies_.client, slot, generation = generation_,
                 request = protocol_native::SilentLineRequest{line.speaker.form_id, line.speaker.origin_plugin,
                                                              line.speaker.playthrough_id, line.text}](
                    const core::CancellationToken& token) {
                    auto audio = client->silent_line(request, generation, [&token] { return token.is_cancelled(); });
                    std::scoped_lock lock{slot->mutex};
                    slot->audio = std::move(audio);
                    slot->answered = true;
                });
            if (result == tasks::SubmitResult::accepted) waiting_.push_back({line, std::move(slot), now, menu});
        } catch (const std::exception&) {
            // Out of memory or a closing lane: the line stays silent.
        }
    }

    Dependencies dependencies_;
    std::deque<Waiting> waiting_;
    std::optional<Playing> playing_;
    std::optional<Clock::time_point> hold_since_;
    core::DialogueLine handled_;
    Clock::time_point last_seen_{}, last_end_{}, last_pump_{};
    std::uint64_t generation_{};
    unsigned player_info_{};
};

}  // namespace synth::client
