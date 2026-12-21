// Automatic item descriptions: which item to report next (synth.item.describe.v1, protocol/v2/README.md).
//
// Threads. note() runs on the game thread with each periodic snapshot. It owns the reported set and reads the item's text
// through IFalloutRuntime there. The request goes to the session's own "items" lane, never the dialogue lanes; the lane
// worker only parks the server's outcome in a shared slot, which the next note() takes.
//
// Pace. Each base form is reported at most once per generation, one request at a time, at least `spacing` apart. Items
// the player looks at come first, then held items, then the player's equipped and carried items. The server answers
// `disabled` or `no_connector` when the feature is off, and the client then reports nothing more this generation.
#pragma once

#include "client/synth_client.hpp"
#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include "core/task_lanes.hpp"
#include "fallout/fallout_runtime.hpp"

#include <atomic>
#include <chrono>
#include <cstdint>
#include <memory>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <unordered_set>
#include <utility>
#include <vector>

namespace synth::client {

class ItemDescriptionSync final {
public:
    using Clock = std::chrono::steady_clock;
    static constexpr std::string_view lane = "items";
    static constexpr auto spacing = std::chrono::seconds{5};
    static constexpr auto failure_pause = std::chrono::seconds{60};
    // A request the lane dropped without answering stops blocking the next one after this long.
    static constexpr auto answer_timeout = std::chrono::seconds{30};
    static constexpr std::size_t maximum_reported = 2048;
    static constexpr std::size_t reads_per_note = 4;

    struct Dependencies final {
        SynthClient& client;
        tasks::TaskLanes& lanes; // Must hold a lane named `lane`.
        const std::atomic_bool& terminal;
        core::CancellationToken cancellation;
    };

    explicit ItemDescriptionSync(Dependencies dependencies) : dependencies_{std::move(dependencies)} {}

    ItemDescriptionSync(const ItemDescriptionSync&) = delete;
    ItemDescriptionSync& operator=(const ItemDescriptionSync&) = delete;

    // Game thread, with a snapshot of the current generation.
    void note(runtime::IFalloutRuntime& runtime, const core::RuntimeSnapshot& snapshot, Clock::time_point now) {
        if (dependencies_.terminal.load(std::memory_order_acquire) || dependencies_.cancellation.is_cancelled()) return;
        if (generation_ != snapshot.generation().value()) {
            generation_ = snapshot.generation().value();
            reported_.clear();
            stopped_ = in_flight_ = false;
            slot_ = std::make_shared<AnswerSlot>(); // A late answer for the previous generation is never taken.
        }
        take_answer(now);
        if (in_flight_ && now >= answer_deadline_) {
            in_flight_ = false;
            slot_ = std::make_shared<AnswerSlot>(); // The late answer of the dropped request is never taken.
        }
        if (stopped_ || in_flight_ || now < next_report_ || reported_.size() >= maximum_reported) return;
        std::size_t reads = 0;
        const auto& plugins = snapshot.loaded_plugins();
        const auto consider = [&](std::uint32_t form_id, const std::string& plugin, std::int32_t value, double weight) {
            if (in_flight_ || reads >= reads_per_note || form_id == 0 || (form_id >> 24) == 0xFFU) return;
            if (!reported_.insert(form_id).second) return;
            const auto local = core::plugin_local_form_id(form_id, plugin, plugins);
            if (!local) return;
            ++reads;
            auto item = runtime.read_item_text(form_id);
            if (!item) return;
            if (value >= 0) item->value = value;
            item->weight = core::bound_item_stat(weight, 100'000.0);
            submit({plugin, *local, form_id, std::move(*item)}, now);
        };
        for (const auto& nearby : snapshot.nearby_items())
            if (nearby.looking_at) consider(nearby.base_form_id, nearby.base_origin_plugin, nearby.value, nearby.weight);
        for (const auto& nearby : snapshot.nearby_items())
            if (nearby.held) consider(nearby.base_form_id, nearby.base_origin_plugin, nearby.value, nearby.weight);
        for (const bool equipped : {true, false})
            for (const auto& carried : snapshot.player().inventory())
                if (carried.equipped == equipped) consider(carried.form_id, carried.origin_plugin, carried.value, carried.weight);
    }

private:
    // The outcome of the request in flight, written once by the lane worker and taken by the game thread.
    struct AnswerSlot final {
        std::mutex mutex;
        bool answered{};
        std::optional<std::string> outcome;
    };

    void take_answer(Clock::time_point now) {
        std::optional<std::string> outcome;
        {
            std::scoped_lock lock{slot_->mutex};
            if (!std::exchange(slot_->answered, false)) return;
            outcome = std::exchange(slot_->outcome, std::nullopt);
        }
        in_flight_ = false;
        if (!outcome) next_report_ = now + failure_pause;
        else if (*outcome == "disabled" || *outcome == "no_connector") stopped_ = true;
    }

    void submit(protocol_native::ItemDescribeRequest request, Clock::time_point now) {
        next_report_ = now + spacing;
        answer_deadline_ = now + answer_timeout;
        try {
            const auto result = dependencies_.lanes.try_submit(lane, tasks::TaskClass::background,
                tasks::TaskLanes::Clock::now() + std::chrono::seconds{10}, dependencies_.cancellation,
                [client = &dependencies_.client, request = std::move(request), slot = slot_](const core::CancellationToken& token) {
                    std::optional<std::string> outcome;
                    if (!token.is_cancelled())
                        outcome = client->describe_item(request, [&token] { return token.is_cancelled(); });
                    std::scoped_lock lock{slot->mutex};
                    slot->outcome = std::move(outcome);
                    slot->answered = true;
                });
            in_flight_ = result == tasks::SubmitResult::accepted;
        } catch (...) {
            in_flight_ = false;
        }
    }

    Dependencies dependencies_;
    std::shared_ptr<AnswerSlot> slot_ = std::make_shared<AnswerSlot>();
    std::unordered_set<std::uint32_t> reported_;
    std::uint64_t generation_{};
    Clock::time_point next_report_{}, answer_deadline_{};
    bool stopped_{}, in_flight_{};
};

}  // namespace synth::client
