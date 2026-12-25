#pragma once

#include <algorithm>
#include <array>
#include <cctype>
#include <chrono>
#include <cstdint>
#include <cstdio>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace synth::core {

// Pure, engine-free merchant vendor-chest stock model and bounded normalizer (context.merchant_stock.v1).
// Shared by Flat, VR, codec validation, and unit tests.
struct MerchantStockLimits final {
    static constexpr std::uint32_t bottlecaps_form_id = 0x0000000FU;
    static constexpr std::uint32_t max_caps = 10'000'000U;
    static constexpr std::size_t max_items = 24U;
    static constexpr std::size_t max_name_bytes = 128U;
    static constexpr std::uint32_t max_item_count = 99'999U;
    static constexpr std::uint32_t max_item_value = 1'000'000U;
    static constexpr std::uint16_t min_form_type = 1U;
    static constexpr std::uint16_t max_form_type = 255U;
};

struct RawMerchantItem final {
    std::uint32_t form_id{};
    std::string origin_plugin;
    std::string display_name;
    std::uint16_t form_type{};
    std::uint32_t count{};
    std::uint32_t value{};
};

struct MerchantStockEntry final {
    std::string form_id;
    std::string origin_plugin;
    std::string display_name;
    std::uint16_t form_type{};
    std::uint32_t count{};
    std::uint32_t value{};

    bool operator==(const MerchantStockEntry&) const = default;
};

struct MerchantStockSnapshot final {
    std::uint32_t actor_form_id{};
    std::string actor_origin_plugin;
    std::string playthrough_id;
    std::string actor_display_name;
    std::uint32_t caps{};
    std::string observation{"complete"};
    std::vector<MerchantStockEntry> items;

    bool operator==(const MerchantStockSnapshot&) const = default;
};

[[nodiscard]] inline bool ascii_iequals(std::string_view left, std::string_view right) noexcept {
    if (left.size() != right.size()) return false;
    for (std::size_t index = 0; index < left.size(); ++index) {
        const auto a = static_cast<unsigned char>(left[index]);
        const auto b = static_cast<unsigned char>(right[index]);
        const auto la = (a >= 'A' && a <= 'Z') ? static_cast<unsigned char>(a + 32) : a;
        const auto lb = (b >= 'A' && b <= 'Z') ? static_cast<unsigned char>(b + 32) : b;
        if (la != lb) return false;
    }
    return true;
}

[[nodiscard]] inline bool valid_merchant_plugin(std::string_view plugin) noexcept {
    if (plugin.size() < 5 || plugin.size() > 255) return false;
    if (plugin.find_first_of("/\\") != std::string_view::npos) return false;
    const auto suffix = plugin.substr(plugin.size() - 4);
    return ascii_iequals(suffix, ".esm") || ascii_iequals(suffix, ".esp") || ascii_iequals(suffix, ".esl");
}

[[nodiscard]] inline std::string format_form_id_hex(std::uint32_t form_id) {
    char buffer[11]{};
    std::snprintf(buffer, sizeof(buffer), "0x%08X", form_id);
    return std::string{buffer};
}

// UTF-8 safe bounded single-line display name (<= max_name_bytes, control characters stripped).
[[nodiscard]] inline std::string sanitize_merchant_name(std::string_view raw,
                                                        std::size_t limit = MerchantStockLimits::max_name_bytes) {
    std::string out;
    out.reserve(std::min(raw.size(), limit));
    for (unsigned char ch : raw) {
        if (ch < 0x20 || ch == 0x7F) continue;
        out.push_back(static_cast<char>(ch));
    }
    // Trim leading/trailing ASCII spaces.
    while (!out.empty() && out.front() == ' ') out.erase(out.begin());
    while (!out.empty() && out.back() == ' ') out.pop_back();
    if (out.size() > limit) {
        out.resize(limit);
        while (!out.empty() && (static_cast<unsigned char>(out.back()) & 0xC0U) == 0x80U) out.pop_back();
        if (!out.empty() && (static_cast<unsigned char>(out.back()) & 0x80U) != 0U) out.pop_back();
        while (!out.empty() && out.back() == ' ') out.pop_back();
    }
    return out;
}

[[nodiscard]] inline bool is_bottlecaps_item(std::uint32_t form_id, std::string_view origin_plugin) noexcept {
    return form_id == MerchantStockLimits::bottlecaps_form_id && ascii_iequals(origin_plugin, "Fallout4.esm");
}

// Aggregates raw vendor container rows into a normalized, deduplicated, value-sorted, 24-item-bounded
// MerchantStockSnapshot. Bottlecaps (Fallout4.esm 0x0000000F) are counted into `caps` and excluded from `items`.
[[nodiscard]] inline MerchantStockSnapshot build_merchant_stock(
    std::uint32_t actor_form_id,
    std::string actor_origin_plugin,
    std::string playthrough_id,
    std::string actor_display_name,
    const std::vector<RawMerchantItem>& raw_items,
    bool source_partial) {
    MerchantStockSnapshot result;
    result.actor_form_id = actor_form_id;
    result.actor_origin_plugin = std::move(actor_origin_plugin);
    result.playthrough_id = std::move(playthrough_id);
    result.actor_display_name = sanitize_merchant_name(actor_display_name, 255);

    struct Aggregated final {
        std::uint32_t form_id{};
        std::string origin_plugin;
        std::string display_name;
        std::uint16_t form_type{};
        std::uint64_t count{};
        std::uint32_t value{};
    };

    std::uint64_t caps_total{};
    bool partial = source_partial;
    std::vector<Aggregated> merged;
    merged.reserve(std::min<std::size_t>(raw_items.size(), 64));

    for (const auto& item : raw_items) {
        if (item.form_id == 0 || item.count == 0 || !valid_merchant_plugin(item.origin_plugin)) {
            partial = true;
            continue;
        }
        if (is_bottlecaps_item(item.form_id, item.origin_plugin)) {
            caps_total += item.count;
            continue;
        }
        if (item.form_type < MerchantStockLimits::min_form_type ||
            item.form_type > MerchantStockLimits::max_form_type) {
            partial = true;
            continue;
        }
        auto clean_name = sanitize_merchant_name(item.display_name, MerchantStockLimits::max_name_bytes);
        if (clean_name.empty()) {
            partial = true;
            continue;
        }
        const auto clamped_value = std::min(item.value, MerchantStockLimits::max_item_value);
        auto existing = std::ranges::find_if(merged, [&](const Aggregated& row) {
            return row.form_id == item.form_id && ascii_iequals(row.origin_plugin, item.origin_plugin);
        });
        if (existing != merged.end()) {
            existing->count += item.count;
            if (clamped_value > existing->value) existing->value = clamped_value;
        } else {
            merged.push_back(Aggregated{
                item.form_id, item.origin_plugin, std::move(clean_name), item.form_type, item.count, clamped_value});
        }
    }

    const auto score = [](const Aggregated& row) noexcept -> std::uint64_t {
        const auto bounded_count = std::min<std::uint64_t>(row.count, 5ULL);
        return static_cast<std::uint64_t>(row.value) * bounded_count;
    };
    std::ranges::sort(merged, [&](const Aggregated& left, const Aggregated& right) {
        const auto ls = score(left);
        const auto rs = score(right);
        if (ls != rs) return ls > rs;
        if (left.value != right.value) return left.value > right.value;
        if (left.display_name != right.display_name) return left.display_name < right.display_name;
        if (left.form_id != right.form_id) return left.form_id < right.form_id;
        return left.origin_plugin < right.origin_plugin;
    });

    if (merged.size() > MerchantStockLimits::max_items) {
        merged.resize(MerchantStockLimits::max_items);
        partial = true;
    }

    result.caps = static_cast<std::uint32_t>(std::min<std::uint64_t>(caps_total, MerchantStockLimits::max_caps));
    result.observation = partial ? "partial" : "complete";
    result.items.reserve(merged.size());
    for (auto& row : merged) {
        const auto bounded_count = static_cast<std::uint32_t>(
            std::min<std::uint64_t>(row.count, MerchantStockLimits::max_item_count));
        result.items.push_back(MerchantStockEntry{
            format_form_id_hex(row.form_id),
            std::move(row.origin_plugin),
            std::move(row.display_name),
            row.form_type,
            bounded_count,
            row.value});
    }
    return result;
}

// Thread-safe, playthrough-scoped merchant stock cache with TTL throttle and explicit clear() for save isolation.
template <class Clock = std::chrono::steady_clock>
class MerchantStockCache final {
public:
    static constexpr auto default_ttl = std::chrono::seconds{5};

    void store(MerchantStockSnapshot snapshot, std::uint64_t lifetime, typename Clock::time_point now) {
        std::scoped_lock lock{mutex_};
        cached_ = std::move(snapshot);
        lifetime_ = lifetime;
        captured_at_ = now;
    }

    [[nodiscard]] bool is_fresh(std::uint32_t actor_form_id, std::string_view playthrough_id,
                                std::uint64_t lifetime, typename Clock::time_point now,
                                std::chrono::seconds ttl = default_ttl) const {
        std::scoped_lock lock{mutex_};
        return cached_.has_value() && cached_->actor_form_id == actor_form_id &&
               cached_->playthrough_id == playthrough_id && lifetime_ == lifetime &&
               now >= captured_at_ && (now - captured_at_) < ttl;
    }

    [[nodiscard]] std::optional<MerchantStockSnapshot> get_for_playthrough(
        std::string_view playthrough_id, std::uint64_t lifetime) const {
        std::scoped_lock lock{mutex_};
        if (!cached_ || cached_->playthrough_id != playthrough_id || lifetime_ != lifetime) return std::nullopt;
        return cached_;
    }

    void clear() {
        std::scoped_lock lock{mutex_};
        cached_.reset();
        lifetime_ = 0;
        captured_at_ = {};
    }

private:
    mutable std::mutex mutex_;
    std::optional<MerchantStockSnapshot> cached_;
    std::uint64_t lifetime_{};
    typename Clock::time_point captured_at_{};
};

}  // namespace synth::core
