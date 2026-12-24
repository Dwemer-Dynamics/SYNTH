// Flat-only load door discovery and interior exit BFS. See FlatLoadDoors.h.

#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)

#include "fallout/flat/FlatLoadDoors.h"
#include "fallout/commonlib_capture.hpp"

#include <RE/D/DoorTeleportData.h>
#include <RE/E/ExtraTeleport.h>
#include <RE/L/LOCK_LEVEL.h>
#include <RE/R/REFR_LOCK.h>

#include <algorithm>
#include <charconv>
#include <cmath>
#include <cstdio>
#include <mutex>

namespace synth::adapters::commonlib {

    namespace {
        [[nodiscard]] std::string hex_form(std::uint32_t form_id) {
            char buf[11]{};
            std::snprintf(buf, sizeof(buf), "0x%08X", form_id);
            return buf;
        }

        [[nodiscard]] std::string clean_label(std::string_view raw) {
            constexpr std::size_t kMaxLabelBytes = 128U;
            std::string out;
            out.reserve(std::min<std::size_t>(raw.size(), kMaxLabelBytes));
            bool space = true;
            for (const unsigned char ch : raw) {
                if (ch < 0x20U || ch == 0x7FU) {
                    if (!space && out.size() < kMaxLabelBytes) {
                        out.push_back(' ');
                        space = true;
                    }
                    continue;
                }
                if (ch == ' ') {
                    if (!space && out.size() < kMaxLabelBytes) {
                        out.push_back(' ');
                        space = true;
                    }
                    continue;
                }
                if (out.size() >= kMaxLabelBytes) break;
                out.push_back(static_cast<char>(ch));
                space = false;
            }
            while (!out.empty() && out.back() == ' ') out.pop_back();
            return out;
        }

        [[nodiscard]] bool door_locked(RE::TESObjectREFR& door) {
            auto* lock = door.GetLock();
            return lock != nullptr && lock->GetLockLevel(&door) != RE::LOCK_LEVEL::kUnlocked;
        }

        [[nodiscard]] bool plugin_equals(std::string_view left, std::string_view right) noexcept {
            const auto fold = [](unsigned char c) noexcept {
                return c >= 'A' && c <= 'Z' ? static_cast<unsigned char>(c + ('a' - 'A')) : c;
            };
            return std::ranges::equal(left, right, [&](unsigned char a, unsigned char b) {
                return fold(a) == fold(b);
            });
        }

        [[nodiscard]] bool actor_owns_door(RE::Actor& actor, RE::TESObjectREFR& door) {
            auto* owner = door.GetOwner();
            if (!owner) return false;
            if (owner == actor.GetNPC()) return true;
            if (auto* faction = owner->As<RE::TESFaction>()) {
                const auto memberships = faction_memberships(actor, actor.GetNPC());
                return std::ranges::any_of(memberships.factions, [id = faction->GetFormID()](const auto& member) {
                    return member.form_id == id && member.rank >= 0;
                });
            }
            return false;
        }

        [[nodiscard]] std::string destination_name(const RE::TESObjectREFR& far_door, const RE::TESObjectCELL& cell,
                                                   bool from_inside) {
            std::string name = clean_label(RE::TESFullName::GetFullName(cell));
            if (name.empty() && !cell.IsInterior() && cell.worldSpace) {
                name = clean_label(RE::TESFullName::GetFullName(*cell.worldSpace));
            }
            if (name.empty()) {
                if (const auto* loc = far_door.GetCurrentLocation()) {
                    name = clean_label(RE::TESFullName::GetFullName(*loc));
                }
            }
            if (!from_inside) return name;
            return name.empty() ? std::string{"Outside"} : "Outside, " + name;
        }

        [[nodiscard]] float distance_3d(const RE::NiPoint3& a, const RE::NiPoint3& b) noexcept {
            const float dx = a.x - b.x;
            const float dy = a.y - b.y;
            const float dz = a.z - b.z;
            return std::sqrt(dx * dx + dy * dy + dz * dz);
        }

        std::mutex g_ways_out_mutex;
        std::uint32_t g_ways_out_actor{};
        std::vector<protocol_native::WayOut> g_ways_out_cache;
    }  // namespace

    RE::NiPointer<RE::TESObjectREFR> FlatLoadDoors::linked_door(const RE::TESObjectREFR& door) {
        if (!door.extraList) return {};
        const TryReadLock lock{door.extraList->extraRWLock};
        if (!lock.owns_lock()) return {};
        const auto* teleport = static_cast<const RE::ExtraTeleport*>(
            door.extraList->extraData.GetByType(RE::ExtraTeleport::TYPE));
        if (!teleport || !teleport->teleportData) return {};
        return teleport->teleportData->linkedDoor.get();
    }

    RE::TESObjectCELL* FlatLoadDoors::cell_of(const RE::TESObjectREFR& reference) {
        if (auto* cell = reference.GetParentCell()) return cell;
        return reference.GetSaveParentCell();
    }

    std::optional<FlatLoadDoors::Outside> FlatLoadDoors::outside_of(RE::Actor& actor) {
        auto* start = actor.GetParentCell();
        if (!start) return std::nullopt;
        if (!start->IsInterior()) {
            return start->worldSpace ? std::optional<Outside>{Outside{start->worldSpace, actor.GetPosition()}}
                                     : std::nullopt;
        }
        std::vector<RE::TESObjectCELL*> interiors{start};
        for (std::size_t index = 0; index < interiors.size(); ++index) {
            // Collect scalar FormIDs only under the cell spinlock; inspect extraRWLock / teleport outside it.
            std::vector<std::uint32_t> ref_ids;
            interiors[index]->ForEachReference([&ref_ids](RE::TESObjectREFR* reference) {
                if (reference && !reference->IsDeleted() && !reference->IsDisabled() && reference->extraList) {
                    if (const auto id = reference->GetFormID(); id != 0U) ref_ids.push_back(id);
                }
                return RE::BSContainer::ForEachResult::kContinue;
            });
            std::vector<RE::NiPointer<RE::TESObjectREFR>> far_doors;
            for (const auto id : ref_ids) {
                auto* reference = RE::TESForm::GetFormByID<RE::TESObjectREFR>(id);
                if (!reference || reference->IsDeleted() || reference->IsDisabled()) continue;
                if (auto linked = linked_door(*reference)) {
                    far_doors.push_back(std::move(linked));
                }
            }
            for (const auto& far_door : far_doors) {
                auto* cell = cell_of(*far_door);
                if (!cell) continue;
                if (!cell->IsInterior()) {
                    if (cell->worldSpace) {
                        return Outside{cell->worldSpace, far_door->GetPosition()};
                    }
                } else if (interiors.size() < MAX_INTERIORS &&
                           std::ranges::find(interiors, cell) == interiors.end()) {
                    interiors.push_back(cell);
                }
            }
        }
        for (const auto* location = actor.GetCurrentLocation(); location; location = location->parentLoc) {
            const auto marker = location->worldLocMarker.get();
            if (!marker || marker->IsDeleted()) continue;
            auto* cell = cell_of(*marker);
            if (cell && !cell->IsInterior() && cell->worldSpace) {
                return Outside{cell->worldSpace, marker->GetPosition()};
            }
        }
        return std::nullopt;
    }

    std::vector<protocol_native::WayOut> FlatLoadDoors::nearby_ways_out(RE::Actor& actor, std::size_t max_doors) {
        std::vector<protocol_native::WayOut> result;
        const auto limit = std::min<std::size_t>(max_doors, MAX_WAYS_OUT);
        auto* start_cell = actor.GetParentCell();
        auto* tes = RE::TES::GetSingleton();
        if (limit == 0U || !start_cell || !tes) return result;
        const auto origin = actor.GetPosition();
        const bool from_inside = start_cell->IsInterior();
        // Collect scalar FormIDs only under the cell spinlock; resolve & inspect extraRWLock outside it.
        std::vector<std::uint32_t> door_ids;
        const auto collect = [&door_ids](RE::TESObjectREFR* reference) {
            if (!reference || reference->IsDeleted() || reference->IsDisabled() || !reference->extraList) {
                return RE::BSContainer::ForEachResult::kContinue;
            }
            const auto id = reference->GetFormID();
            if (id != 0U && std::ranges::find(door_ids, id) == door_ids.end()) {
                door_ids.push_back(id);
            }
            return RE::BSContainer::ForEachResult::kContinue;
        };
        tes->ForEachReferenceInRange(&actor, ENTRANCE_RANGE, collect);
        if (!from_inside && start_cell->worldSpace && start_cell->worldSpace->persistentCell) {
            start_cell->worldSpace->persistentCell->ForEachReferenceInRange(origin, ENTRANCE_RANGE, collect);
        }
        struct Candidate final {
            protocol_native::WayOut way;
            float distance{};
            std::uint32_t form_id{};
        };
        std::vector<Candidate> candidates;
        for (const auto id : door_ids) {
            auto* door = RE::TESForm::GetFormByID<RE::TESObjectREFR>(id);
            if (!door || door->IsDeleted() || door->IsDisabled()) continue;
            const auto far_door = linked_door(*door);
            const auto* dest_cell = far_door ? cell_of(*far_door) : nullptr;
            const float gap = distance_3d(origin, door->GetPosition());
            if (!dest_cell || !std::isfinite(gap) || gap > ENTRANCE_RANGE) continue;
            if (door_locked(*door) && !actor_owns_door(actor, *door)) continue;
            std::string label = destination_name(*far_door, *dest_cell, from_inside);
            const std::string kind = clean_label(RE::TESFullName::GetFullName(*door));
            if (label.empty()) label = kind;
            else if (!kind.empty() && kind != label) label += " (" + kind + ")";
            if (label.empty()) continue;
            if (label.size() > 128U) label.resize(128U);
            protocol_native::WayOut way;
            way.name = std::move(label);
            if (auto plug = origin_plugin(*door); !plug.empty()) {
                way.door_ref = std::pair<std::string, std::string>{hex_form(door->GetFormID()), std::move(plug)};
            }
            if (auto cell_name = clean_label(RE::TESFullName::GetFullName(*dest_cell)); !cell_name.empty()) {
                way.destination_cell = std::move(cell_name);
            }
            if (!dest_cell->IsInterior() && dest_cell->worldSpace) {
                if (auto ws_name = clean_label(RE::TESFullName::GetFullName(*dest_cell->worldSpace)); !ws_name.empty()) {
                    way.destination_worldspace = std::move(ws_name);
                }
            }
            candidates.push_back(Candidate{std::move(way), gap, door->GetFormID()});
        }
        std::ranges::sort(candidates, [](const Candidate& left, const Candidate& right) {
            return left.distance != right.distance ? left.distance < right.distance : left.form_id < right.form_id;
        });
        for (auto& candidate : candidates) {
            if (result.size() >= limit) break;
            result.push_back(std::move(candidate.way));
        }
        return result;
    }

    std::optional<FlatLoadDoors::ResolvedDoor> FlatLoadDoors::resolve_door(RE::Actor& actor, std::uint32_t door_ref,
                                                                           std::string_view door_plugin,
                                                                           std::string_view door_name) {
        if (door_ref != 0U) {
            auto* door = RE::TESForm::GetFormByID<RE::TESObjectREFR>(door_ref);
            if (!door || door->IsDeleted() || door->IsDisabled()) return std::nullopt;
            if (!door_plugin.empty() && !plugin_equals(origin_plugin(*door), door_plugin)) return std::nullopt;
            const auto* actor_cell = actor.GetParentCell();
            const auto* door_cell = cell_of(*door);
            const bool same_space = actor_cell && door_cell &&
                (actor_cell == door_cell || (!actor_cell->IsInterior() && !door_cell->IsInterior() &&
                                             actor_cell->worldSpace && actor_cell->worldSpace == door_cell->worldSpace));
            const float gap = distance_3d(actor.GetPosition(), door->GetPosition());
            if (!same_space || !std::isfinite(gap) || gap > ENTRANCE_RANGE) return std::nullopt;
            if (door_locked(*door) && !actor_owns_door(actor, *door)) return std::nullopt;
            auto far_door = linked_door(*door);
            if (!far_door) return std::nullopt;
            return ResolvedDoor{door, std::move(far_door), std::string{door_name}};
        }
        if (door_name.empty()) return std::nullopt;
        for (const auto& way : nearby_ways_out(actor)) {
            if (way.name != door_name || !way.door_ref || way.door_ref->first.size() != 10 ||
                !way.door_ref->first.starts_with("0x"))
                continue;
            std::uint32_t parsed{};
            const auto res = std::from_chars(way.door_ref->first.data() + 2, way.door_ref->first.data() + 10, parsed, 16);
            if (res.ec == std::errc{} && parsed != 0U) {
                return resolve_door(actor, parsed, way.door_ref->second, door_name);
            }
        }
        return std::nullopt;
    }

    void FlatLoadDoors::publish_for_actor(std::uint32_t actor_form_id) {
        std::vector<protocol_native::WayOut> ways;
        if (actor_form_id != 0U && actor_form_id != 0x14U) {
            if (auto* actor = RE::TESForm::GetFormByID<RE::Actor>(actor_form_id);
                actor && !actor->IsDeleted() && !actor->IsDisabled() && actor->Get3D()) {
                ways = nearby_ways_out(*actor);
            }
        }
        std::scoped_lock lock{g_ways_out_mutex};
        g_ways_out_actor = actor_form_id;
        g_ways_out_cache = std::move(ways);
    }

    std::vector<protocol_native::WayOut> FlatLoadDoors::cached_ways_out(std::uint32_t actor_form_id) {
        std::scoped_lock lock{g_ways_out_mutex};
        if (actor_form_id == 0U || g_ways_out_actor != actor_form_id) return {};
        return g_ways_out_cache;
    }

    void FlatLoadDoors::clear_cache() {
        std::scoped_lock lock{g_ways_out_mutex};
        g_ways_out_actor = 0U;
        g_ways_out_cache.clear();
    }

}  // namespace synth::adapters::commonlib

#endif  // defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
