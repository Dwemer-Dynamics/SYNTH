// Location catalog sync: when to export the location catalog, and the first-entry upserts (docs/design/LOCATION-CATALOG.md).
//
// Threads. pump(), note_entry(), request_manual() and status() run on the game thread, which owns the export state
// (LocationExport) and every engine read through IFalloutRuntime. Requests go to the session's own "locations" lane,
// never the dialogue lanes, and SynthClient::send_location_catalog() takes its own lock, so a slow 15 s batch never
// stalls dialogue. A lane worker only parks the answer in a shared slot; the next pump hands it to the export.
//
// Triggers. An export starts from the Control menu or Utilities (manual), from the init acknowledgement's location_sync verdict,
// or from the wake hint location_catalog.sync_requested. The client never polls for either. Automatic runs are
// at most one in flight and at most one start per cooldown in a session; a manual request is never held back.
#pragma once

#include "client/location_export.hpp"
#include "client/synth_client.hpp"
#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include "fallout/fallout_runtime.hpp"
#include "core/task_lanes.hpp"
#include "features/utilities/UtilitiesReadback.h"

#include <atomic>
#include <chrono>
#include <cstdint>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <utility>

namespace synth::client {

class LocationCatalogSync final {
public:
    using Clock = std::chrono::steady_clock;
    static constexpr std::string_view lane = "locations";
    static constexpr auto automatic_cooldown = std::chrono::minutes{5};

    struct Dependencies final {
        SynthClient& client;
        tasks::TaskLanes& lanes; // Must hold a lane named `lane`.
        const std::atomic_bool& terminal;
        core::CancellationToken cancellation;
        std::function<void(std::string)> notify;
    };

    explicit LocationCatalogSync(Dependencies dependencies) : dependencies_{std::move(dependencies)} {}

    LocationCatalogSync(const LocationCatalogSync&) = delete;
    LocationCatalogSync& operator=(const LocationCatalogSync&) = delete;

    // Game thread: the Control menu row. Starts an export on the next pump, or stops the running one after the batch
    // on its way. Returns the line the menu shows.
    [[nodiscard]] std::string request_manual(const runtime::IFalloutRuntime& runtime) {
        if (!available(runtime)) return "Location export is not available in this session";
        if (export_ && export_->progress().running) {
            export_->stop();
            return "Stopping the location export after the current batch";
        }
        manual_pending_ = true;
        last_manual_empty_ = false;
        return "Location export starting";
    }

    // Game thread: the Utilities Send Locations card. Start queues a manual run unless one is queued or running;
    // stop ends the running run after the batch on its way. Both return false when nothing changed.
    bool start_manual() {
        if (!available_ || manual_pending_ || running()) return false;
        manual_pending_ = true;
        last_manual_empty_ = false;
        return true;
    }

    bool stop_manual() noexcept {
        if (std::exchange(manual_pending_, false)) return true;
        if (!running() || export_->stopping()) return false;
        export_->stop();
        return true;
    }

    // Game thread: true while a manual start waits for the next pump.
    [[nodiscard]] bool manual_pending() const noexcept { return manual_pending_; }

    // Game thread: what the Utilities card shows. No server text crosses the bridge.
    [[nodiscard]] utilities::LocationReadback readback() const {
        using Phase = utilities::LocationReadback::Phase;
        utilities::LocationReadback result;
        if (!available_) return result;
        result.phase = manual_pending_ ? Phase::queued : last_manual_empty_ ? Phase::empty : Phase::idle;
        if (!export_ || manual_pending_ || last_manual_empty_) return result;
        const auto& progress = export_->progress();
        result.total = progress.total;
        result.sent = progress.sent;
        result.stored = progress.accepted;
        result.refused = progress.refused;
        if (progress.running) result.phase = export_->stopping() ? Phase::stopping : Phase::sending;
        else if (progress.server_not_storing) result.phase = Phase::not_storing;
        else if (progress.message == "Stopped") result.phase = Phase::stopped;
        else if (progress.message == "Incomplete") result.phase = Phase::incomplete;
        else if (!progress.message.empty()) result.phase = Phase::finished;
        return result;
    }

    // Game thread, once per frame. `playthrough_id` is the save's playthrough; a run never mixes two.
    void pump(runtime::IFalloutRuntime& runtime, std::string_view playthrough_id, Clock::time_point now) {
        available_ = available(runtime);
        if (dependencies_.terminal.load(std::memory_order_acquire) || dependencies_.cancellation.is_cancelled()) return;
        if (!dependencies_.client.location_catalog_ready()) return;
        // Read every trigger even when nothing can start yet, so a verdict or hint is never lost and never counted twice.
        if (dependencies_.client.take_location_sync_request() != protocol_native::LocationSyncReason::none) automatic_pending_ = true;
        const auto hints = dependencies_.client.wake_signal().location_sync_requests();
        if (hints != seen_hints_) {
            seen_hints_ = hints;
            automatic_pending_ = true;
        }
        if (!runtime.location_catalog_available() || !runtime::social_id(playthrough_id)) return;
        ensure_export(playthrough_id);
        take_answer();
        start_if_due(runtime, now);
        send_next(runtime);
    }

    // Game thread: the snapshot about to be published names the player's location. The first time a session sees a
    // named location it upserts that record, ahead of the context request that names it on the dialogue lanes.
    void note_entry(runtime::IFalloutRuntime& runtime, const core::RuntimeSnapshot& snapshot) {
        if (dependencies_.terminal.load(std::memory_order_acquire) || !dependencies_.client.location_catalog_ready() ||
            !runtime.location_catalog_available()) return;
        const auto& world = snapshot.world();
        if (!world || !world->location_ancestry || world->location_ancestry->chain.empty()) return;
        const auto& current = world->location_ancestry->chain.front();
        core::PluginForm form{current.origin_plugin, current.local_form_id};
        if (last_entry_ && last_entry_->same_form(form)) return;
        last_entry_ = form;
        if (!runtime::social_id(snapshot.player().playthrough_id())) return;
        ensure_export(snapshot.player().playthrough_id());
        auto request = export_->upsert_on_first_entry(form, [&](const core::PluginForm& wanted) {
            return runtime.read_catalog_location(wanted);
        });
        if (request) (void)submit(std::move(*request), nullptr);
    }

    // Game thread: what the Control menu shows for the export.
    [[nodiscard]] std::string status() const {
        if (!export_) return {};
        const auto& progress = export_->progress();
        if (progress.message.empty()) return {};
        return progress.message + ": " + std::to_string(progress.sent) + " of " + std::to_string(progress.total) +
            " sent, " + std::to_string(progress.accepted) + " stored, " + std::to_string(progress.refused) + " refused";
    }

    [[nodiscard]] bool running() const noexcept { return export_ && export_->progress().running; }

    [[nodiscard]] static bool available(const runtime::IFalloutRuntime& runtime, const SynthClient& client) noexcept {
        return runtime.location_catalog_available() && client.location_catalog_ready();
    }

private:
    // The answer of the batch in flight, written once by a lane worker and taken by the game thread.
    struct AnswerSlot final {
        std::mutex mutex;
        std::optional<LocationCatalogAnswer> answer;
    };

    [[nodiscard]] bool available(const runtime::IFalloutRuntime& runtime) const noexcept {
        return available(runtime, dependencies_.client);
    }

    void ensure_export(std::string_view playthrough_id) {
        if (export_ && playthrough_ == playthrough_id) return;
        if (export_ && export_->progress().running) export_->stop();
        playthrough_ = std::string{playthrough_id};
        export_ = std::make_unique<LocationExport>(playthrough_);
        slot_ = std::make_shared<AnswerSlot>(); // A late answer for the replaced run is never handed to this one.
        last_entry_.reset();
    }

    void take_answer() {
        std::optional<LocationCatalogAnswer> answer;
        {
            std::scoped_lock lock{slot_->mutex};
            answer = std::exchange(slot_->answer, std::nullopt);
        }
        if (!answer) return;
        const auto was_running = export_->progress().running;
        export_->answered(*answer);
        if (was_running && !export_->progress().running) announce();
    }

    void start_if_due(runtime::IFalloutRuntime& runtime, Clock::time_point now) {
        if (export_->progress().running) return;
        const bool manual = std::exchange(manual_pending_, false);
        const bool automatic = !manual && automatic_pending_ &&
            (!last_automatic_start_ || now - *last_automatic_start_ >= automatic_cooldown);
        if (!manual && !automatic) return;
        auto locations = runtime.list_catalog_locations();
        if (locations.empty()) {
            if (manual) {
                last_manual_empty_ = true;
                notify("SYNTH: no named locations were found to send");
            }
            automatic_pending_ = false;
            return;
        }
        if (!export_->begin(next_export_id(), std::move(locations))) return;
        // A manual run answers every pending automatic request too: it sends the same catalog.
        automatic_pending_ = false;
        if (automatic) last_automatic_start_ = now;
    }

    void send_next(runtime::IFalloutRuntime& runtime) {
        const auto was_running = export_->progress().running;
        auto request = export_->next_batch([&](const core::PluginForm& form) { return runtime.read_catalog_location(form); });
        if (!request) {
            // A stop, or a tail of unreadable records, ends the run here rather than in an answer.
            if (was_running && !export_->progress().running) announce();
            return;
        }
        if (!submit(std::move(*request), slot_)) export_->answered({}); // The lane is full or stopped: a failed batch.
    }

    // Queues one request on the locations lane. With a slot, the worker parks the answer there for the export.
    [[nodiscard]] bool submit(protocol_native::LocationCatalogRequest request, std::shared_ptr<AnswerSlot> slot) {
        try {
            const auto result = dependencies_.lanes.try_submit(lane, tasks::TaskClass::background,
                tasks::TaskLanes::Clock::now() + std::chrono::seconds{30}, dependencies_.cancellation,
                [client = &dependencies_.client, request = std::move(request), slot = std::move(slot)](const core::CancellationToken& token) {
                    LocationCatalogAnswer answer;
                    if (!token.is_cancelled()) {
                        try { answer = location_catalog_answer(client->send_location_catalog(request)); } catch (...) { answer = {}; }
                    }
                    if (!slot) return;
                    std::scoped_lock lock{slot->mutex};
                    slot->answer = answer;
                });
            return result == tasks::SubmitResult::accepted;
        } catch (...) {
            return false;
        }
    }

    void announce() {
        const auto& progress = export_->progress();
        if (progress.total == 0) return;
        notify("SYNTH locations: " + progress.message + " (" + std::to_string(progress.accepted) + " stored, " +
               std::to_string(progress.refused) + " refused)");
    }

    void notify(std::string message) const {
        if (dependencies_.notify) dependencies_.notify(std::move(message));
    }

    [[nodiscard]] std::string next_export_id() {
        const auto millis = std::chrono::duration_cast<std::chrono::milliseconds>(
            std::chrono::system_clock::now().time_since_epoch()).count();
        return "export-" + std::to_string(dependencies_.cancellation.generation().value()) + "-" + std::to_string(millis) + "-" +
            std::to_string(++export_serial_);
    }

    Dependencies dependencies_;
    std::shared_ptr<AnswerSlot> slot_{std::make_shared<AnswerSlot>()};
    std::unique_ptr<LocationExport> export_;
    std::string playthrough_;
    std::optional<core::PluginForm> last_entry_;
    // Whether the last pump found the export usable, and whether the last manual start found nothing to send.
    bool available_{};
    bool last_manual_empty_{};
    std::optional<Clock::time_point> last_automatic_start_;
    std::uint64_t seen_hints_{};
    std::uint64_t export_serial_{};
    bool manual_pending_{};
    bool automatic_pending_{};
};

}  // namespace synth::client
