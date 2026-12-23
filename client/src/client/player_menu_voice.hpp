// Voice My Dialogue Choices (synth.player_voice.menu_line.v1, protocol/v2/README.md "Player dialogue-menu voice").
//
// Flat only. Fallout 4 speaks the player's chosen dialogue line with its stock voice. When the server says the feature
// is on (Speak My Lines, Voice My Dialogue Choices and a player Voice Service), the flat pump mutes the stock voice of
// that line while it is on screen and plays the server's voice of the same words instead. Nothing is muted or played
// before the server said yes, so with the setting off the game behaves as before.
//
// Threads. Every method runs on the game thread except the lane tasks, which only park the server's answer in a shared
// slot that the next pump takes. Requests go to the session's own "menu_voice" lane, never the dialogue lanes.
//
// Probe. Each time the dialogue menu opens, at most once per `probe_spacing`, the client asks whether the feature is on.
// Line. A new player line on screen is muted and sent at once. Its voice plays when it arrives, unless an NPC line has
// started since or `line_timeout` passed. Fallout keeps its own timing, so the NPC may answer over a long voiced line.
#pragma once

#include "client/synth_client.hpp"
#include "core/cancellation.hpp"
#include "core/task_lanes.hpp"
#include "protocol/player_menu_voice_codec.hpp"

#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::client {

class PlayerMenuVoice final {
public:
    using Clock = std::chrono::steady_clock;
    using Audio = std::shared_ptr<const std::vector<std::byte>>;
    static constexpr std::string_view lane = "menu_voice";
    static constexpr auto probe_spacing = std::chrono::seconds{30};
    static constexpr auto line_timeout = std::chrono::seconds{12};

    struct Dependencies final {
        SynthClient& client;
        tasks::TaskLanes& lanes; // Must hold a lane named `lane`.
        const std::atomic_bool& terminal;
        core::CancellationToken cancellation;
        std::function<void(Audio, std::uint64_t)> play; // Game thread: queues the voiced line for this generation.
    };

    explicit PlayerMenuVoice(Dependencies dependencies) : dependencies_{std::move(dependencies)} {}

    PlayerMenuVoice(const PlayerMenuVoice&) = delete;
    PlayerMenuVoice& operator=(const PlayerMenuVoice&) = delete;

    // Game thread, every pump. True when the dialogue sampler must run for this feature.
    [[nodiscard]] bool wanted(std::uint64_t generation, bool dialogue_open, Clock::time_point now) {
        if (stopped()) return false;
        reset_for(generation);
        take_probe(now);
        if (dialogue_open && !dialogue_open_ && !probe_slot_ && now >= next_probe_) (void)submit(true, {}, now);
        dialogue_open_ = dialogue_open;
        return enabled_ && (dialogue_open || muting_ || line_slot_);
    }

    // Game thread, with the pump's sample. `player_info` is the INFO of the player's line on screen (0 for none,
    // nullopt when the sample could not be read). True while the stock voice of that line must stay muted.
    [[nodiscard]] bool observe(std::uint64_t generation, std::optional<unsigned> player_info, std::string_view text,
                               bool goodbye, bool npc_line, Clock::time_point now) {
        if (stopped() || generation != generation_) return false;
        take_line(now);
        if (!player_info) return muting_;
        if (npc_line && line_slot_) npc_started_ = true;
        if (*player_info == current_info_) return muting_;
        current_info_ = *player_info;
        muting_ = false;
        if (!enabled_ || current_info_ == 0 || line_slot_ || (goodbye && skip_goodbye_) || text.empty() ||
            text.size() > protocol_native::player_menu_voice_text_limit) return false;
        npc_started_ = false;
        muting_ = submit(false, {false, current_info_, std::string{text}, goodbye}, now);
        return muting_;
    }

private:
    // One request's answer, written once by the lane worker and taken by the game thread.
    struct AnswerSlot final {
        std::mutex mutex;
        bool answered{};
        std::optional<protocol_native::PlayerMenuVoiceAnswer> answer;
    };

    [[nodiscard]] bool stopped() const {
        return dependencies_.terminal.load(std::memory_order_acquire) || dependencies_.cancellation.is_cancelled();
    }

    // A new generation (load, new game, main menu) forgets everything; late answers of the old one are never taken.
    void reset_for(std::uint64_t generation) {
        if (generation_ == generation) return;
        generation_ = generation;
        probe_slot_.reset();
        line_slot_.reset();
        enabled_ = skip_goodbye_ = muting_ = npc_started_ = dialogue_open_ = false;
        current_info_ = 0;
        next_probe_ = {};
    }

    [[nodiscard]] static std::optional<std::optional<protocol_native::PlayerMenuVoiceAnswer>> take(
        std::shared_ptr<AnswerSlot>& slot, Clock::time_point now, Clock::time_point deadline) {
        if (!slot) return std::nullopt;
        std::optional<protocol_native::PlayerMenuVoiceAnswer> answer;
        {
            std::scoped_lock lock{slot->mutex};
            if (!slot->answered) {
                if (now < deadline) return std::nullopt;
            } else {
                answer = std::move(slot->answer);
            }
        }
        slot.reset();
        return answer;
    }

    void take_probe(Clock::time_point now) {
        const auto taken = take(probe_slot_, now, probe_deadline_);
        if (!taken) return;
        enabled_ = *taken && (*taken)->outcome == "enabled";
        skip_goodbye_ = enabled_ && (*taken)->skip_goodbye;
        if (!enabled_) muting_ = false;
    }

    void take_line(Clock::time_point now) {
        const auto taken = take(line_slot_, now, line_deadline_);
        if (!taken) return;
        const bool voiced = *taken && (*taken)->outcome == "voiced" && (*taken)->audio;
        if (*taken && (*taken)->outcome == "disabled") enabled_ = muting_ = false;
        if (voiced && !npc_started_ && now < line_deadline_ && dependencies_.play)
            dependencies_.play((*taken)->audio, generation_);
    }

    [[nodiscard]] bool submit(bool probe, protocol_native::PlayerMenuVoiceRequest request, Clock::time_point now) {
        auto slot = std::make_shared<AnswerSlot>();
        request.probe = probe;
        try {
            const auto result = dependencies_.lanes.try_submit(lane, tasks::TaskClass::background,
                tasks::TaskLanes::Clock::now() + line_timeout, dependencies_.cancellation,
                [client = &dependencies_.client, request = std::move(request), slot, generation = generation_](
                    const core::CancellationToken& token) {
                    std::optional<protocol_native::PlayerMenuVoiceAnswer> answer;
                    if (!token.is_cancelled())
                        answer = client->player_menu_voice(request, generation, [&token] { return token.is_cancelled(); });
                    std::scoped_lock lock{slot->mutex};
                    slot->answer = std::move(answer);
                    slot->answered = true;
                });
            if (result != tasks::SubmitResult::accepted) return false;
        } catch (...) {
            return false;
        }
        if (probe) {
            next_probe_ = now + probe_spacing;
            probe_deadline_ = now + line_timeout;
            probe_slot_ = std::move(slot);
        } else {
            line_deadline_ = now + line_timeout;
            line_slot_ = std::move(slot);
        }
        return true;
    }

    Dependencies dependencies_;
    std::shared_ptr<AnswerSlot> probe_slot_, line_slot_;
    std::uint64_t generation_{};
    unsigned current_info_{};
    Clock::time_point next_probe_{}, probe_deadline_{}, line_deadline_{};
    bool enabled_{}, skip_goodbye_{}, muting_{}, npc_started_{}, dialogue_open_{};
};

}  // namespace synth::client
