#pragma once

#if !defined(SYNTH_WITH_F4SEVR)

#include "fallout/commonlib_capture.hpp"
#include "core/world_event.hpp"

#include <F4SE/F4SE.h>
#include <RE/B/BSTEvent.h>
#include <RE/T/TESActivateEvent.h>

#include <algorithm>
#include <array>
#include <atomic>
#include <chrono>
#include <cstdint>
#include <map>
#include <mutex>
#include <optional>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::adapters {

using namespace std::literals;

// Flat-only observer for object_activated (context.world_events.activation.v1): a switch, button or lever the player used.
// It registers its own TESActivateEvent sink beside FlatReadingEvents' one. The sink copies the activated reference's
// base form ID and type and returns; poll() reads names on the game pump.
//
// Only base forms of type ACTI with a display name are kept. Terminals, doors, containers and furniture have their own
// form types (and their own kinds), so the exact type check leaves them out. Workshop objects are skipped while the
// workshop menu is open. One object reports at most once per repeat_window.
class FlatActivationEvents final {
public:
    // Idempotent. A missing source only leaves the kind silent.
    static void install() {
        if (installed_) return;
        auto* source = RE::TESActivateEvent::GetEventSource();
        if (!source) return;
        source->RegisterSink(&sink_);
        installed_ = true;
        REX::INFO("SYNTH activation events: activate sink installed");
    }

    // Not granted, turned off, a new save or session retirement: forget everything observed.
    static void reset() noexcept {
        {
            std::scoped_lock lock{mutex_};
            raw_count_ = 0;
        }
        last_.clear();
        workshop_open_ = false;
    }

    // Game pump only, after the server's activation_events grant. Appends at most the free room of the batch.
    static void poll(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto* ui = RE::UI::GetSingleton();
        if (!installed_ || !ui) return;
        std::array<Raw, raw_capacity> raw{};
        std::size_t count = 0;
        {
            std::unique_lock lock{mutex_, std::try_to_lock};
            if (!lock.owns_lock()) return;
            count = raw_count_;
            std::copy_n(raw_.begin(), count, raw.begin());
            raw_count_ = 0;
        }
        // An activation counts as workshop work while the menu is open, or was on the previous poll.
        const bool workshop_open = ui->GetMenuOpen("WorkshopMenu"sv);
        const bool building = workshop_open || workshop_open_;
        workshop_open_ = workshop_open;
        std::erase_if(last_, [now](const auto& entry) { return now < entry.second || now - entry.second >= repeat_window; });
        for (std::size_t i = 0; i < count && !building; ++i) {
            if (raw[i].type != RE::ENUM_FORM_ID::kACTI || last_.contains(raw[i].base)) continue;
            const auto* base = RE::TESForm::GetFormByID(raw[i].base);
            if (!base || base->GetFormType() != RE::ENUM_FORM_ID::kACTI) continue;
            core::WorldForm object{base->GetFormID(), commonlib::origin_plugin(*base),
                core::bound_reading_title(RE::TESFullName::GetFullName(*base))};
            // Unnamed activators are invisible triggers; the wire refuses an empty name anyway.
            if (!object.valid()) continue;
            core::WorldEvent event;
            event.kind = core::WorldEventKind::object_activated;
            event.object = std::move(object);
            event.observed_at = now;
            event.serial = 1;  // Placeholder so valid() can judge the rest; the session stamps the real serial.
            if (!event.valid() || out.size() >= core::world_event_capacity) continue;
            event.serial = 0;
            last_[raw[i].base] = now;
            out.push_back(std::move(event));
        }
    }

private:
    struct Raw final {
        std::uint32_t base{};
        RE::ENUM_FORM_ID type{};
    };
    static constexpr std::size_t raw_capacity = 16;
    static constexpr auto repeat_window = 30s;

    class ActivateSink final : public RE::BSTEventSink<RE::TESActivateEvent> {
    public:
        RE::BSEventNotifyControl ProcessEvent(const RE::TESActivateEvent& event, RE::BSTEventSource<RE::TESActivateEvent>*) override {
            const auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player || event.actionRef.get() != player || !event.objectActivated) return RE::BSEventNotifyControl::kContinue;
            const auto* base = event.objectActivated->GetObjectReference();
            if (!base) return RE::BSEventNotifyControl::kContinue;
            std::unique_lock lock{mutex_, std::try_to_lock};
            if (lock.owns_lock() && raw_count_ < raw_capacity) raw_[raw_count_++] = {base->GetFormID(), base->GetFormType()};
            return RE::BSEventNotifyControl::kContinue;
        }
    };

    static inline ActivateSink sink_;
    static inline std::atomic_bool installed_{};
    static inline std::mutex mutex_;
    static inline std::array<Raw, raw_capacity> raw_{};
    static inline std::size_t raw_count_{};
    static inline std::map<std::uint32_t, core::SnapshotClock::time_point> last_;
    static inline bool workshop_open_{};
};

}  // namespace synth::adapters

#endif
