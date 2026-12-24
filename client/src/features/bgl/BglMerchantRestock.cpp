// Background Life merchant container restock state machine. See BglMerchantRestock.h.

#include "features/bgl/BglMerchantRestock.h"

#include <algorithm>
#include <cmath>
#include <cstring>

namespace synth {

    BglMerchantRestock& BglMerchantRestock::get() noexcept {
        static BglMerchantRestock instance;
        return instance;
    }

    BglMerchantRestock::Outcome BglMerchantRestock::evaluate(std::uint32_t container_id, float current_day,
                                                             bool respawn_flag, bool cell_attached,
                                                             bool inventory_menu_open, float refill_days) {
        if (container_id == 0U || !respawn_flag) {
            return Outcome::no_respawn;
        }
        const float effective_days = (std::isfinite(refill_days) && refill_days > 0.0F) ? refill_days : FALLBACK_DAYS;
        std::scoped_lock lock{mutex_};
        if (!std::isfinite(current_day) || current_day < 0.0F || cell_attached) {
            if (std::isfinite(current_day) && current_day >= 0.0F) {
                if (!refills_.contains(container_id) && refills_.size() >= MAX_CONTAINERS) {
                    const auto oldest = std::min_element(refills_.begin(), refills_.end(),
                        [](const auto& left, const auto& right) { return left.second < right.second; });
                    refills_.erase(oldest);
                }
                refills_[container_id] = current_day;
            }
            return Outcome::loaded;
        }
        const auto found = refills_.find(container_id);
        // First read starts the refill clock rather than resetting immediately, so a merchant is never
        // refilled sooner than the game's respawn interval allows.
        if (found == refills_.end()) {
            if (refills_.size() >= MAX_CONTAINERS) {
                const auto oldest = std::min_element(refills_.begin(), refills_.end(),
                    [](const auto& left, const auto& right) { return left.second < right.second; });
                refills_.erase(oldest);
            }
            refills_[container_id] = current_day;
            return Outcome::not_due;
        }
        if (current_day >= found->second && (current_day - found->second) < effective_days) {
            return Outcome::not_due;
        }
        if (inventory_menu_open) {
            return Outcome::menu_open;
        }
        found->second = current_day;
        return Outcome::restocked;
    }

    const char* BglMerchantRestock::name(Outcome outcome) noexcept {
        switch (outcome) {
        case Outcome::restocked: return "restocked";
        case Outcome::not_due: return "not_due";
        case Outcome::loaded: return "loaded";
        case Outcome::menu_open: return "menu_open";
        case Outcome::no_respawn: return "no_respawn";
        }
        return "unknown";
    }

    std::vector<std::uint8_t> BglMerchantRestock::serialize() const {
        std::scoped_lock lock{mutex_};
        if (refills_.empty()) return {};
        const auto count = static_cast<std::uint32_t>(std::min<std::size_t>(refills_.size(), MAX_CONTAINERS));
        std::vector<std::uint8_t> bytes(sizeof(std::uint32_t) + count * sizeof(SavedRefill));
        std::memcpy(bytes.data(), &count, sizeof(count));
        std::size_t offset = sizeof(count);
        std::uint32_t written = 0;
        for (const auto& [container_id, day] : refills_) {
            if (written++ >= count) break;
            SavedRefill entry{container_id, day};
            std::memcpy(bytes.data() + offset, &entry, sizeof(entry));
            offset += sizeof(entry);
        }
        return bytes;
    }

    bool BglMerchantRestock::deserialize(std::uint32_t version, std::span<const std::uint8_t> bytes,
                                         const ResolveFormId& resolve_form_id) {
        std::uint32_t count{};
        if (version != RECORD_VERSION || bytes.size() < sizeof(count)) return false;
        std::memcpy(&count, bytes.data(), sizeof(count));
        if (count > MAX_CONTAINERS || bytes.size() != sizeof(count) + static_cast<std::size_t>(count) * sizeof(SavedRefill)) {
            return false;
        }
        std::unordered_map<std::uint32_t, float> loaded;
        loaded.reserve(count);
        for (std::uint32_t index = 0; index < count; ++index) {
            SavedRefill entry{};
            std::memcpy(&entry, bytes.data() + sizeof(count) + static_cast<std::size_t>(index) * sizeof(SavedRefill),
                        sizeof(entry));
            if (!std::isfinite(entry.day) || entry.day < 0.0F || entry.container_id == 0U) continue;
            const auto resolved = resolve_form_id ? resolve_form_id(entry.container_id) : entry.container_id;
            if (resolved != 0U) loaded[resolved] = entry.day;
        }
        std::scoped_lock lock{mutex_};
        refills_ = std::move(loaded);
        return true;
    }

    std::optional<float> BglMerchantRestock::last_refill_day(std::uint32_t container_id) const {
        std::scoped_lock lock{mutex_};
        const auto found = refills_.find(container_id);
        return found != refills_.end() ? std::optional<float>{found->second} : std::nullopt;
    }

    std::size_t BglMerchantRestock::tracked_count() const {
        std::scoped_lock lock{mutex_};
        return refills_.size();
    }

    void BglMerchantRestock::reset() {
        std::scoped_lock lock{mutex_};
        refills_.clear();
    }

}  // namespace synth
