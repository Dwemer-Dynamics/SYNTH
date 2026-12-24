// Flat-only load door discovery (go_through) and interior exit search (travel_to anywhere).
// Strictly compiled into Flat SYNTH.dll only; never included in SYNTHVR.dll or synth_core.
#pragma once

#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)

#include "protocol/v1_codec.hpp"

#include <RE/Fallout.h>

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string_view>
#include <vector>

namespace synth::adapters::commonlib {

    // Stateless; game thread only.
    class FlatLoadDoors final {
    public:
        static constexpr float ENTRANCE_RANGE = 4096.0F;
        static constexpr std::size_t MAX_WAYS_OUT = 12U;
        static constexpr std::size_t MAX_INTERIORS = 24U;

        struct Outside final {
            RE::TESWorldSpace* world{};
            RE::NiPoint3 position{};
        };

        struct ResolvedDoor final {
            RE::TESObjectREFR* door{};
            RE::NiPointer<RE::TESObjectREFR> far_door;
            std::string name;
        };

        // The linked destination door of a load door reference, or null when absent/unloaded.
        [[nodiscard]] static RE::NiPointer<RE::TESObjectREFR> linked_door(const RE::TESObjectREFR& door);

        // The cell a reference belongs to, including while that cell is unloaded.
        [[nodiscard]] static RE::TESObjectCELL* cell_of(const RE::TESObjectREFR& reference);

        // The exterior worldspace and position the actor stands at, or exits to through the fewest
        // interior load doors (BFS up to MAX_INTERIORS, falling back to BGSLocation::worldLocMarker).
        [[nodiscard]] static std::optional<Outside> outside_of(RE::Actor& actor);

        // Lists up to MAX_WAYS_OUT unlocked (or actor/faction-owned) nearby load doors within ENTRANCE_RANGE,
        // sorted nearest first and named by destination cell/worldspace.
        [[nodiscard]] static std::vector<protocol_native::WayOut> nearby_ways_out(RE::Actor& actor,
                                                                                  std::size_t max_doors = MAX_WAYS_OUT);

        // Resolves one requested load door (by door_ref FormID + optional origin plugin if non-zero,
        // else by exact ways_out name) for go_through execution, verifying lock ownership and linked far door.
        [[nodiscard]] static std::optional<ResolvedDoor> resolve_door(RE::Actor& actor, std::uint32_t door_ref,
                                                                      std::string_view door_plugin,
                                                                      std::string_view door_name);

        // Game thread: refreshes the thread-safe ways_out cache for actor_form_id.
        static void publish_for_actor(std::uint32_t actor_form_id);

        // Any thread: reads the copied ways_out last captured for actor_form_id on the game thread.
        [[nodiscard]] static std::vector<protocol_native::WayOut> cached_ways_out(std::uint32_t actor_form_id);

        // Any thread: clears cached ways_out on load/retire.
        static void clear_cache();
    };

}  // namespace synth::adapters::commonlib

#endif  // defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
