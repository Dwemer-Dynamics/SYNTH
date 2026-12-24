// Background Life merchant container restock state machine & co-save serialization ('BGLM').
// Engine-free so both flat F4SE runtime hooks and portable C++23 tests share exact restock rules:
// - Skips containers without the Respawn flag (Outcome::no_respawn, e.g. player-owned shop chests).
// - Skips when the container's cell is attached (Outcome::loaded, recording current_day).
// - First read of an unrecorded container records current_day and returns Outcome::not_due, so
//   a read never refills a merchant sooner than the game's iDaysToRespawnVendor allows.
// - Skips while BarterMenu, ContainerMenu, or GiftMenu is open (Outcome::menu_open).
// - Evicts the oldest entry beyond MAX_CONTAINERS (512) and persists per save in co-save 'BGLM'.
#pragma once

#include <cstddef>
#include <cstdint>
#include <functional>
#include <mutex>
#include <optional>
#include <span>
#include <unordered_map>
#include <vector>

namespace synth {

    class BglMerchantRestock final {
    public:
        static constexpr std::uint32_t RECORD_TYPE = 0x42474C4DU;  // 'BGLM'
        static constexpr std::uint32_t RECORD_VERSION = 1U;
        static constexpr std::size_t MAX_CONTAINERS = 512U;
        static constexpr float FALLBACK_DAYS = 2.0F;

        enum class Outcome : unsigned char {
            restocked,
            not_due,
            loaded,
            menu_open,
            no_respawn,
        };

        [[nodiscard]] static BglMerchantRestock& get() noexcept;

        // Evaluates whether container_id should be restocked right now and updates refill tracking.
        // When Outcome::restocked is returned, the caller executes container.ResetInventory(false).
        [[nodiscard]] Outcome evaluate(std::uint32_t container_id, float current_day, bool respawn_flag,
                                       bool cell_attached, bool inventory_menu_open,
                                       float refill_days = FALLBACK_DAYS);

        [[nodiscard]] static const char* name(Outcome outcome) noexcept;

        // Co-save serialization ('BGLM'): count (uint32) followed by count * {uint32 container_id, float day}.
        [[nodiscard]] std::vector<std::uint8_t> serialize() const;

        // Co-save deserialization ('BGLM'): resolves each container FormID through resolve_form_id
        // (return 0 to drop containers whose plugin was removed). Rejects invalid version/size whole.
        using ResolveFormId = std::function<std::uint32_t(std::uint32_t)>;
        [[nodiscard]] bool deserialize(std::uint32_t version, std::span<const std::uint8_t> bytes,
                                       const ResolveFormId& resolve_form_id = {});

        // Current tracked refill day for diagnostics/tests.
        [[nodiscard]] std::optional<float> last_refill_day(std::uint32_t container_id) const;
        [[nodiscard]] std::size_t tracked_count() const;

        void reset();

    private:
        struct SavedRefill final {
            std::uint32_t container_id{};
            float day{};
        };
        static_assert(sizeof(SavedRefill) == 8);

        mutable std::mutex mutex_;
        std::unordered_map<std::uint32_t, float> refills_;
    };

}  // namespace synth
