#pragma once

// Local net changes across a player-operated VR container window. No action or gift authority.
#include "core/snapshot.hpp"
#include "fallout/commonlib_capture.hpp"

namespace synth::adapters::commonlib {

class VrExchange final {
    using Rows = std::vector<core::InventoryItemSnapshot>;
    struct Owner {
        RE::ObjectRefHandle handle;
        std::uint32_t reference, base, cell;
        std::string plugin, base_plugin, playthrough;
        std::uint64_t generation, lifetime;
        bool operator==(const Owner&) const = default;
    };
    struct Window {
        Owner owner;
        Rows player, npc;
        core::SnapshotClock::time_point opened;
    };
    std::optional<Window> window_;
    bool ready_{}, armed_{}, sampled_{};

    static std::string receipt(const Window& before, const Rows& player, const Rows& npc);

public:
    void check_support();
    [[nodiscard]] bool ready() const noexcept { return ready_; }
    [[nodiscard]] std::uint32_t openActor() const noexcept { return window_ ? window_->owner.reference : 0; }
    void reset() noexcept;
    void finishFrame() noexcept;
    [[nodiscard]] std::string observe(std::uint64_t generation, bool menu_mode, core::SnapshotClock::time_point now);
};

}  // namespace synth::adapters::commonlib
