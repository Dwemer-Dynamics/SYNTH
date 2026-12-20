// Observe paired inventories on the VR game thread without initiating a transfer.
#include "fallout/vr/VrExchange.h"

#include "actions/gift_menu.hpp"

#include <utility>

namespace synth::adapters::commonlib {

// Count net units, never infer intent, price, or an instance from a base form.
std::string VrExchange::receipt(const Window& before, const Rows& player, const Rows& npc) {
    if (!actions::gift_menu_exchange_conserved(before.player, before.npc, player, npc)) return {};
    using Key = std::tuple<std::uint32_t, std::string_view, std::uint16_t, std::string_view>;
    std::map<Key, std::int64_t> changes;
    for (const auto& item : before.player)
        changes[{item.form_id, item.origin_plugin, item.form_type, item.display_name}] -= item.count;
    for (const auto& item : player)
        changes[{item.form_id, item.origin_plugin, item.form_type, item.display_name}] += item.count;
    std::int64_t out{}, in{};
    for (const auto& entry : changes) {
        if (entry.second < 0) out -= entry.second;
        else in += entry.second;
    }
    if (!out && !in) return {};
    return "SYNTHVR inventory change | Out " + std::to_string(out) + " | In " + std::to_string(in);
}

void VrExchange::check_support() {
    const REL::Offset2ID mappings{};
    // Menu map, read lock, string lookup/release reference resolution, plugin and HUD lookups in the VR SDK.
    const auto mapped = [&](std::uint64_t id) {
        return std::ranges::any_of(mappings, [id](const auto& row) { return row.id == id && row.offset; });
    };
    ready_ = vr_inventory_ready && mapped(578487) && mapped(1372435) && mapped(507142) &&
             mapped(1204430) && mapped(967277) && mapped(1376557) && mapped(1163005);
}

void VrExchange::reset() noexcept {
    sampled_ = false;
    window_.reset();
    armed_ = false;
}

// Early exits from the pump break continuity even if the next sample looks identical.
void VrExchange::finishFrame() noexcept {
    if (!std::exchange(sampled_, false)) reset();
}

// A clean gameplay frame must precede each window. A failed read disarms until the next one.
std::string VrExchange::observe(std::uint64_t generation, bool menu_mode, core::SnapshotClock::time_point now) {
    if (!ready_ || !generation) return {};
    sampled_ = true;
    if (!menu_mode && !window_) {
        armed_ = true;
        return {};
    }
    if (!armed_ && !window_) return {};
    auto previous = std::exchange(window_, std::nullopt);
    armed_ = false;
    auto* ui = RE::UI::GetSingleton();
    if (!ui) return {};
    RE::ObjectRefHandle handle;
    bool open{};
    {
        const RE::BSFixedString name{RE::ContainerMenu::MENU_NAME};
        const TryReadLock lock{RE::UI::GetMenuMapRWLock()};
        if (!lock.owns_lock()) return {};
        const auto it = ui->menuMap.find(name);
        if (it == ui->menuMap.end()) return {};
        const auto* menu = static_cast<RE::ContainerMenu*>(it->second.menu.get());
        open = menu && menu->OnStack();
        if (open) handle = menu->containerRef;
    }
    if (open != menu_mode || (!open && !previous)) return {};
    if (previous) {
        if (now < previous->opened || now - previous->opened > std::chrono::minutes{2} ||
            (open && handle != previous->owner.handle)) return {};
        handle = previous->owner.handle;
    }
    if (!handle) return {};
    const auto reference = handle.get();
    auto* actor = reference ? reference->As<RE::Actor>() : nullptr;
    auto* player = RE::PlayerCharacter::GetSingleton();
    if (!actor || !player || player->GetFormID() != 0x14 || actor == player ||
        !actor->GetParentCell() || actor->GetParentCell() != player->GetParentCell()) return {};
    for (auto* participant : {actor, static_cast<RE::Actor*>(player)}) {
        if (!participant->Get3D() || participant->IsDead(false) || participant->IsDisabled() ||
            participant->IsDeleted() || participant->IsInCombat()) return {};
    }
    auto* base = actor->GetObjectReference();
    if (!base || !base->GetFormID() || !actor->GetFormID()) return {};
    Owner owner{handle, actor->GetFormID(), base->GetFormID(), actor->GetParentCell()->GetFormID(),
                origin_plugin(*actor), origin_plugin(*base), playthrough_id(), generation, save_context_store.lifetime()};
    if (!owner.cell || owner.plugin.empty() || owner.base_plugin.empty() || owner.playthrough.empty() ||
        owner.playthrough == "unknown" || (previous && previous->owner != owner)) return {};
    if (previous && open) {
        window_ = std::move(previous);
        return {};
    }
    auto [player_rows, player_quality] = inventory_snapshot(*player);
    auto [npc_rows, npc_quality] = inventory_snapshot(*actor);
    if (player_quality != "complete" || npc_quality != "complete" ||
        owner.lifetime != save_context_store.lifetime() || menu_mode_active() != open) return {};
    if (previous) return receipt(*previous, player_rows, npc_rows);
    window_.emplace(Window{std::move(owner), std::move(player_rows), std::move(npc_rows), now});
    return {};
}

}  // namespace synth::adapters::commonlib
