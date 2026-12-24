#pragma once

#include "core/snapshot.hpp"

#include <algorithm>
#include <charconv>
#include <cstdint>
#include <map>
#include <optional>
#include <span>
#include <string>
#include <string_view>
#include <tuple>
#include <vector>

namespace synth::actions {

// Pickup selectors name a world reference, never an inventory base form or a nearest-name fallback.
[[nodiscard]] inline std::optional<core::NearbyItemSnapshot> select_pickup_item(
    std::span<const core::NearbyItemSnapshot> nearby, std::string_view observation,
    std::string_view selector) {
    if (nearby.size() > 32 || (observation != "complete" && observation != "partial") ||
        selector.size() < 12 || selector.size() > 255 ||
        !(selector.starts_with("0x") || selector.starts_with("0X")) || selector[10] != ':') return std::nullopt;
    std::uint32_t reference_id{};
    const auto parsed = std::from_chars(selector.data() + 2, selector.data() + 10, reference_id, 16);
    if (parsed.ec != std::errc{} || parsed.ptr != selector.data() + 10 || reference_id == 0) return std::nullopt;
    const auto name = selector.substr(11);
    if (name.find_first_not_of(" \t\r\n\v\f") == std::string_view::npos) return std::nullopt;
    std::optional<core::NearbyItemSnapshot> selected;
    for (const auto& item : nearby) {
        if (item.reference_id != reference_id) continue;
        if (selected || !item.valid() || item.count > 2147483647U || item.held ||
            item.display_name != name) return std::nullopt;
        selected = item;
    }
    return selected;
}

// Position and player-relative presentation may change during approach; identity and the whole stack may not.
[[nodiscard]] inline bool pickup_reference_matches(const core::NearbyItemSnapshot& selected,
                                                  const core::NearbyItemSnapshot& current) noexcept {
    return selected.valid() && current.valid() && !selected.held && !current.held &&
        selected.count <= 2147483647U && selected.reference_id == current.reference_id &&
        selected.base_form_id == current.base_form_id && selected.cell_form_id == current.cell_form_id &&
        selected.reference_origin_plugin == current.reference_origin_plugin &&
        selected.base_origin_plugin == current.base_origin_plugin && selected.cell_origin_plugin == current.cell_origin_plugin &&
        selected.form_type == current.form_type && selected.display_name == current.display_name && selected.count == current.count;
}

// Missing/unloaded is not retired: the native adapter must positively observe the selected reference's retirement.
enum class PickupReferenceState : unsigned char { unavailable, present, retired };

// Require complete inventory conservation; ammo is a pre-transfer total delta, null only when verified absent.
[[nodiscard]] inline bool pickup_postcondition(
    std::span<const core::InventoryItemSnapshot> before,
    std::span<const core::InventoryItemSnapshot> after,
    const core::NearbyItemSnapshot& selected, PickupReferenceState reference_state,
    std::string_view before_observation, std::string_view after_observation,
    const std::optional<core::InventoryItemSnapshot>& expected_ammunition = std::nullopt) {
    if (!selected.valid() || selected.count > 2147483647U || selected.held ||
        reference_state != PickupReferenceState::retired || before.size() > 512 || after.size() > 512 ||
        before_observation != "complete" || after_observation != "complete") return false;
    if (expected_ammunition && (!expected_ammunition->valid() || selected.form_type != 0x2B ||
        expected_ammunition->form_type != 0x2C || expected_ammunition->equipped ||
        expected_ammunition->form_id == selected.base_form_id || expected_ammunition->count > 2147483647U)) return false;
    using ItemKey = std::tuple<std::uint32_t, std::string_view, std::uint32_t, std::string_view>;
    std::map<ItemKey, std::uint64_t> remaining;
    for (const auto& item : before) {
        if (!item.valid() || item.count > 2147483647U) return false;
        remaining[{item.form_id, item.origin_plugin, item.form_type, item.display_name}] += item.count;
    }
    remaining[{selected.base_form_id, selected.base_origin_plugin, selected.form_type, selected.display_name}] += selected.count;
    if (expected_ammunition) {
        const auto& ammo = *expected_ammunition;
        remaining[{ammo.form_id, ammo.origin_plugin, ammo.form_type, ammo.display_name}] += ammo.count;
    }
    for (const auto& item : after) {
        if (!item.valid() || item.count > 2147483647U) return false;
        const auto entry = remaining.find({item.form_id, item.origin_plugin, item.form_type, item.display_name});
        if (entry == remaining.end() || entry->second < item.count) return false;
        entry->second -= item.count;
    }
    // Native pickup can auto-equip weapons. Full post-action inventory must report equipment changes separately.
    return std::ranges::all_of(remaining, [](const auto& entry) { return entry.second == 0; });
}

// Select Fallout's base caps record by identity, never a localized label or a similarly named mod item.
[[nodiscard]] inline std::optional<core::InventoryItemSnapshot> select_caps_item(
    std::span<const core::InventoryItemSnapshot> inventory, std::string_view observation) {
    if (observation != "complete" && observation != "partial") return std::nullopt;
    std::optional<core::InventoryItemSnapshot> selected;
    for (const auto& item : inventory) {
        if (item.form_id != 0x0000000F) continue;
        if (selected || !item.valid() || item.origin_plugin != "Fallout4.esm" || item.form_type != 0x23 ||
            item.equipped || item.count > 2147483647U) return std::nullopt;
        selected = item;
    }
    return selected;
}

// Engine-free representation of one extra-data list on a Caps stack for pickup-tag tolerance and diagnostics.
struct CapsExtraList final {
    std::uint32_t owner_id{};
    std::int32_t count{};
    bool leveled{};
    std::vector<std::uint32_t> extra_types;
};

struct CapsStackObservation final {
    bool readable{};
    std::int64_t total{};
    std::uint32_t entry_owner_id{};
    bool quest_object{};
    bool worn{};
    bool enchanted{};
    std::vector<CapsExtraList> lists;

    [[nodiscard]] std::int64_t plain_count() const noexcept {
        std::int64_t decorated{};
        for (const auto& list : lists) decorated += list.count;
        return total - decorated;
    }
};

// Caps picked up from the world keep one unowned extra-data list holding only the reference handle
// (Fallout 4 EXTRA_DATA_TYPE::kReferenceHandle) and optionally kCount. Accept such stacks for caps
// payments whenever the plain (unlisted) caps cover amount and no owner/quest/worn/enchanted flag is set.
inline constexpr std::uint32_t kCapsExtraReferenceHandle = 0x1CU;
inline constexpr std::uint32_t kCapsExtraCount = 0x24U;

[[nodiscard]] inline bool can_give_caps_with_pickup_tags(const CapsStackObservation& stack, std::int64_t amount,
                                                         std::uint32_t ref_handle_type = kCapsExtraReferenceHandle,
                                                         std::uint32_t count_type = kCapsExtraCount) noexcept {
    if (!stack.readable || amount <= 0 || stack.total < amount || stack.entry_owner_id != 0U ||
        stack.quest_object || stack.worn || stack.enchanted || stack.plain_count() < amount) {
        return false;
    }
    for (const auto& list : stack.lists) {
        if (list.owner_id != 0U || list.count <= 0 || list.leveled) return false;
        for (const auto type : list.extra_types) {
            if (type != ref_handle_type && type != count_type) return false;
        }
    }
    return true;
}

// Short per-stack diagnostic summary logged when a caps payment or trade is refused.
[[nodiscard]] inline std::string describe_caps_stack(const CapsStackObservation& stack) {
    std::string out = "readable=" + std::string{stack.readable ? "true" : "false"} +
        " total=" + std::to_string(stack.total) +
        " plain=" + std::to_string(stack.plain_count()) +
        " owner=" + std::to_string(stack.entry_owner_id) +
        " quest=" + std::string{stack.quest_object ? "1" : "0"} +
        " lists=" + std::to_string(stack.lists.size());
    return out;
}

// Split-stack consumable selection: copies of one ALCH base form split over several extra-data stacks
// (e.g. an owned bottle beside plain ones) count as ONE consumable match instead of failing as ambiguous.
[[nodiscard]] inline std::optional<core::InventoryItemSnapshot> select_consumable_item(
    std::span<const core::InventoryItemSnapshot> inventory, std::string_view observation,
    std::string_view selector) {
    if (selector.empty() || selector.size() > 255 ||
        (observation != "complete" && observation != "partial")) return std::nullopt;
    std::uint32_t form_id{};
    auto name = selector;
    auto id_text = selector.substr(0, selector.find(':'));
    const bool explicit_id = id_text.starts_with("0x") || id_text.starts_with("0X");
    if (explicit_id) id_text.remove_prefix(2);
    if (id_text.size() == 8) {
        const auto parsed = std::from_chars(id_text.data(), id_text.data() + id_text.size(), form_id, 16);
        if (parsed.ec != std::errc{} || parsed.ptr != id_text.data() + id_text.size()) form_id = 0;
        else {
            if (form_id == 0) return std::nullopt;
            name = selector.find(':') == std::string_view::npos ? std::string_view{} : selector.substr(selector.find(':') + 1);
            if (selector.find(':') != std::string_view::npos && name.empty()) return std::nullopt;
        }
    }
    if (explicit_id && form_id == 0) return std::nullopt;
    if (form_id == 0 && observation != "complete") return std::nullopt;
    std::optional<core::InventoryItemSnapshot> selected;
    std::uint64_t total{};
    for (const auto& item : inventory) {
        if (!item.valid() || item.form_type != 0x30 || item.equipped ||
            (form_id != 0 && item.form_id != form_id) ||
            (!name.empty() && item.display_name != name)) continue;
        if (selected && (selected->form_id != item.form_id || selected->origin_plugin != item.origin_plugin ||
                         selected->display_name != item.display_name)) {
            return std::nullopt;
        }
        total += item.count;
        if (total > 2147483647U) return std::nullopt;
        if (!selected) selected = item;
        selected->count = static_cast<std::uint32_t>(total);
    }
    return selected;
}

// Bind model text to one observed item; never use substring matches or invent an unobserved base ID.
[[nodiscard]] inline std::optional<core::InventoryItemSnapshot> select_equipment_item(
    std::span<const core::InventoryItemSnapshot> inventory, std::string_view observation,
    std::string_view selector) {
    if (selector.empty() || selector.size() > 255 ||
        (observation != "complete" && observation != "partial")) return std::nullopt;
    std::uint32_t form_id{};
    auto name = selector;
    auto id_text = selector.substr(0, selector.find(':'));
    const bool explicit_id = id_text.starts_with("0x") || id_text.starts_with("0X");
    if (explicit_id) id_text.remove_prefix(2);
    if (id_text.size() == 8) {
        const auto parsed = std::from_chars(id_text.data(), id_text.data() + id_text.size(), form_id, 16);
        if (parsed.ec != std::errc{} || parsed.ptr != id_text.data() + id_text.size()) form_id = 0;
        else {
            if (form_id == 0) return std::nullopt;
            name = selector.find(':') == std::string_view::npos ? std::string_view{} : selector.substr(selector.find(':') + 1);
            if (selector.find(':') != std::string_view::npos && name.empty()) return std::nullopt;
        }
    }
    if (explicit_id && form_id == 0) return std::nullopt;
    // A partial list cannot establish that a name is unique across unseen base forms.
    if (form_id == 0 && observation != "complete") return std::nullopt;
    std::optional<core::InventoryItemSnapshot> selected;
    for (const auto& item : inventory) {
        if (!item.valid() || (form_id != 0 && item.form_id != form_id) ||
            (!name.empty() && item.display_name != name)) continue;
        if (selected) return std::nullopt;
        selected = item;
    }
    return selected;
}

// Equipment may split a stack; verify the named item's aggregate state and preserve its entire base count.
[[nodiscard]] inline bool equipment_postcondition(
    std::span<const core::InventoryItemSnapshot> before,
    std::span<const core::InventoryItemSnapshot> after,
    const core::InventoryItemSnapshot& selected, bool equip) {
    std::uint64_t before_total{}, after_total{}, before_named{}, after_named{}, equipped{};
    for (const auto& item : before) {
        if (!item.valid() || item.form_id != selected.form_id || item.origin_plugin != selected.origin_plugin) return false;
        before_total += item.count;
        if (item.display_name == selected.display_name) before_named += item.count;
    }
    for (const auto& item : after) {
        if (!item.valid() || item.form_id != selected.form_id || item.origin_plugin != selected.origin_plugin) return false;
        after_total += item.count;
        if (item.display_name == selected.display_name) {
            after_named += item.count;
            if (item.equipped) equipped += item.count;
        }
    }
    return before_total != 0 && before_total == after_total && before_named != 0 &&
           before_named == after_named && (equip ? equipped == 1 : equipped == 0);
}

// Flat UnequipObject can return false despite completing the removal. Only an
// observed equipped-to-unequipped transition may override that return value.
[[nodiscard]] inline bool equipment_operation_confirmed(
    std::span<const core::InventoryItemSnapshot> before,
    std::span<const core::InventoryItemSnapshot> after,
    const core::InventoryItemSnapshot& selected, bool equip, bool accepted) {
    if (!accepted) {
        if (equip || !selected.equipped || !std::ranges::any_of(before, [&](const auto& item) {
                return item.form_id == selected.form_id && item.origin_plugin == selected.origin_plugin &&
                       item.display_name == selected.display_name && item.equipped;
            })) return false;
    }
    return equipment_postcondition(before, after, selected, equip);
}

// A consume receipt requires one observed ALCH item to disappear, with every other named stack preserved.
// Multiple split stacks of the same ALCH base & display name aggregate their count cleanly.
[[nodiscard]] inline bool consumption_postcondition(
    std::span<const core::InventoryItemSnapshot> before,
    std::span<const core::InventoryItemSnapshot> after,
    const core::InventoryItemSnapshot& selected) {
    if (!selected.valid() || selected.form_type != 0x30 || selected.equipped ||
        selected.count > 2147483647U || before.empty() || before.size() > 64 || after.size() > 64) return false;
    std::map<std::string_view, std::uint64_t> remaining;
    std::uint64_t matched_total{};
    for (const auto& item : before) {
        if (!item.valid() || item.form_id != selected.form_id || item.origin_plugin != selected.origin_plugin ||
            item.form_type != selected.form_type || item.equipped || item.count > 2147483647U) return false;
        if (item.display_name == selected.display_name) matched_total += item.count;
        remaining[item.display_name] += item.count;
    }
    if (matched_total == 0 || matched_total != selected.count) return false;
    --remaining[selected.display_name];
    for (const auto& item : after) {
        if (!item.valid() || item.form_id != selected.form_id || item.origin_plugin != selected.origin_plugin ||
            item.form_type != selected.form_type || item.equipped || item.count > 2147483647U) return false;
        const auto entry = remaining.find(item.display_name);
        if (entry == remaining.end() || entry->second < item.count) return false;
        entry->second -= item.count;
    }
    for (const auto& [name, count] : remaining) {
        if (count != 0) return false;
    }
    return true;
}

// A transfer may first unequip its exact named weapon/armor. No count, name,
// base identity or other equipped stack may change during that preparation.
[[nodiscard]] inline bool transfer_unequip_postcondition(
    std::span<const core::InventoryItemSnapshot> before,
    std::span<const core::InventoryItemSnapshot> after,
    const core::InventoryItemSnapshot& selected) {
    if (!selected.valid() || !selected.equipped ||
        (selected.form_type != 0x2B && selected.form_type != 0x1D) ||
        selected.count > 2147483647U || before.empty() || before.size() > 64 || after.size() > 64) return false;
    using Key = std::pair<std::string_view, bool>;
    std::map<Key, std::uint64_t> remaining;
    bool found{};
    const auto valid = [&](const auto& item) {
        return item.valid() && item.form_id == selected.form_id && item.origin_plugin == selected.origin_plugin &&
               item.form_type == selected.form_type && item.count <= 2147483647U;
    };
    for (const auto& item : before) {
        if (!valid(item)) return false;
        if (item.display_name == selected.display_name) {
            if (found || !item.equipped || item.count != selected.count) return false;
            found = true;
        }
        remaining[{item.display_name, item.equipped}] += item.count;
    }
    if (!found) return false;
    remaining[{selected.display_name, true}] -= selected.count;
    remaining[{selected.display_name, false}] += selected.count;
    for (const auto& item : after) {
        if (!valid(item)) return false;
        const auto entry = remaining.find({item.display_name, item.equipped});
        if (entry == remaining.end() || entry->second < item.count) return false;
        entry->second -= item.count;
    }
    return std::ranges::all_of(remaining, [](const auto& entry) { return entry.second == 0; });
}

// A transfer must conserve each named/equipped stack on both sides, not merely move a base-form total.
[[nodiscard]] inline bool transfer_postcondition(
    std::span<const core::InventoryItemSnapshot> donor_before,
    std::span<const core::InventoryItemSnapshot> donor_after,
    std::span<const core::InventoryItemSnapshot> recipient_before,
    std::span<const core::InventoryItemSnapshot> recipient_after,
    const core::InventoryItemSnapshot& selected, std::uint32_t amount) {
    if (!selected.valid() || selected.equipped || selected.count > 2147483647U ||
        amount == 0 || amount > 1000000 || amount > selected.count || donor_before.empty()) return false;
    const bool caps_multi_stack = selected.form_id == 0x0000000F && selected.origin_plugin == "Fallout4.esm" &&
                                  selected.form_type == 0x23;
    using Key = std::pair<std::string_view, bool>;
    const auto verify_side = [&](std::span<const core::InventoryItemSnapshot> before,
                                 std::span<const core::InventoryItemSnapshot> after, bool donor) {
        if (before.size() > 64 || after.size() > 64) return false;
        std::map<Key, std::uint64_t> remaining;
        bool found{};
        std::uint64_t donor_caps_total{};
        for (const auto& item : before) {
            if (!item.valid() || item.form_id != selected.form_id || item.origin_plugin != selected.origin_plugin ||
                item.form_type != selected.form_type || item.count > 2147483647U) return false;
            if (donor && item.display_name == selected.display_name) {
                if (caps_multi_stack) {
                    if (item.equipped) return false;
                    donor_caps_total += item.count;
                    if (donor_caps_total > 2147483647U) return false;
                    found = true;
                } else {
                    if (found || item.equipped || item.count != selected.count) return false;
                    found = true;
                }
            }
            remaining[{item.display_name, item.equipped}] += item.count;
        }
        const Key key{selected.display_name, false};
        if (donor) {
            if (!found || (caps_multi_stack && donor_caps_total < amount)) return false;
            remaining[key] -= amount;
        } else remaining[key] += amount;
        for (const auto& item : after) {
            if (!item.valid() || item.form_id != selected.form_id || item.origin_plugin != selected.origin_plugin ||
                item.form_type != selected.form_type || item.count > 2147483647U) return false;
            const auto entry = remaining.find({item.display_name, item.equipped});
            if (entry == remaining.end() || entry->second < item.count) return false;
            entry->second -= item.count;
        }
        return std::ranges::all_of(remaining, [](const auto& entry) { return entry.second == 0; });
    };
    return verify_side(donor_before, donor_after, true) && verify_side(recipient_before, recipient_after, false);
}

} // namespace synth::actions
