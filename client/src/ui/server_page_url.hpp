// Engine-free allowlist for the Flat in-game server page (flat_server_page.cpp + browser.js).
// Shared between the Flat PrismaUI host and native unit tests.

#pragma once

#include "features/plugins/PluginSettingsClient.h"

#include <regex>
#include <string>
#include <string_view>

namespace synth::ui {

// True when url is a checked http/https address under the configured server's /ui/ path naming either one of
// the fixed dashboard pages (excluding configuration?tab=serverplugins, which Flat replaces with the native
// Plugins window) or an allowlisted plugin web page (plugin/<id>/web/... or extensions/<id>/web/... with
// ?synth_embed=1).
[[nodiscard]] inline bool is_frameable_server_page_url(std::string_view url) {
    if (url.empty() || url.size() > 4096) return false;
    static const std::regex address(
        R"(^https?://([A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*|\[[A-Fa-f0-9:]+\])(:([0-9]{1,5}))?((/[A-Za-z0-9_.-]+)*)/ui/(.*)$)");
    static const std::regex page(
        R"(^(|\?section=roleplay&tab=backgroundlife(&bgl_tab=history)?|)"
        R"(\?section=roleplay&tab=diaries#narrator(/[A-Za-z0-9][A-Za-z0-9._:-]{0,127}){0,2}|)"
        R"(configuration\?tab=(narration|prompts|settings|npc)|)"
        R"(configuration\?tab=settings&settings_tab=global-connectors|)"
        R"(configuration\?tab=player(#player-character|&ingame=1(&diary=1)?(&playthrough=[A-Za-z0-9][A-Za-z0-9._:-]{0,127})?)|)"
        R"(configuration\?tab=profiles(&profile=[1-9][0-9]{0,19})?|)"
        R"(configuration\?tab=npc&actor=(0x[0-9A-F]{8}|local-[0-9a-f]{6})&playthrough=[A-Za-z0-9][A-Za-z0-9._:-]{0,127}&)"
        R"((runtime=[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|plugin=(%[0-9A-F]{2}){0,512}))$)");
    const std::string owned{url};
    std::smatch match;
    if (!std::regex_match(owned, match, address)) return false;
    if (match[4].matched) {
        const auto port = std::stoul(match[4].str());
        if (port == 0 || port > 65535) return false;
    }
    const auto base_path = match[5].str() + "/";
    if (base_path.find("/./") != std::string::npos || base_path.find("/../") != std::string::npos) return false;

    const std::string suffix = match[7].str();
    if (std::regex_match(suffix, page)) return true;

    // Plugin web page opened from the in-game Plugins window:
    //   plugin/<id>/web/<plain-segments>?synth_embed=1  (or extensions/<id>/web/...)
    constexpr std::string_view embed_query = "?synth_embed=1";
    if (suffix.size() > embed_query.size() && suffix.ends_with(embed_query)) {
        const std::string_view page_path{suffix.data(), suffix.size() - embed_query.size()};
        return PluginSettingsClient::is_safe_plugin_web_page_path(page_path);
    }
    return false;
}

}  // namespace synth::ui
