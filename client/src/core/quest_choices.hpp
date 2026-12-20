#pragma once

#include "protocol/json.hpp"

#include <algorithm>
#include <chrono>
#include <cstdint>
#include <deque>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace synth::core {

// The RPC reader can request a short observation window. Only the game pump publishes
// offers and receipts. A stock button press alone never proves which INFO actually ran.
class QuestChoices final {
public:
    using Clock = std::chrono::steady_clock;
    struct Option {
        unsigned slot{}, info{}, reply{};
        std::string words;
        bool operator==(const Option&) const = default;
    };
    struct Scene {
        unsigned speaker{}, cell{}, scene{}, quest{}, phase{}, stage{}, action{};
        std::vector<Option> options;
        bool operator==(const Scene&) const = default;
    };

    void request(Clock::time_point now) {
        std::lock_guard lock(mutex_);
        if (now >= until_) clear();
        until_ = now + std::chrono::seconds(30);
    }

    bool wanted(Clock::time_point now) {
        std::lock_guard lock(mutex_);
        return now < until_;
    }

    void cancel() {
        std::lock_guard lock(mutex_);
        clear();
        until_ = {};
    }

    void publish(Clock::time_point now, std::uint64_t generation, const std::string& playthrough,
                 Scene current, unsigned playerInfo, unsigned replyInfo, bool ambiguousLine = false) {
        std::lock_guard lock(mutex_);
        if (now >= until_ || generation != generation_ || playthrough != playthrough_ ||
            !current.speaker || current.speaker != scene_.speaker || current.cell != scene_.cell ||
            current.scene != scene_.scene || current.quest != scene_.quest ||
            current.phase != scene_.phase || current.stage != scene_.stage || now - sampled_ > std::chrono::seconds(1))
            clear();
        if (now >= until_ || !current.speaker) return;
        generation_ = generation;
        playthrough_ = playthrough;
        sampled_ = now;
        while (!runs_.empty() && now - runs_.front() >= std::chrono::hours(1)) runs_.pop_front();
        if (!current.options.empty()) {
            // Wait for a clean menu sample before associating any subsequent subtitles.
            if (playerInfo || replyInfo || ambiguousLine) { clear(); return; }
            if (scene_ != current || selected_ || gap_) {
                clear();
                scene_ = std::move(current);
                expires_ = now + std::chrono::seconds(45);
                ++serial_;
            }
            return;
        }
        // Keep an unchanged, expired menu retired across polling. No late receipt can revive it.
        if (scene_.options.empty() || now >= expires_) return;
        if (ambiguousLine || (replyInfo && (!selected_ || playerInfo))) { clear(); return; }
        if (!gap_) gap_ = now;
        if (now - *gap_ > std::chrono::seconds(15)) { clear(); return; }
        if (playerInfo && !selected_) {
            const auto match = std::ranges::find(scene_.options, playerInfo, &Option::info);
            if (match == scene_.options.end() || !offered_ || runs_.size() >= limit) { clear(); return; }
            selected_ = *match;
            runs_.push_back(now);
        }
        if (selected_ && playerInfo && playerInfo != selected_->info) { clear(); return; }
        if (selected_ && replyInfo) {
            if (selected_->reply != replyInfo) { clear(); return; }
            replied_ = true;
        }
    }

    json::Value read(Clock::time_point now, std::uint64_t generation, const std::string& playthrough) {
        std::lock_guard lock(mutex_);
        if (now >= until_ || now >= expires_ || now - sampled_ > std::chrono::milliseconds(500) ||
            generation != generation_ || playthrough != playthrough_ || scene_.options.empty() ||
            (gap_ && !selected_) || (!selected_ && runs_.size() >= limit)) return {};
        json::Value::Array options;
        for (const auto& option : scene_.options) {
            options.emplace_back(json::Value::Object{{"slot", int(option.slot)}, {"info", std::uint64_t(option.info)},
                {"reply", std::uint64_t(option.reply)}, {"words", option.words}});
        }
        offered_ = true;
        return json::Value::Object{{"serial", serial_}, {"speaker", std::uint64_t(scene_.speaker)},
            {"quest", std::uint64_t(scene_.quest)}, {"scene", std::uint64_t(scene_.scene)},
            {"stage", int(scene_.stage)}, {"options", std::move(options)},
            {"selected", selected_ ? std::uint64_t(selected_->info) : 0}, {"replied", replied_}};
    }

private:
    void clear() {
        scene_ = {};
        selected_.reset();
        gap_.reset();
        offered_ = replied_ = false;
    }

    static constexpr std::size_t limit = 6;
    std::mutex mutex_;
    Clock::time_point until_{}, sampled_{}, expires_{};
    std::optional<Clock::time_point> gap_;
    std::uint64_t generation_{}, serial_{};
    std::string playthrough_;
    Scene scene_;
    std::optional<Option> selected_;
    bool offered_{}, replied_{};
    std::deque<Clock::time_point> runs_; // Process-wide ceiling survives reloads and session changes.
};

inline QuestChoices quest_choices;

} // namespace synth::core
