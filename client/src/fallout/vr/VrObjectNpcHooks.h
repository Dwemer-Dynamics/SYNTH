#pragma once

// Fallout 4 VR Talking Objects / Item NPC hooks (npc.object.v1):
// - Game-thread display name override & restoration (ExtraDataList::SetOverrideName, VR ID 222303)
// - Optional 2-second creation glow (TESObjectREFR::ApplyEffectShader, VR ID 652173)
// - Independent TESContainerChangedEvent sink (VR ID 242538) for drop-tracking & mid-reply cancellation
// - Safe cell-reference scan (TrySpinLock on TESObjectCELL::spinLock) for resolving player-dropped 0xFF refs
//
// Strictly VR-only: includes zero flat-only UI or encounter headers. Every VR Address Library ID is checked via
// REL::Offset2ID at F4SE_PLUGIN_LOAD before any sink or hook is exposed, and core::vr_native_context::object_npcs
// is set only once both address mappings and the container event sink are active.

#include "client/object_npcs.hpp"
#include <RE/Fallout.h>

#include <array>
#include <atomic>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace synth::adapters {

class VrObjectNpcHooks final {
public:
    struct DroppedItem final {
        std::uint32_t base_form_id{};
        std::uint32_t reference_form_id{};  // 0 when the drop event named no reference
    };
    struct ContainerChange final {
        std::uint32_t reference_form_id{};
        std::uint32_t base_form_id{};
    };
    struct Events final {
        std::vector<DroppedItem> dropped_items;
        std::vector<ContainerChange> container_changes;
    };

    static void check_mappings();
    [[nodiscard]] static bool mapped() noexcept { return mapped_.load(std::memory_order_acquire); }
    [[nodiscard]] static bool glow_mapped() noexcept { return glow_mapped_.load(std::memory_order_acquire); }

    // Game thread, before the first session. Idempotent; registers the container sink only when mapped() passed.
    bool install();

    // Clears buffered container/drop records on session retirement, save load, or world transition.
    void reset() noexcept;

    // Game thread: drains pending container changes and player drops for ObjectNpcs cancellation & move tracking.
    [[nodiscard]] Events take_events();

    // Game thread: apply a custom name or restore the previous display name on a loaded world reference.
    [[nodiscard]] static bool apply_or_restore_display_name(
        std::uint32_t ref_form_id, std::string_view wanted_name, std::string* previous_name_out = nullptr) noexcept;

    // Game thread: stamp the Item NPC's custom name onto the world reference and play an optional 2s glow.
    [[nodiscard]] static bool apply_creation_name_and_glow(
        std::uint32_t ref_form_id, std::string_view name, std::string* previous_name_out = nullptr) noexcept;

    // Game thread: resolve a player-dropped world item matching base_form_id and expected_name within 1024 units.
    [[nodiscard]] static std::optional<client::ObjectNpcs::DroppedItemCandidate> resolve_dropped_item(
        std::uint32_t ref_form_id, std::uint32_t base_form_id, std::string_view expected_name) noexcept;

private:
    struct RawMove final {
        std::uint32_t old_container{};
        std::uint32_t new_container{};
        std::uint32_t base_form_id{};
        std::uint32_t reference_form_id{};
    };

    static constexpr std::size_t raw_capacity = 64;
    static constexpr std::uint32_t creation_glow_shader_id = 0x000F62AEU;
    static constexpr float creation_glow_duration_seconds = 2.0f;
    static constexpr float drop_search_distance = 1024.0f;
    static constexpr std::size_t drop_candidate_limit = 32;

    void record(const RawMove& entry) noexcept;

    class ContainerSink final : public RE::BSTEventSink<RE::TESContainerChangedEvent> {
    public:
        explicit ContainerSink(VrObjectNpcHooks& owner) : owner_{owner} {}
        RE::BSEventNotifyControl ProcessEvent(
            const RE::TESContainerChangedEvent& event,
            RE::BSTEventSource<RE::TESContainerChangedEvent>*) override;

    private:
        VrObjectNpcHooks& owner_;
    };

    static inline std::atomic_bool mapped_{};
    static inline std::atomic_bool glow_mapped_{};

    ContainerSink container_sink_{*this};
    bool checked_{};
    bool installed_{};
    std::mutex mutex_;
    std::array<RawMove, raw_capacity> raw_{};
    std::size_t raw_count_{};
};

}  // namespace synth::adapters
