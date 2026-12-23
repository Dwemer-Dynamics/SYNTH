// Reads and removes the player's caps for the Background Life courier. See FlatCourierFee.h.

#include "fallout/flat/FlatCourierFee.h"

#if !defined(SYNTH_WITH_F4SEVR)

#include "fallout/commonlib_actions.hpp"
#include "trade/confirmed_trade.hpp"

#include <algorithm>
#include <atomic>

namespace synth {

    namespace {

        // The player's caps stacks, only when the game's live currency object is the caps item and all of it can be read.
        std::optional<adapters::commonlib::EquipmentInventory> caps(RE::PlayerCharacter& argPlayer, RE::TESBoundObject& argObject) {
            if (adapters::commonlib::currency_refusal(argObject)) return std::nullopt;
            return adapters::commonlib::equipment_inventory(argPlayer, argObject);
        }

        std::uint64_t total(const adapters::commonlib::EquipmentInventory& argCaps) {
            std::uint64_t sum = 0;
            for (const auto& item : argCaps.items) sum += item.count;
            return sum;
        }

    }

    std::optional<std::uint32_t> FlatCourierFee::carried() {
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* object = RE::TESForm::GetFormByID<RE::TESBoundObject>(0xF);
        const auto held = player && object ? caps(*player, *object) : std::nullopt;
        if (!held) return std::nullopt;
        return static_cast<std::uint32_t>(std::min<std::uint64_t>(total(*held), 2147483647U));
    }

    std::pair<BglCourierFees::State, std::uint32_t> FlatCourierFee::charge(std::uint32_t argCaps) {
        using State = BglCourierFees::State;
        namespace game = adapters::commonlib;
        if (trade::trading_stopped().load(std::memory_order_acquire)) return {State::free, 0};
        bool tried = false;
        try {
            auto* player = RE::PlayerCharacter::GetSingleton();
            auto* object = RE::TESForm::GetFormByID<RE::TESBoundObject>(0xF);
            if (!player || !object) return {State::agreed, 0};
            const auto epoch = adapters::FlatPickedReference::stamp();
            const auto before = caps(*player, *object);
            if (!before || game::menu_mode_active() || epoch != adapters::FlatPickedReference::stamp()) return {State::agreed, 0};
            if (before->items.empty()) return {State::free, 0};
            // One stack, as the confirmed caps transfer does: never more than agreed, never more than it holds.
            const auto largest = static_cast<std::size_t>(
                std::ranges::max_element(before->items, {}, &core::InventoryItemSnapshot::count) - before->items.begin());
            const auto take = static_cast<std::uint32_t>(std::min<std::uint64_t>(argCaps, before->items[largest].count));
            if (take == 0) return {State::free, 0};
            RE::TESObjectREFR::RemoveItemData remove{object, static_cast<std::int32_t>(take)};
            remove.stackData.push_back(before->stacks[largest].index);
            remove.reason = RE::ITEM_REMOVE_REASON::kNone;
            tried = true;
            (void)player->RemoveItem(remove);
            // Native callbacks may cross a load boundary, whose save has its own caps.
            const auto after = epoch == adapters::FlatPickedReference::stamp() ? caps(*player, *object) : std::nullopt;
            if (after && total(*after) == total(*before) - take) return {State::paid, take};
            if (after && total(*after) == total(*before)) return {State::free, 0};
        } catch (...) {
            if (!tried) return {State::agreed, 0};
            // The caps may be gone; nothing more is taken from here on.
        }
        trade::trading_stopped().store(true, std::memory_order_release);
        return {State::unknown, 0};
    }

}

#endif
