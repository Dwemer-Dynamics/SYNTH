#pragma once

// Flat-only reader of the location catalog (docs/design/LOCATION-CATALOG.md): the named BGSLocation records the game has
// loaded and, for each, what the `location_catalog` event carries. Game thread only; it reads the declared members of
// the pinned CommonLibF4 headers plus the one map marker flag below. VR never includes this file and never advertises
// the export.
//
// Sources, as the pinned headers expose them:
// - identity, name, editor ID (when the runtime keeps one), parentLoc, keywords (BGSKeywordForm), and `cleared`;
// - markers from `specialRefs` whose BGSLocationRefType editor ID is LocationCenterMarker, MapMarkerRefType,
//   WorkshopRefType or BossContainer, and from `worldLocMarker`; each needs a reference in memory with a parent cell;
// - `discovered` from the "can travel to" flag of the location's map marker, at the private MapMarkerData offset the
//   fast travel action already reads (commonlib_actions.hpp).
// Not read: entrance markers (no reference type the headers name), and the horse marker (Skyrim's; no catalog marker type).
// The catalog sends no value it cannot read.

#include "fallout/commonlib_capture.hpp"
#include "core/location_catalog.hpp"
#include "features/bgl/BglMapTileService.h"

#include <RE/Fallout.h>

#include <algorithm>
#include <cmath>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <unordered_map>
#include <vector>

namespace synth::adapters::commonlib {

class FlatLocationCatalog final {
public:
    // Game thread: every named, plugin-local location in load order. Refreshes the plugin manifest the reads decode with.
    [[nodiscard]] static std::vector<core::PluginForm> list() {
        auto& state = instance();
        state.plugins = loaded_plugins();
        state.forms.clear();
        // Kick off background terrain map tile extraction & server upload once per process off the game thread.
        features::bgl::BglMapTileService::instance().start_auto_background();
        std::vector<core::PluginForm> result;
        auto* handler = RE::TESDataHandler::GetSingleton();
        if (handler == nullptr || state.plugins.empty()) return result;
        for (auto* location : handler->GetFormArray<RE::BGSLocation>()) {
            if (location == nullptr || location->IsCreated() || location->IsDeleted() || utf8_label(location->GetFullName()).empty())
                continue;
            auto form = decode(*location, state.plugins);
            if (!form) continue;
            state.forms.emplace(key(*form), location);
            result.push_back(std::move(*form));
        }
        return result;
    }

    // Game thread: one location as the catalog sends it, or empty when it is gone, unnamed or unreadable.
    [[nodiscard]] static std::optional<core::CatalogLocation> read(const core::PluginForm& form) {
        auto& state = instance();
        if (state.plugins.empty()) state.plugins = loaded_plugins();
        RE::BGSLocation* location = nullptr;
        if (const auto found = state.forms.find(key(form)); found != state.forms.end()) location = found->second;
        if (location == nullptr) {
            auto* handler = RE::TESDataHandler::GetSingleton();
            if (handler != nullptr) location = handler->LookupForm<RE::BGSLocation>(form.local_form_id, form.origin_plugin);
        }
        if (location == nullptr || location->IsCreated()) return std::nullopt;
        const auto decoded = decode(*location, state.plugins);
        if (!decoded || !decoded->same_form(form)) return std::nullopt;

        core::CatalogLocation result;
        result.ref = *decoded;
        result.name = utf8_label(location->GetFullName());
        if (result.name.empty()) return std::nullopt;
        if (const auto* editor = location->GetFormEditorID(); editor != nullptr && core::catalog_editor_id(editor)) result.editor_id = editor;
        result.parent = named_parent(*location, state.plugins);
        location->ForEachKeyword([&](RE::BGSKeyword* keyword) {
            if (result.keywords.size() >= core::maximum_catalog_keywords) return RE::BSContainer::ForEachResult::kStop;
            if (keyword != nullptr) {
                std::string name{keyword->formEditorID.c_str()};
                const auto letter = !name.empty() && ((name.front() >= 'A' && name.front() <= 'Z') || (name.front() >= 'a' && name.front() <= 'z'));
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

    // The save's discovery of one map marker, unset when the reference carries no map marker data. MapMarkerData keeps its
    // flags private at +0x10 (CommonLibF4 asserts the 0x18-byte layout); bit 1 is "can travel to", which the game sets when
    // the marker is discovered.
    [[nodiscard]] static std::optional<bool> marker_discovered(RE::TESObjectREFR* reference) {
        const auto* extra = reference && reference->extraList ? reference->extraList->GetByType<RE::ExtraMapMarker>() : nullptr;
        const auto* data = extra ? extra->mapMarkerData : nullptr;
        if (data == nullptr) return std::nullopt;
        constexpr std::uint8_t can_travel_to = 0x02;
        return (reinterpret_cast<const std::uint8_t*>(data)[0x10] & can_travel_to) != 0;
    }

private:
    struct State final {
        std::vector<core::LoadedPlugin> plugins;
        std::unordered_map<std::string, RE::BGSLocation*> forms;
    };

    [[nodiscard]] static State& instance() {
        static State state;
        return state;
    }

    [[nodiscard]] static std::string key(const core::PluginForm& form) {
        std::string result;
        result.reserve(form.origin_plugin.size() + 9);
        for (const unsigned char c : form.origin_plugin) result.push_back(static_cast<char>(c >= 'A' && c <= 'Z' ? c + 32 : c));
        result.push_back('|');
        result += std::to_string(form.local_form_id);
        return result;
    }

    // A label the server accepts: no control characters, at most 255 bytes, never cut inside a UTF-8 sequence.
    [[nodiscard]] static std::string utf8_label(const char* value) {
        auto label = bounded_label(value);
        while (!label.empty() && (static_cast<unsigned char>(label.back()) & 0x80U) != 0) {
            // Drop a trailing sequence that bounded_label cut short.
            std::size_t start = label.size() - 1;
            while (start > 0 && (static_cast<unsigned char>(label[start]) & 0xC0U) == 0x80U) --start;
            const auto lead = static_cast<unsigned char>(label[start]);
            std::size_t length = 0;
            if ((lead & 0xE0U) == 0xC0U) length = 2;
            else if ((lead & 0xF0U) == 0xE0U) length = 3;
            else if ((lead & 0xF8U) == 0xF0U) length = 4;
            if (length != 0 && label.size() - start == length) break;
            label.resize(start);
        }
        while (!label.empty() && label.back() == ' ') label.pop_back();
        while (!label.empty() && label.front() == ' ') label.erase(label.begin());
        return label;
    }

    [[nodiscard]] static std::optional<core::PluginForm> decode(const RE::TESForm& form, const std::vector<core::LoadedPlugin>& plugins) {
        const auto* file = form.GetFile(0);
        if (file == nullptr) return std::nullopt;
        std::string plugin{file->GetFilename()};
        const auto local = core::plugin_local_form_id(form.GetFormID(), plugin, plugins);
        if (!local) return std::nullopt;
        core::PluginForm result{std::move(plugin), *local};
        if (!result.valid()) return std::nullopt;
        return result;
    }

    // The nearest ancestor with a name and a plugin-local identity; unnamed links are skipped, the walk is bounded.
    [[nodiscard]] static std::optional<core::PluginForm> named_parent(const RE::BGSLocation& location,
                                                                     const std::vector<core::LoadedPlugin>& plugins) {
        const RE::BGSLocation* current = location.parentLoc;
        for (int depth = 0; current != nullptr && current != &location && depth < 16; ++depth, current = current->parentLoc) {
            if (utf8_label(current->GetFullName()).empty()) continue;
            if (auto form = decode(*current, plugins)) return form;
            return std::nullopt; // A named but undecodable parent (runtime-created) ends the walk: no guessed parent.
        }
        return std::nullopt;
    }

    [[nodiscard]] static std::optional<core::CatalogMarkerType> special_marker_type(const RE::BGSLocationRefType* type) {
        if (type == nullptr) return std::nullopt;
        const std::string_view name{type->formEditorID.c_str()};
        if (name == "LocationCenterMarker") return core::CatalogMarkerType::location_center;
        if (name == "MapMarkerRefType") return core::CatalogMarkerType::map_marker;
        if (name == "WorkshopRefType") return core::CatalogMarkerType::workshop;
        if (name == "BossContainer") return core::CatalogMarkerType::boss_treasure;
        return std::nullopt;
    }

    [[nodiscard]] static std::optional<core::CatalogWorldspace> worldspace(const RE::TESWorldSpace& space,
                                                                          const std::vector<core::LoadedPlugin>& plugins) {
        auto ref = decode(space, plugins);
        if (!ref) return std::nullopt;
        core::CatalogWorldspace result;
        result.ref = std::move(*ref);
        if (const auto* editor = space.GetFormEditorID(); editor != nullptr && core::catalog_editor_id(editor)) {
            result.editor_id = editor;
            if (const auto lod = features::bgl::read_world_lod_cached(result.editor_id)) {
                result.lod = core::CatalogWorldLod{lod->x0, lod->y0, lod->stride, lod->min_level, lod->max_level};
            }
        }
        result.name = utf8_label(space.GetFullName());
        if (space.parentWorld != nullptr) result.parent = decode(*space.parentWorld, plugins);
        result.uses_parent_map = result.parent.has_value() &&
            space.GetParentWorld(RE::TESWorldSpace::PARENT_USE_FLAG::kMap) != nullptr;
        return result;
    }

    // The save's discovery of a map marker: true once any of the location's map markers can be travelled to, false when
    // every one read cannot, unset when no marker carries map marker data.
    static void note_discovered(std::optional<bool>& discovered, RE::TESObjectREFR* reference) {
        if (const auto marker = marker_discovered(reference)) discovered = discovered.value_or(false) || *marker;
    }

    static void append_marker(std::vector<core::CatalogMarker>& markers, core::CatalogMarkerType type, RE::TESObjectREFR* reference,
                              const std::vector<core::LoadedPlugin>& plugins) {
        if (reference == nullptr || markers.size() >= core::maximum_catalog_markers) return;
        auto ref = decode(*reference, plugins);
        if (!ref) return; // A runtime (FF) reference cannot be found again in another session.
        if (std::ranges::any_of(markers, [&](const auto& held) { return held.type == type && held.ref.same_form(*ref); })) return;
        auto* cell = reference->GetParentCell();
        if (cell == nullptr) return;
        core::CatalogMarker marker;
        marker.type = type;
        marker.ref = std::move(*ref);
        marker.cell = decode(*cell, plugins);
        marker.interior = cell->IsInterior();
        if (!marker.interior) {
            if (cell->worldSpace == nullptr) return;
            marker.worldspace = worldspace(*cell->worldSpace, plugins);
            if (!marker.worldspace) return;
        }
        const auto position = reference->GetPosition();
        marker.position = {position.x, position.y, position.z};
        marker.disabled = reference->IsDisabled();
        if (!marker.valid()) return;
        markers.push_back(std::move(marker));
    }
};

}  // namespace synth::adapters::commonlib
