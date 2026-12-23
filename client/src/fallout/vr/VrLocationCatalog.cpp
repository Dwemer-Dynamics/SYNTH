#include "fallout/vr/VrLocationCatalog.h"
#include "fallout/commonlib_capture.hpp"
#include "core/vr_native_context.hpp"

#include <F4SE/F4SE.h>
#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <cstdint>
#include <string>
#include <string_view>
#include <unordered_map>
#include <utility>

namespace synth::adapters {

namespace {

struct CatalogState final {
    std::vector<core::LoadedPlugin> plugins;
    std::unordered_map<std::string, RE::BGSLocation*> forms;
};

CatalogState& catalog_state() {
    static CatalogState state;
    return state;
}

std::string form_key(const core::PluginForm& form) {
    std::string result;
    result.reserve(form.origin_plugin.size() + 9);
    for (const unsigned char c : form.origin_plugin)
        result.push_back(static_cast<char>(c >= 'A' && c <= 'Z' ? c + 32 : c));
    result.push_back('|');
    result += std::to_string(form.local_form_id);
    return result;
}

std::string utf8_label(const char* value) {
    auto label = commonlib::bounded_label(value);
    while (!label.empty() && (static_cast<unsigned char>(label.back()) & 0x80u) != 0) {
        std::size_t start = label.size() - 1;
        while (start > 0 && (static_cast<unsigned char>(label[start]) & 0xC0u) == 0x80u) --start;
        const auto lead = static_cast<unsigned char>(label[start]);
        std::size_t length = 0;
        if ((lead & 0xE0u) == 0xC0u) length = 2;
        else if ((lead & 0xF0u) == 0xE0u) length = 3;
        else if ((lead & 0xF8u) == 0xF0u) length = 4;
        if (length != 0 && label.size() - start == length) break;
        label.resize(start);
    }
    while (!label.empty() && label.back() == ' ') label.pop_back();
    while (!label.empty() && label.front() == ' ') label.erase(label.begin());
    return label;
}

std::optional<core::PluginForm> decode_form(const RE::TESForm& form, const std::vector<core::LoadedPlugin>& plugins) {
    const auto* file = form.GetFile(0);
    if (file == nullptr) return std::nullopt;
    std::string plugin{file->GetFilename()};
    const auto local = core::plugin_local_form_id(form.GetFormID(), plugin, plugins);
    if (!local) return std::nullopt;
    core::PluginForm result{std::move(plugin), *local};
    if (!result.valid()) return std::nullopt;
    return result;
}

bool same_plugin_name(std::string_view left, std::string_view right) noexcept {
    return left.size() == right.size() && std::equal(left.begin(), left.end(), right.begin(), [](char a, char b) {
        const auto lower = [](char c) { return c >= 'A' && c <= 'Z' ? static_cast<char>(c - 'A' + 'a') : c; };
        return lower(a) == lower(b);
    });
}

// Non-ESL VR form lookup from the cached plugin manifest: resolves compileIndex << 24 | (local & 0x00FFFFFF).
RE::BGSLocation* lookup_vr_location(const core::PluginForm& form, const std::vector<core::LoadedPlugin>& plugins) {
    for (const auto& plugin : plugins) {
        if (plugin.light || !same_plugin_name(plugin.name, form.origin_plugin)) continue;
        if (plugin.compile_index >= 0xFEu) continue;
        const std::uint32_t runtime_id = (static_cast<std::uint32_t>(plugin.compile_index) << 24) |
                                         (form.local_form_id & 0x00FFFFFFu);
        return RE::TESForm::GetFormByID<RE::BGSLocation>(runtime_id);
    }
    return nullptr;
}

std::optional<core::PluginForm> named_parent(const RE::BGSLocation& location,
                                             const std::vector<core::LoadedPlugin>& plugins) {
    const RE::BGSLocation* current = location.parentLoc;
    for (int depth = 0; current != nullptr && current != &location && depth < 16; ++depth, current = current->parentLoc) {
        if (utf8_label(current->GetFullName()).empty()) continue;
        if (auto form = decode_form(*current, plugins)) return form;
        return std::nullopt;
    }
    return std::nullopt;
}

std::optional<core::CatalogMarkerType> special_marker_type(const RE::BGSLocationRefType* type) {
    if (type == nullptr) return std::nullopt;
    const std::string_view name{type->formEditorID.c_str()};
    if (name == "LocationCenterMarker") return core::CatalogMarkerType::location_center;
    if (name == "MapMarkerRefType") return core::CatalogMarkerType::map_marker;
    if (name == "WorkshopRefType") return core::CatalogMarkerType::workshop;
    if (name == "BossContainer") return core::CatalogMarkerType::boss_treasure;
    return std::nullopt;
}

std::optional<core::CatalogWorldspace> decode_worldspace(const RE::TESWorldSpace& space,
                                                         const std::vector<core::LoadedPlugin>& plugins) {
    auto ref = decode_form(space, plugins);
    if (!ref) return std::nullopt;
    core::CatalogWorldspace result;
    result.ref = std::move(*ref);
    if (const auto* editor = space.GetFormEditorID(); editor != nullptr && core::catalog_editor_id(editor))
        result.editor_id = editor;
    result.name = utf8_label(space.GetFullName());
    if (space.parentWorld != nullptr) result.parent = decode_form(*space.parentWorld, plugins);
    result.uses_parent_map = result.parent.has_value() &&
        space.GetParentWorld(RE::TESWorldSpace::PARENT_USE_FLAG::kMap) != nullptr;
    return result;
}

void note_discovered(std::optional<bool>& discovered, RE::TESObjectREFR* reference) {
    if (const auto marker = VrLocationCatalog::marker_discovered(reference))
        discovered = discovered.value_or(false) || *marker;
}

void append_marker(std::vector<core::CatalogMarker>& markers, core::CatalogMarkerType type, RE::TESObjectREFR* reference,
                   const std::vector<core::LoadedPlugin>& plugins) {
    if (reference == nullptr || markers.size() >= core::maximum_catalog_markers) return;
    auto ref = decode_form(*reference, plugins);
    if (!ref) return;
    if (std::ranges::any_of(markers, [&](const auto& held) { return held.type == type && held.ref.same_form(*ref); }))
        return;
    auto* cell = reference->GetParentCell();
    if (cell == nullptr) return;
    core::CatalogMarker marker;
    marker.type = type;
    marker.ref = std::move(*ref);
    marker.cell = decode_form(*cell, plugins);
    marker.interior = cell->IsInterior();
    if (!marker.interior) {
        if (cell->worldSpace == nullptr) return;
        marker.worldspace = decode_worldspace(*cell->worldSpace, plugins);
        if (!marker.worldspace) return;
    }
    const auto position = reference->GetPosition();
    marker.position = {position.x, position.y, position.z};
    marker.disabled = reference->IsDisabled();
    if (!marker.valid()) return;
    markers.push_back(std::move(marker));
}

}  // namespace

void VrLocationCatalog::check_mappings() {
    const REL::Offset2ID mappings{};
    // Verified VR Address Library v1.14.0 IDs:
    // 711558 TESDataHandler, 422985/691815/1573164 TESForm map/lock, 1376557 TESForm::GetFile,
    // 548587/578487 UI & menu map lock, 303410 PlayerCharacter, 1135470 TESObjectREFR::GetCurrentLocation,
    // 1204430/507142 BSFixedString, 226372 TESFullName sparse map, 967277 BSPointerHandleManagerInterface::GetSmartPointer.
    constexpr std::array<std::uint64_t, 13> ids{
        711558u, 422985u, 691815u, 1573164u, 1376557u, 548587u, 578487u, 303410u, 1135470u,
        1204430u, 507142u, 226372u, 967277u};
    const bool ok = std::ranges::all_of(ids, [&](std::uint64_t id) {
        return std::ranges::any_of(mappings, [id](const auto& entry) { return entry.id == id && entry.offset != 0; });
    });
    mapped_.store(ok, std::memory_order_release);
    core::vr_native_context::location_catalog.store(ok, std::memory_order_release);
    if (!ok) spdlog::warn("SYNTHVR location catalog unavailable: the VR address data lacks one of its IDs");
}

std::optional<bool> VrLocationCatalog::marker_discovered(RE::TESObjectREFR* reference) {
    const auto* extra = reference && reference->extraList ? reference->extraList->GetByType<RE::ExtraMapMarker>() : nullptr;
    const auto* data = extra ? extra->mapMarkerData : nullptr;
    if (data == nullptr) return std::nullopt;
    constexpr std::uint32_t can_travel_to = 0x02u;
    return (data->flags & can_travel_to) != 0u;
}

std::vector<core::PluginForm> VrLocationCatalog::list() {
    std::vector<core::PluginForm> result;
    if (!mapped()) return result;
    auto& state = catalog_state();
    state.plugins = commonlib::loaded_plugins();
    state.forms.clear();
    auto* handler = RE::TESDataHandler::GetSingleton();
    if (handler == nullptr || state.plugins.empty()) return result;
    for (auto* location : handler->GetFormArray<RE::BGSLocation>()) {
        if (location == nullptr || location->IsCreated() || location->IsDeleted() ||
            utf8_label(location->GetFullName()).empty())
            continue;
        auto form = decode_form(*location, state.plugins);
        if (!form) continue;
        state.forms.emplace(form_key(*form), location);
        result.push_back(std::move(*form));
    }
    return result;
}

std::optional<core::CatalogLocation> VrLocationCatalog::read(const core::PluginForm& form) {
    if (!mapped()) return std::nullopt;
    auto& state = catalog_state();
    if (state.plugins.empty()) state.plugins = commonlib::loaded_plugins();
    RE::BGSLocation* location = nullptr;
    if (const auto found = state.forms.find(form_key(form)); found != state.forms.end()) location = found->second;
    if (location == nullptr) location = lookup_vr_location(form, state.plugins);
    if (location == nullptr || location->IsCreated()) return std::nullopt;
    const auto decoded = decode_form(*location, state.plugins);
    if (!decoded || !decoded->same_form(form)) return std::nullopt;

    core::CatalogLocation result;
    result.ref = *decoded;
    result.name = utf8_label(location->GetFullName());
    if (result.name.empty()) return std::nullopt;
    if (const auto* editor = location->GetFormEditorID(); editor != nullptr && core::catalog_editor_id(editor))
        result.editor_id = editor;
    result.parent = named_parent(*location, state.plugins);
    location->ForEachKeyword([&](RE::BGSKeyword* keyword) {
        if (result.keywords.size() >= core::maximum_catalog_keywords) return RE::BSContainer::ForEachResult::kStop;
        if (keyword != nullptr) {
            std::string name{keyword->formEditorID.c_str()};
            const auto letter = !name.empty() && ((name.front() >= 'A' && name.front() <= 'Z') ||
                                                  (name.front() >= 'a' && name.front() <= 'z'));
            if (letter && core::catalog_editor_id(name) && std::ranges::find(result.keywords, name) == result.keywords.end())
                result.keywords.push_back(std::move(name));
        }
        return RE::BSContainer::ForEachResult::kContinue;
    });
    result.cleared = location->cleared;
    for (const auto& special : location->specialRefs) {
        const auto type = special_marker_type(special.type);
        if (!type) continue;
        auto* reference = RE::TESForm::GetFormByID<RE::TESObjectREFR>(special.refData.refID);
        if (*type == core::CatalogMarkerType::map_marker) note_discovered(result.discovered, reference);
        append_marker(result.markers, *type, reference, state.plugins);
    }
    if (const auto world = location->worldLocMarker.get()) {
        note_discovered(result.discovered, world.get());
        append_marker(result.markers, core::CatalogMarkerType::world_marker, world.get(), state.plugins);
    }
    if (!result.valid()) return std::nullopt;
    return result;
}

void VrLocationCatalog::reset() noexcept {
    markers_.clear();
    cleared_.clear();
    pending_.clear();
    settled_ = false;
    have_baseline_ = false;
    next_read_ = {};
}

std::optional<bool> VrLocationCatalog::marker_state(std::uint32_t reference) {
    return marker_discovered(RE::TESForm::GetFormByID<RE::TESObjectREFR>(reference));
}

void VrLocationCatalog::take_baseline() {
    auto* handler = RE::TESDataHandler::GetSingleton();
    if (!handler) return;
    std::map<std::uint32_t, std::uint32_t> owners;
    std::vector<std::pair<std::uint32_t, std::uint32_t>> world_markers;
    for (auto* location : handler->GetFormArray<RE::BGSLocation>()) {
        const auto* name = location ? location->GetFullName() : nullptr;
        if (!name || *name == '\0' || location->IsCreated() || location->IsDeleted()) continue;
        if (location->cleared) cleared_.insert(location->GetFormID());
        for (const auto& special : location->specialRefs)
            if (special.type && std::string_view{special.type->formEditorID.c_str()} == "MapMarkerRefType")
                owners.emplace(special.refData.refID, location->GetFormID());
        if (const auto world = location->worldLocMarker.get())
            world_markers.emplace_back(world->GetFormID(), location->GetFormID());
    }
    for (const auto& [marker, location] : world_markers) owners.emplace(marker, location);
    for (const auto& [marker, location] : owners) {
        const auto discovered = marker_state(marker);
        if (!discovered.value_or(false)) markers_.emplace(marker, Marker{location, discovered.has_value()});
    }
    spdlog::info("SYNTHVR location catalog: {} map markers ({} undiscovered), {} cleared baseline",
                 owners.size(), markers_.size(), cleared_.size());
}

void VrLocationCatalog::read_diff(Clock::time_point now, bool discovery_granted, bool cleared_granted) {
    if (discovery_granted) {
        std::vector<std::uint32_t> found;
        for (auto entry = markers_.begin(); entry != markers_.end();) {
            const auto discovered = marker_state(entry->first);
            if (!discovered.value_or(false)) {
                entry->second.known = entry->second.known || discovered.has_value();
                ++entry;
                continue;
            }
            if (entry->second.known && !std::ranges::contains(found, entry->second.location))
                found.push_back(entry->second.location);
            entry = markers_.erase(entry);
        }
        if (found.size() <= core::world_event_capacity) {
            for (const auto id : found) {
                const auto* location = RE::TESForm::GetFormByID<RE::BGSLocation>(id);
                if (!location || pending_.size() >= core::world_event_capacity) continue;
                std::erase_if(markers_, [&](const auto& entry) { return entry.second.location == id; });
                core::WorldEvent event;
                event.kind = core::WorldEventKind::location_discovered;
                event.object = core::WorldForm{id, commonlib::origin_plugin(*location),
                                               core::bound_reading_title(location->GetFullName())};
                event.observed_at = now;
                event.serial = 1;
                if (!event.valid()) continue;
                event.serial = 0;
                pending_.push_back(std::move(event));
            }
        }
    }

    if (cleared_granted) {
        auto* handler = RE::TESDataHandler::GetSingleton();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!handler || !player) return;
        std::vector<const RE::BGSLocation*> newly_cleared;
        for (auto* location : handler->GetFormArray<RE::BGSLocation>()) {
            const auto* name = location ? location->GetFullName() : nullptr;
            if (!name || *name == '\0' || location->IsCreated() || location->IsDeleted() || !location->cleared) continue;
            if (!cleared_.insert(location->GetFormID()).second) continue;
            newly_cleared.push_back(location);
        }
        if (newly_cleared.size() <= core::world_event_capacity) {
            for (const auto* location : newly_cleared) {
                if (pending_.size() >= core::world_event_capacity) break;
                bool here = false;
                const auto* current = player->GetCurrentLocation();
                for (int depth = 0; current && depth < 16 && !here; ++depth, current = current->parentLoc)
                    here = current == location;
                if (!here) continue;
                core::WorldEvent event;
                event.kind = core::WorldEventKind::location_cleared;
                event.object = core::WorldForm{location->GetFormID(), commonlib::origin_plugin(*location),
                                               core::bound_reading_title(commonlib::bounded_label(location->GetFullName()))};
                event.observed_at = now;
                event.serial = 1;
                if (!event.valid()) continue;
                event.serial = 0;
                pending_.push_back(std::move(event));
            }
        }
    }
}

void VrLocationCatalog::poll_events(Clock::time_point now, std::vector<core::WorldEvent>& out,
                                    bool discovery_granted, bool cleared_granted) {
    if (!mapped() || (!discovery_granted && !cleared_granted)) return;
    auto* ui = RE::UI::GetSingleton();
    if (!ui) return;
    if (!settled_ || ui->GetMenuOpen(RE::BSFixedString{"LoadingMenu"})) {
        markers_.clear();
        cleared_.clear();
        pending_.clear();
        settled_ = true;
        have_baseline_ = false;
        next_read_ = now + settle;
    }
    if (now >= next_read_) {
        next_read_ = now + interval;
        if (!have_baseline_) {
            take_baseline();
            have_baseline_ = true;
        } else {
            read_diff(now, discovery_granted, cleared_granted);
        }
    }
    while (!pending_.empty() && out.size() < core::world_event_capacity) {
        out.push_back(std::move(pending_.front()));
        pending_.pop_front();
    }
}

}  // namespace synth::adapters
