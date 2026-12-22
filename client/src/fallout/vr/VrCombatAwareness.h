#pragma once

// VR combat contacts, enemy awareness and the Attack check ([VRContext] CombatAwareness, off by default). The scans are
// the flat ones in commonlib_capture.hpp; only this NPC's visual detection call differs. CommonLibF4VR declares neither
// Actor::CalculateDetectionFormula nor DetectionData, so sees() calls VR Address Library ID 589441
// ("Actor::CalculateDetectionFormula(Actor&,DetectionData&)", status 4: bit for bit identical to Fallout 4 1.10.163)
// and reads the flat DetectionData fields at their flat offsets. check_mappings() confirms that the loaded address data
// maps every ID the scans use: ProcessLists singleton 1569706, ProcessLists::AreHostileActorsNear 1053584,
// Actor::CalculateDetectionFormula 589441 and Actor::GetHostileToActor 1148686. None of it has run in a headset.

#include <F4SE/F4SE.h>
#include <RE/Fallout.h>
#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <cstddef>
#include <cstdint>
#include <cstring>

namespace synth::adapters::commonlib {

class VrCombatAwareness final {
    inline static bool mapped_{};
    inline static bool enabled_{};

public:
    static void check_mappings() {
        const REL::Offset2ID mappings{};
        mapped_ = std::ranges::all_of(std::array{1569706ULL, 1053584ULL, 589441ULL, 1148686ULL}, [&](std::uint64_t id) {
            return std::ranges::any_of(mappings, [id](const auto& row) { return row.id == id && row.offset != 0; });
        });
        if (!mapped_) spdlog::warn("SYNTHVR combat awareness unavailable: the VR address data lacks one of its IDs");
    }
    [[nodiscard]] static bool mapped() noexcept { return mapped_; }
    // Game thread: the live session's [VRContext] CombatAwareness. Cleared whenever the session is retired.
    static void enable(bool enabled) noexcept { enabled_ = enabled; }
    [[nodiscard]] static bool ready() noexcept { return mapped_ && enabled_; }

    // The flat check: line of sight, a positive visual detection level and a target that is not invisible. The engine
    // writes into a zeroed buffer larger than the 0x88-byte flat DetectionData, so a longer VR record cannot overrun it.
    [[nodiscard]] static bool sees(RE::Actor& observer, RE::Actor& target) {
        if (!ready()) return false;
        alignas(16) std::array<std::byte, 0x200> data{};
        using func_t = void (*)(RE::Actor*, RE::Actor*, void*);
        static REL::Relocation<func_t> calculate{REL::ID(589441)};
        calculate(&observer, &target, data.data());
        // DetectionFormulaData::LOS 0x64, targetInvisible 0x6D; DetectionData::detectionLevel.visualLevel 0x80.
        std::int16_t visual{};
        std::memcpy(&visual, data.data() + 0x80, sizeof(visual));
        return data[0x64] != std::byte{0} && visual > 0 && data[0x6D] == std::byte{0};
    }
};

}  // namespace synth::adapters::commonlib
