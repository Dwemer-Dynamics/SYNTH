#pragma once

#include <atomic>
#include "core/menu_bridge.hpp"

namespace synth::adapters {
class FlatFalloutRuntime;

namespace commonlib {

// Game-thread inventory inspection and dedicated picker pause. No inventory mutation.
struct FlatInteractInspection final {
    using Bridge = core::MenuBridge;
    enum class Pause { waiting, held, released, invalid };
    static bool acquire(std::uint64_t opening);
    static Pause observe(std::uint64_t opening);
    static void release(std::uint64_t opening);
    static void reconcile();
    static void shutdown();
    [[nodiscard]] static bool ownMenuPauseActive() noexcept;
    static std::uint64_t resumedTicks(std::string_view playthrough, bool baseline);
    inline static std::atomic_uint64_t exchangeEpoch{1};
    [[nodiscard]] static std::uint64_t exchangeLifetime(std::string_view playthrough);
    [[nodiscard]] static Bridge::InteractEvidence inspect(
        const FlatFalloutRuntime& argRuntime, const core::RuntimeSnapshot& argNow,
        const Bridge::Actor& argTarget, std::span<const core::InventoryItemSnapshot> argRows);
};

}  // namespace commonlib
}  // namespace synth::adapters
