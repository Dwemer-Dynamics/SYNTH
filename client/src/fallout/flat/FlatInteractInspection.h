#pragma once

#include <atomic>
#include "core/menu_bridge.hpp"

namespace synth::adapters {
class FlatFalloutRuntime;

namespace commonlib {

// Game-thread read only. The caller owns the runtime and enriched snapshot for this call.
struct FlatInteractInspection final {
    using Bridge = core::MenuBridge;
    inline static std::atomic_uint64_t exchangeEpoch{1};
    [[nodiscard]] static std::uint64_t exchangeLifetime(std::string_view playthrough);
    [[nodiscard]] static Bridge::InteractEvidence inspect(
        const FlatFalloutRuntime& argRuntime, const core::RuntimeSnapshot& argNow,
        const Bridge::Actor& argTarget, std::span<const core::InventoryItemSnapshot> argRows);
};

}  // namespace commonlib
}  // namespace synth::adapters
