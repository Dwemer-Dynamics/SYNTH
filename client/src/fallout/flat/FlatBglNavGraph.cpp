// Flat Fallout 4 adapter for starting the off-thread Background Life navmesh graph builder.
// Strictly excluded from SYNTHVR (SYNTH_WITH_F4SEVR). See FlatBglNavGraph.h.

#if !defined(SYNTH_WITH_F4SEVR)

#include <Windows.h>
#include <ShlObj.h>

#include "fallout/flat/FlatBglNavGraph.h"

#include "features/bgl/BglMapTileService.h"
#include "features/bgl/BglNavGraph.h"

#include <RE/T/TESDataHandler.h>
#include <RE/T/TESFile.h>
#include <REX/REX/LOG.h>

#include <cstddef>
#include <filesystem>
#include <optional>
#include <string>
#include <vector>

namespace synth::adapters::commonlib {

namespace {

[[nodiscard]] std::optional<std::filesystem::path> f4se_nav_cache_path() {
    wchar_t documents[MAX_PATH]{};
    if (FAILED(SHGetFolderPathW(nullptr, CSIDL_PERSONAL, nullptr, SHGFP_TYPE_CURRENT, documents))) {
        return std::nullopt;
    }
    return std::filesystem::path{documents} / "My Games" / "Fallout4" / "F4SE"
        / std::string{features::bgl::BglNavGraph::kCacheFileName};
}

}  // namespace

void start_bgl_nav_graph() noexcept {
    try {
        auto* handler = RE::TESDataHandler::GetSingleton();
        if (handler == nullptr) {
            REX::WARN("SYNTH bgl_nav_graph_unavailable reason=no_data_handler");
            return;
        }
        std::vector<std::string> names;
        std::size_t dropped_empty = 0;
        for (const auto* file : handler->files) {
            if (file == nullptr || !file->IsActive()) {
                continue;
            }
            const auto filename = file->GetFilename();
            if (filename.empty()) {
                ++dropped_empty;
                continue;
            }
            names.emplace_back(filename);
        }
        if (dropped_empty > 0U) {
            REX::WARN("SYNTH bgl_nav_graph_plugins_dropped reason=empty_filename count={}", dropped_empty);
        }
        if (names.empty()) {
            REX::WARN("SYNTH bgl_nav_graph_unavailable reason=no_loaded_plugins");
            return;
        }
        auto data_dir = features::bgl::default_data_directory();
        auto cache_file = f4se_nav_cache_path();
        features::bgl::BglNavGraph::instance().start(
            std::move(names),
            std::move(data_dir),
            std::move(cache_file),
            [](std::string_view message) {
                REX::INFO("SYNTH {}", message);
            });
    } catch (const std::exception& error) {
        REX::WARN("SYNTH bgl_nav_graph_start_failed error={}", error.what());
    } catch (...) {
        REX::WARN("SYNTH bgl_nav_graph_start_failed error=unknown");
    }
}

}  // namespace synth::adapters::commonlib

#endif
