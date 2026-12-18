#pragma once

#include "core/rest_event_mailbox.hpp"
#include <F4SE/F4SE.h>
#include <RE/B/BSTEvent.h>
#include <RE/C/Calendar.h>

#include <atomic>
#include <bit>
#include <cmath>
#include <cstdint>
#include <cstring>
#include <optional>

namespace synth::adapters {

// Exact 1.11.240 GameScript sink slots, independently resolved from this executable's RTTI and address library.
class FlatRestEvents final {
public:
    [[nodiscard]] static bool install() {
        if (installed_) return true;
        const auto module = REX::FModule::GetExecutingModule();
        if (module.GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack()) return false;
        REL::Relocation<std::uintptr_t> sleep{RE::VTABLE::GameScript__SleepEventHandler[0]};
        REL::Relocation<std::uintptr_t> wait{RE::VTABLE::GameScript__WaitEventHandler[0]};
        const auto sleep_entry = reinterpret_cast<std::uintptr_t*>(sleep.address())[1];
        const auto wait_entry = reinterpret_cast<std::uintptr_t*>(wait.address())[1];
        // Refuse a changed slot (including another mod's hook), rather than replacing its observer chain.
        if (sleep_entry != module.GetBaseAddress() + 0x010DABB0 ||
            wait_entry != module.GetBaseAddress() + 0x011A7620) {
            REX::WARN("SYNTH rest observation unavailable: start-handler slots differ from Fallout 4 1.11.240");
            return false;
        }
        original_sleep_ = reinterpret_cast<Handler>(sleep_entry);
        original_wait_ = reinterpret_cast<Handler>(wait_entry);
        sleep.write_vfunc(1, sleep_start);
        wait.write_vfunc(1, wait_start);
        installed_ = true;
        REX::INFO("SYNTH rest observation: exact flat sleep/wait start handlers installed");
        return true;
    }

    static void arm() noexcept { if (installed_) mailbox_.arm(); }
    // Called by the flat game-thread adapter before freezing a session's capabilities, never by workers.
    [[nodiscard]] static bool available() {
        if (!installed_) return false;
        REL::Relocation<std::uintptr_t> sleep{RE::VTABLE::GameScript__SleepEventHandler[0]};
        REL::Relocation<std::uintptr_t> wait{RE::VTABLE::GameScript__WaitEventHandler[0]};
        return reinterpret_cast<std::uintptr_t*>(sleep.address())[1] == reinterpret_cast<std::uintptr_t>(&sleep_start) &&
            reinterpret_cast<std::uintptr_t*>(wait.address())[1] == reinterpret_cast<std::uintptr_t>(&wait_start);
    }
    static void invalidate() noexcept { mailbox_.invalidate(); }
    [[nodiscard]] static core::RestEventBatch take() noexcept { return mailbox_.take(); }
    [[nodiscard]] static std::uint64_t dropped_total() noexcept { return mailbox_.dropped_total(); }

    // Smart Wait: the game hours of the last observed wait, from its start to the end the player chose.
    // closed_hours is the calendar at the first menu-free pump after the wait, whatever the combat state.
    struct WaitWindow final { double start_hours{}, end_hours{}; std::optional<double> closed_hours; };
    // Game thread, on every menu-free pump: stamp the calendar once for the pending wait, as its menu has closed.
    static void note_menu_free() noexcept {
        const auto packed = last_wait_.load(std::memory_order_acquire);
        if (packed == 0 || packed == closed_for_) return;
        closed_for_ = packed;
        closed_hours_ = hours_now();
    }
    // The last wait's window, taken once; nothing when no wait started since or its times could not be confirmed.
    [[nodiscard]] static std::optional<WaitWindow> take_wait_window() noexcept {
        const auto packed = last_wait_.exchange(0, std::memory_order_acq_rel);
        const auto closed = packed != 0 && packed == closed_for_ ? closed_hours_ : std::nullopt;
        closed_for_ = 0;
        closed_hours_.reset();
        if (packed == 0) return std::nullopt;
        const auto start = std::bit_cast<float>(static_cast<std::uint32_t>(packed >> 32));
        const auto end = std::bit_cast<float>(static_cast<std::uint32_t>(packed));
        return WaitWindow{static_cast<double>(start) * 24.0, static_cast<double>(end) * 24.0, closed};
    }
    // Game thread: the calendar's game hours now, or nothing when it is unavailable.
    [[nodiscard]] static std::optional<double> hours_now() noexcept {
        const auto* calendar = RE::Calendar::GetSingleton();
        if (!calendar) return std::nullopt;
        const auto hours = static_cast<double>(calendar->GetHoursPassed());
        return std::isfinite(hours) && hours > 0.0 ? std::optional{hours} : std::nullopt;
    }

private:
    using Handler = RE::BSEventNotifyControl (*)(void*, const void*, void*);

    // Capture the epoch before forwarding: a load inside the original handler must discard this observation.
    static RE::BSEventNotifyControl sleep_start(void* self, const void* event, void* source) {
        const auto owner = mailbox_.stamp();
        const auto result = original_sleep_(self, event, source);
        if (event) (void)mailbox_.record(owner, core::RestStart::sleep);
        return result;
    }

    static RE::BSEventNotifyControl wait_start(void* self, const void* event, void* source) {
        const auto owner = mailbox_.stamp();
        const auto window = event ? wait_window(event) : 0;
        const auto result = original_wait_(self, event, source);
        if (event && mailbox_.record(owner, core::RestStart::wait)) last_wait_.store(window, std::memory_order_release);
        return result;
    }

    // The wait start's two game-day times (Papyrus OnPlayerWaitStart's afWaitStartTime and afDesiredWaitEndTime),
    // packed start:end. CommonLibF4 does not declare TESWaitStartEvent, so the pair is used only when the start
    // matches the calendar's own clock and the end lies above it by at most the Wait menu's 24 hours; otherwise 0.
    [[nodiscard]] static std::uint64_t wait_window(const void* event) noexcept {
        float times[2]{};
        std::memcpy(times, event, sizeof(times));
        const auto now = hours_now();
        const auto start = static_cast<double>(times[0]) * 24.0, end = static_cast<double>(times[1]) * 24.0;
        if (!now || !std::isfinite(start) || !std::isfinite(end) || std::abs(start - *now) > 0.1 ||
            end <= start || end - start > 24.0 + 0.1) return 0;
        return (std::uint64_t{std::bit_cast<std::uint32_t>(times[0])} << 32) | std::bit_cast<std::uint32_t>(times[1]);
    }

    static inline core::RestEventMailbox mailbox_;
    static inline std::atomic_uint64_t last_wait_{};
    static inline std::uint64_t closed_for_{}; // Game thread only.
    static inline std::optional<double> closed_hours_;
    static inline Handler original_sleep_{}, original_wait_{};
    static inline std::atomic_bool installed_{};
};

} // namespace synth::adapters
