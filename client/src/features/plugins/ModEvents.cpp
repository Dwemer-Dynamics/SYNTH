// Bounded queue of context events reported by other mods; see ModEvents.h.

#include "features/plugins/ModEvents.h"

#include "protocol/json.hpp"

#include <string>

namespace synth {

    namespace {
        // SYNTH itself emits SettingsChanged from PluginSync; external plugins may not spoof it.
        bool isReservedModEventName(std::string_view argName) noexcept {
            std::string folded;
            folded.reserve(argName.size());
            for (const char c : argName) {
                folded.push_back((c >= 'A' && c <= 'Z') ? static_cast<char>(c - 'A' + 'a') : c);
            }
            return folded == "settingschanged" || folded == "settings_changed";
        }
    }

    ModEvents& ModEvents::get() {
        static ModEvents instance;
        return instance;
    }

    std::uint32_t ModEvents::submit(std::string_view argSource, std::string_view argName, std::string_view argText,
                                    core::SnapshotClock::time_point argNow) {
        // Same rules the encoder and the server apply, checked here so a caller hears about a bad event at once.
        if (!core::valid_mod_event_id(argSource) || !core::valid_mod_event_id(argName) ||
            isReservedModEventName(argName) ||
            !core::valid_mod_event_text_bytes(argText) || !json::detail::valid_utf8(argText)) {
            return INVALID;
        }
        // Never wait on the game pump: a caller on the game thread or a VM tasklet must return at once.
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock()) {
            return BUSY;
        }
        if (generation_ == 0) {
            return UNAVAILABLE;
        }
        if (count_ == CAPACITY) {
            return BUSY;
        }
        auto& slot = queue_[(head_ + count_) % CAPACITY];
        slot = {};
        slot.event.kind = core::WorldEventKind::mod_event;
        slot.event.source = std::string{argSource};
        slot.event.name = std::string{argName};
        slot.event.text = std::string{argText};
        slot.event.observed_at = argNow;
        slot.deadline = argNow + LIFETIME;
        ++count_;
        return ACCEPTED;
    }

    void ModEvents::open(std::uint64_t argGeneration) {
        // Events reported for a game that has since loaded, ended or lost world events never reach the next one.
        std::scoped_lock lock{mutex_};
        if (generation_ == argGeneration) {
            return;
        }
        generation_ = argGeneration;
        head_ = 0;
        count_ = 0;
        queue_ = {};
    }

    std::vector<core::WorldEvent> ModEvents::take(std::size_t argLimit, core::SnapshotClock::time_point argNow) {
        // The pump must not stall behind a caller; a held lock leaves the events for the next pump.
        std::vector<core::WorldEvent> result;
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock()) {
            return result;
        }
        while (count_ != 0 && result.size() < argLimit) {
            auto& slot = queue_[head_];
            head_ = (head_ + 1) % CAPACITY;
            --count_;
            if (argNow < slot.deadline) {
                result.push_back(std::move(slot.event));
            }
            slot = {};
        }
        return result;
    }

    void ModEvents::resetForTest() {
        open(0);
    }

}  // namespace synth
