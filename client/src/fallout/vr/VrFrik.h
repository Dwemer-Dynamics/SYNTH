// Optional FRIK body/hand state for Fallout 4 VR, resolved at runtime. Nothing from FRIK is linked or copied.
#pragma once

#include <RE/Fallout.h>

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>

namespace synth::adapters {

// Game thread only. Every query fails closed while FRIK is absent, too old, disabled or not ready.
class VrFrik final {
public:
    enum class Hand : std::uint8_t { primary, offhand, right, left };
    enum class Grip : std::uint8_t { unknown, empty, holding };

    // [VRFrik] Enabled. The first enabled call resolves the API once and logs what was found.
    void configure(bool argEnabled) noexcept;
    [[nodiscard]] bool present() const noexcept { return enabled_ && table_ != nullptr; }
    [[nodiscard]] std::uint32_t version() const noexcept { return version_; }
    [[nodiscard]] const std::string& modVersion() const noexcept { return modVersion_; }
    [[nodiscard]] bool wristPipboyOpen() const noexcept;
    // The controller (wand) node FRIK tracks for this hand this frame. Needs API v2.3.
    [[nodiscard]] std::optional<RE::NiTransform> trackedHand(Hand argHand) const noexcept;
    // Derived from FRIK's current hand pose; unknown when FRIK cannot say.
    [[nodiscard]] Grip grip(Hand argHand) const noexcept;

private:
    template <class Function>
    [[nodiscard]] Function slot(std::size_t argIndex) const noexcept;
    [[nodiscard]] bool skeletonReady() const noexcept;

    const void* const* table_{};
    std::size_t slots_{};
    std::uint32_t version_{};
    std::string modVersion_;
    bool enabled_{};
    bool resolved_{};
};

inline VrFrik vrFrik;

}  // namespace synth::adapters
