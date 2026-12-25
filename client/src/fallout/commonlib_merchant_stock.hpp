#pragma once

#include "core/merchant_stock.hpp"
#include "fallout/commonlib_capture.hpp"
#include "protocol/v1_codec.hpp"

#include <algorithm>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

// Live merchant vendor-chest stock & caps reader (context.merchant_stock.v1).
// Shared by Flat (CommonLibF4) and VR (CommonLibF4VR): every struct offset used below is static_assert-verified
// identical across both pinned SDKs with zero unverified offsets and zero PrismaUI / Flat-only dependencies.
namespace synth::adapters::commonlib {

class MerchantStockScan final {
public:
    static constexpr std::uint32_t vendor_faction_flag = 1U << 14;  // FACT DATA kVendor (0x4000)
    static constexpr std::size_t max_candidates = 16U;
    static constexpr std::uint32_t max_base_container_entries = 256U;
    static constexpr auto refresh_interval = std::chrono::seconds{5};

    // Compile-time ABI parity checks verified on both Flat (CommonLibF4) and VR (CommonLibF4VR).
    static_assert(sizeof(RE::TESFaction) == 0x100);
    static_assert(offsetof(RE::TESFaction, data) == 0x58);
    static_assert(offsetof(RE::TESFaction, vendorData) == 0xA8);
    static_assert(offsetof(RE::FACTION_VENDOR_DATA, merchantContainer) == 0x28);
    static_assert(offsetof(RE::Actor, vendorFaction) == 0x330);
    static_assert(sizeof(RE::TESObjectCONT) == 0x170);
    static_assert(sizeof(RE::ContainerObject) == 0x18);

    // Game thread: inspect the targeted NPC (or nearest living merchant in snapshot) when merchant_stock is granted.
    static void refresh(std::uint32_t target_form_id, const core::RuntimeSnapshot& snapshot,
                        core::SnapshotClock::time_point now) {
        if (!world_ready_for_capture() || inventory_menu_open()) return;
        const auto lifetime = save_context_store.lifetime();
        if (lifetime == 0) return;
        const auto& pid = snapshot.player().playthrough_id();
        if (pid.empty()) return;

        // Build ordered candidate FormIDs: targeted NPC first, then talking/nearest living NPCs in the scene.
        std::vector<std::uint32_t> candidates;
        candidates.reserve(max_candidates);
        if (target_form_id != 0 && target_form_id != 0x14U) candidates.push_back(target_form_id);

        struct SceneCandidate final {
            std::uint32_t form_id{};
            bool talking{};
            double dist_sq{};
        };
        std::vector<SceneCandidate> scene_actors;
        scene_actors.reserve(snapshot.actors().size());
        const auto player_pos = snapshot.player_pose().position();
        for (const auto& actor : snapshot.actors()) {
            if (!actor.alive() || actor.disabled() || actor.form_id() == 0 || actor.form_id() == 0x14U) continue;
            if (actor.form_id() == target_form_id) continue;
            const double dx = actor.position().x - player_pos.x;
            const double dy = actor.position().y - player_pos.y;
            const double dz = actor.position().z - player_pos.z;
            scene_actors.push_back({actor.form_id(), actor.talking_to_player(), dx * dx + dy * dy + dz * dz});
        }
        std::ranges::sort(scene_actors, [](const SceneCandidate& left, const SceneCandidate& right) {
            if (left.talking != right.talking) return left.talking;
            if (left.dist_sq != right.dist_sq) return left.dist_sq < right.dist_sq;
            return left.form_id < right.form_id;
        });
        for (const auto& entry : scene_actors) {
            if (candidates.size() >= max_candidates) break;
            candidates.push_back(entry.form_id);
        }

        for (const auto candidate_id : candidates) {
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(candidate_id);
            if (!actor || actor->IsDeleted() || actor->IsDisabled() || actor->IsDead(false)) continue;
            auto* chest = resolve_vendor_container(*actor);
            if (!chest) continue;

            // Reuse fresh cached reading for this merchant within the throttle window.
            if (cache_.is_fresh(candidate_id, pid, lifetime, now, refresh_interval)) return;

            auto actor_plugin = origin_plugin(*actor);
            if (!core::valid_merchant_plugin(actor_plugin)) continue;
            auto actor_name = bounded_label(actor->GetDisplayFullName());
            if (actor_name.empty()) actor_name = form_fallback(*actor);

            auto reading = read_vendor_chest(*actor, *chest, std::move(actor_plugin), pid, std::move(actor_name));
            if (!reading) continue;
            if (save_context_store.lifetime() != lifetime) return;
            cache_.store(std::move(*reading), lifetime, now);
            return;
        }
    }

    // Any thread: return the cached merchant stock ONLY if it matches this playthrough/lifetime AND an actor present
    // in `audience` (or `actor_states` via the caller's audience list), preferring `target` if present.
    [[nodiscard]] static std::optional<protocol_native::MerchantStock> merchant_stock(
        const core::RuntimeSnapshot& snapshot,
        const std::optional<protocol_native::Identity>& target,
        const std::vector<protocol_native::Identity>& audience) {
        const auto lifetime = save_context_store.lifetime();
        if (lifetime == 0) return std::nullopt;
        const auto cached = cache_.get_for_playthrough(snapshot.player().playthrough_id(), lifetime);
        if (!cached) return std::nullopt;

        const auto actor_hex = core::format_form_id_hex(cached->actor_form_id);
        const auto matches = [&](const protocol_native::Identity& id) {
            return core::ascii_iequals(id.form_id, actor_hex) &&
                   core::ascii_iequals(id.origin_plugin, cached->actor_origin_plugin) &&
                   id.playthrough_id == cached->playthrough_id;
        };

        const protocol_native::Identity* matched = nullptr;
        if (target && matches(*target)) {
            // Confirm target is also in audience so the published payload is self-consistent.
            if (const auto found = std::ranges::find_if(audience, matches); found != audience.end()) matched = &*found;
        } else {
            if (const auto found = std::ranges::find_if(audience, matches); found != audience.end()) matched = &*found;
        }
        if (!matched) return std::nullopt;

        protocol_native::MerchantStock wire;
        wire.actor = protocol_native::Identity{
            actor_hex,
            cached->actor_origin_plugin,
            cached->playthrough_id,
            !matched->display_name.empty() ? matched->display_name : cached->actor_display_name};
        wire.caps = cached->caps;
        wire.observation = cached->observation;
        wire.items.reserve(cached->items.size());
        for (const auto& entry : cached->items) {
            wire.items.push_back(protocol_native::MerchantStockItem{
                entry.form_id, entry.origin_plugin, entry.display_name, entry.form_type, entry.count, entry.value});
        }
        return wire;
    }

    // Any thread: clear cached vendor reading on save load / session invalidation so Save A never leaks into Save B.
    static void clear() {
        cache_.clear();
    }

private:
    [[nodiscard]] static bool inventory_menu_open() noexcept {
        auto* ui = RE::UI::GetSingleton();
        if (!ui) return false;
        static const RE::BSFixedString barter{"BarterMenu"};
        static const RE::BSFixedString container{"ContainerMenu"};
        static const RE::BSFixedString gift{"GiftMenu"};
        static const RE::BSFixedString loading{"LoadingMenu"};
        static const RE::BSFixedString pause{"PauseMenu"};
        return ui->GetMenuOpen(barter) || ui->GetMenuOpen(container) || ui->GetMenuOpen(gift) ||
               ui->GetMenuOpen(loading) || ui->GetMenuOpen(pause);
    }

    [[nodiscard]] static bool valid_chest_ref(RE::TESObjectREFR* chest) noexcept {
        if (!chest || chest->IsDeleted() || chest->IsDisabled()) return false;
        const auto* base = chest->GetObjectReference();
        if (!base || !base->Is(RE::ENUM_FORM_ID::kCONT)) return false;
        return RE::TESForm::GetFormByID<RE::TESObjectREFR>(chest->GetFormID()) == chest;
    }

    [[nodiscard]] static bool sellable_form_type(RE::ENUM_FORM_ID type) noexcept {
        switch (type) {
            case RE::ENUM_FORM_ID::kWEAP:
            case RE::ENUM_FORM_ID::kARMO:
            case RE::ENUM_FORM_ID::kALCH:
            case RE::ENUM_FORM_ID::kAMMO:
            case RE::ENUM_FORM_ID::kMISC:
            case RE::ENUM_FORM_ID::kBOOK:
            case RE::ENUM_FORM_ID::kNOTE:
            case RE::ENUM_FORM_ID::kINGR:
                return true;
            default:
                return false;
        }
    }

    // Resolve the actor's vendor container safely without guessing offsets. Checks RE::Actor::vendorFaction first,
    // then active vendor factions on the actor's TESNPC (+ runtime ExtraFactionChanges on Flat).
    [[nodiscard]] static RE::TESObjectREFR* resolve_vendor_container(RE::Actor& actor) {
        if (auto* vf = actor.vendorFaction; vf && !vf->IsDeleted() &&
            (vf->data.flags & vendor_faction_flag) != 0 && valid_chest_ref(vf->vendorData.merchantContainer)) {
            return vf->vendorData.merchantContainer;
        }

        const auto* npc = actor.GetNPC();
        if (!npc || npc->factions.size() > maximum_faction_source_entries) return nullptr;

        std::vector<std::pair<RE::TESFaction*, std::int16_t>> effective;
        effective.reserve(npc->factions.size());
        for (const auto& entry : npc->factions) {
            if (entry.faction != nullptr)
                effective.emplace_back(entry.faction, static_cast<std::int16_t>(entry.rank));
        }
#if !defined(SYNTH_WITH_F4SEVR)
        std::vector<std::pair<RE::TESFaction*, std::int16_t>> changes;
        if (copy_faction_changes(actor, changes)) {
            for (const auto& [faction, rank] : changes) {
                if (faction == nullptr) continue;
                auto existing = std::ranges::find(effective, faction, &std::pair<RE::TESFaction*, std::int16_t>::first);
                if (existing != effective.end()) existing->second = rank;
                else effective.emplace_back(faction, rank);
            }
        }
#endif
        for (const auto& [faction, rank] : effective) {
            if (!faction || rank < 0 || faction->IsDeleted()) continue;
            if ((faction->data.flags & vendor_faction_flag) == 0) continue;
            if (valid_chest_ref(faction->vendorData.merchantContainer)) return faction->vendorData.merchantContainer;
        }
        return nullptr;
    }

    [[nodiscard]] static std::optional<core::MerchantStockSnapshot> read_vendor_chest(
        RE::Actor& actor, RE::TESObjectREFR& chest, std::string actor_plugin,
        std::string playthrough_id, std::string actor_name) {
        std::vector<core::RawMerchantItem> raw;
        bool source_partial = false;

        if (chest.inventoryList != nullptr) {
            auto [rows, observation] = inventory_snapshot(chest);
            if (observation == "unavailable") return std::nullopt;
            if (observation != "complete") source_partial = true;
            if (actor.IsDeleted() || actor.IsDisabled() || chest.IsDeleted() || chest.IsDisabled()) return std::nullopt;
            raw.reserve(rows.size());
            for (const auto& item : rows) {
                if (item.form_id == 0 || item.count == 0) continue;
                if (core::is_bottlecaps_item(item.form_id, item.origin_plugin)) {
                    raw.push_back(core::RawMerchantItem{
                        item.form_id, item.origin_plugin, "Bottlecap",
                        item.form_type, item.count, 1U});
                    continue;
                }
                if (item.form_id >= 0xFF000000U) continue;
                auto* obj = RE::TESForm::GetFormByID<RE::TESBoundObject>(item.form_id);
                if (!obj || !sellable_form_type(obj->GetFormType()) || !obj->GetPlayable(nullptr)) continue;
                raw.push_back(core::RawMerchantItem{
                    item.form_id,
                    item.origin_plugin,
                    item.display_name,
                    item.form_type,
                    item.count,
                    static_cast<std::uint32_t>(std::max<std::int32_t>(0, item.value))});
            }
        } else {
            // Uninitialized BGSInventoryList: read base TESContainer entries without mutating game state.
            const auto* cont = chest.GetObjectReference() ? chest.GetObjectReference()->As<RE::TESObjectCONT>() : nullptr;
            if (!cont || !cont->containerObjects) return std::nullopt;
            source_partial = true;
            const auto count_entries = std::min<std::uint32_t>(cont->numContainerObjects, max_base_container_entries);
            raw.reserve(count_entries);
            for (std::uint32_t index = 0; index < count_entries; ++index) {
                const auto* entry = cont->containerObjects[index];
                if (!entry || !entry->obj || entry->count <= 0) continue;
                auto* obj = entry->obj;
                if (obj->Is(RE::ENUM_FORM_ID::kLVLI)) continue;
                auto plugin = origin_plugin(*obj);
                if (!core::valid_merchant_plugin(plugin)) continue;
                const auto form_id = obj->GetFormID();
                const auto item_count = static_cast<std::uint32_t>(entry->count);
                if (core::is_bottlecaps_item(form_id, plugin)) {
                    raw.push_back(core::RawMerchantItem{
                        form_id, std::move(plugin), "Bottlecap",
                        static_cast<std::uint16_t>(obj->GetFormType()), item_count, 1U});
                    continue;
                }
                if (form_id == 0 || form_id >= 0xFF000000U) continue;
                if (!sellable_form_type(obj->GetFormType()) || !obj->GetPlayable(nullptr)) continue;
                const auto full = RE::TESFullName::GetFullName(*obj);
                auto name = bounded_label(std::string{full}.c_str());
                if (name.empty()) continue;
                std::uint32_t unit_value{};
                if (const auto* val = obj->As<RE::TESValueForm>()) {
                    unit_value = static_cast<std::uint32_t>(std::max<std::int32_t>(0, val->GetFormValue()));
                }
                raw.push_back(core::RawMerchantItem{
                    form_id,
                    std::move(plugin),
                    std::move(name),
                    static_cast<std::uint16_t>(obj->GetFormType()),
                    item_count,
                    unit_value});
            }
        }

        return core::build_merchant_stock(
            actor.GetFormID(),
            std::move(actor_plugin),
            std::move(playthrough_id),
            std::move(actor_name),
            raw,
            source_partial);
    }

    inline static core::MerchantStockCache<core::SnapshotClock> cache_;
};

}  // namespace synth::adapters::commonlib
