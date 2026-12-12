// Context events other mods report through the public mod API (SYNTH_GetExternalAPI version 2 and the Papyrus
// SYNTHNative.SendContextEvent). Each one becomes a mod_event in the negotiated context.world_events list, so it takes
// the world events' path, batch limit, retry and server checks unchanged. Callers may be on any thread; the game pump
// opens the queue while world events are negotiated and drains it into its next world event batch.

#pragma once

#include "core/world_event.hpp"

#include <array>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <string_view>
#include <vector>

namespace synth {

    class ModEvents {
    public:
        static constexpr std::size_t CAPACITY = 16;
        // An event the pump has not taken by then is dropped: its moment has passed.
        static constexpr auto LIFETIME = std::chrono::seconds{30};

        // Admission results; the values are the SYNTH_EXTERNAL_* status codes of the public header.
        static constexpr std::uint32_t ACCEPTED = 0;
        static constexpr std::uint32_t INVALID = 1;
        static constexpr std::uint32_t UNAVAILABLE = 2;
        static constexpr std::uint32_t BUSY = 4;

        // Returns the process-wide queue.
        static ModEvents& get();

        // Any thread: checks and copies one event. Accepted means queued for the next world event batch, not delivered.
        std::uint32_t submit(std::string_view argSource, std::string_view argName, std::string_view argText,
                             core::SnapshotClock::time_point argNow = core::SnapshotClock::now());

        // Game pump: opens the queue for this runtime generation, or closes it with 0. A change empties the queue.
        void open(std::uint64_t argGeneration);

        // Game pump: takes at most argLimit live events, oldest first, as unnumbered world events.
        std::vector<core::WorldEvent> take(std::size_t argLimit, core::SnapshotClock::time_point argNow);

        // Tests reset the shared queue between cases.
        void resetForTest();

    private:
        struct Pending {
            core::WorldEvent event;
            core::SnapshotClock::time_point deadline{};
        };

        ModEvents() = default;

        std::mutex mutex_;
        std::uint64_t generation_ = 0;
        std::array<Pending, CAPACITY> queue_{};
        std::size_t head_ = 0;
        std::size_t count_ = 0;
    };

}  // namespace synth
