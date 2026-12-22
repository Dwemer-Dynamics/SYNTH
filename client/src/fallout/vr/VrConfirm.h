#pragma once

// VR support for the narrator's player-confirmed actions (action.player_confirm), run only after the player approved
// them in the VR approval flow (fallout/vr/VrApproval.h). Kill and spawn are virtual calls with no address. Fast travel
// needs QueueFastTravel (556824), GetHandle (1573130), the read lock (1573164) and the handle lookup (967277); each is
// in VR Address Library v1.13.1 and v1.14.0, and checkSupport() confirms the loaded address data maps them.

#include "fallout/commonlib_capture.hpp"

#include <algorithm>
#include <array>
#include <cstdint>
#include <optional>

namespace synth::adapters::commonlib {

class VrConfirm final {
    inline static bool travel{};

public:
    static void checkSupport() {
        const REL::Offset2ID mappings{};
        travel = std::ranges::all_of(std::array{556824ULL, 1573130ULL, 1573164ULL, 967277ULL}, [&](std::uint64_t id) {
            return std::ranges::any_of(mappings, [id](const auto& row) { return row.id == id && row.offset; });
        });
    }
    [[nodiscard]] static bool travelReady() noexcept { return travel; }

    // Total units of one base form, for the spawn postcondition. Inline field reads under one try-lock.
    [[nodiscard]] static std::optional<std::uint64_t> count(RE::Actor& actor, RE::TESBoundObject& object) {
        if (!actor.inventoryList) return std::nullopt;
        const TryReadLock lock{actor.inventoryList->rwLock};
        if (!lock.owns_lock()) return std::nullopt;
        std::uint64_t total{};
        std::size_t inspected{};
        for (const auto& entry : actor.inventoryList->data) {
            if (++inspected > 1024) return std::nullopt;
            if (entry.object != &object) continue;
            std::size_t stacks{};
            for (auto stack = entry.stackData; stack; stack = stack->nextStack) {
                if (++stacks > 64) return std::nullopt;
                total += stack->GetCount();
            }
        }
        return total;
    }
};

}  // namespace synth::adapters::commonlib
