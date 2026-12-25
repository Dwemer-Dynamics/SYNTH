// Typed HTTP client for the locked /api/v1/extensions endpoints (PLG-B).
// Engine-free and shared by both Flat (SYNTH.dll) and VR (SYNTHVR.dll): zero PrismaUI or game headers.
// Every request carries X-Synth-Request: plugins and Origin: <server-origin>. Settings PATCH requests set
// secret_body = true so request and response bodies are never written to diagnostics or logs.

#pragma once

#include "net/http.hpp"
#include "protocol/json.hpp"

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>

namespace synth {

struct PluginApiResponse final {
    client::TransportFailure transport_failure{client::TransportFailure::none};
    int status{0};
    std::optional<json::Value> body;
    bool invalid_argument{false};
    bool secret_body{false};

    [[nodiscard]] bool delivered() const noexcept {
        return !invalid_argument && transport_failure == client::TransportFailure::none;
    }
    [[nodiscard]] bool ok() const noexcept {
        return delivered() && status == 200 && body.has_value() && body->is_object();
    }
};

class PluginSettingsClient final {
public:
    static constexpr std::size_t kMaxPluginIdBytes = 64;
    static constexpr std::size_t kMaxSettingKeyBytes = 64;
    static constexpr std::size_t kMaxSummaryBytes = 256U * 1024U;
    static constexpr std::size_t kMaxFormBytes = 256U * 1024U;
    static constexpr std::size_t kMaxSyncBytes = 512U * 1024U;
    static constexpr std::size_t kMaxPatchBodyBytes = 64U * 1024U;
    static constexpr std::uint32_t kDefaultTimeoutMs = 10'000U;
    static constexpr std::string_view kRequestMarker = "plugins";

    // Strict plugin id: ^[a-z][a-z0-9]*(-[a-z0-9]+)*$, 1..64 bytes.
    [[nodiscard]] static bool is_valid_plugin_id(std::string_view id) noexcept;

    // Strict setting key: ^[a-z][a-z0-9_]{0,63}$.
    [[nodiscard]] static bool is_valid_setting_key(std::string_view key) noexcept;

    // Converts a validated plugin id to snake_case by replacing '-' with '_'.
    [[nodiscard]] static std::string plugin_id_to_snake(std::string_view id);

    // Lowercases ASCII A-Z (used for Papyrus/external case-folding).
    [[nodiscard]] static std::string ascii_lower(std::string_view text);

    // True when path is a safe plugin web page path under plugin/<id>/web/... or extensions/<id>/web/...
    // with plain segments (no dot-segments, no traversal, no query/fragment). When expected_plugin_id is
    // non-empty, the embedded <id> must match it exactly.
    [[nodiscard]] static bool is_safe_plugin_web_page_path(
        std::string_view path, std::string_view expected_plugin_id = {}) noexcept;

    // Builds <base_url>/api/v1/extensions/<id>/image from a validated http/https base URL and plugin id.
    [[nodiscard]] static std::string build_plugin_image_url(
        std::string_view base_url, std::string_view plugin_id);

    // GET /api/v1/extensions?fields=summary
    [[nodiscard]] static PluginApiResponse get_summaries(
        client::IHttpTransport& transport, const client::Cancelled& cancelled = {});

    // GET /api/v1/extensions?fields=sync
    [[nodiscard]] static PluginApiResponse get_sync_snapshot(
        client::IHttpTransport& transport, const client::Cancelled& cancelled = {});

    // GET /api/v1/extensions/{id}/settings?for=game
    [[nodiscard]] static PluginApiResponse get_settings(
        client::IHttpTransport& transport, std::string_view plugin_id,
        const client::Cancelled& cancelled = {});

    // PATCH /api/v1/extensions/{id}/settings?for=game (secret_body = true, body <= 64 KiB JSON object).
    [[nodiscard]] static PluginApiResponse patch_settings(
        client::IHttpTransport& transport, std::string_view plugin_id,
        const json::Value& patch_object, const client::Cancelled& cancelled = {});

    // POST /api/v1/extensions/{id}/enable or /disable (body "{}").
    [[nodiscard]] static PluginApiResponse set_enabled(
        client::IHttpTransport& transport, std::string_view plugin_id, bool enabled,
        const client::Cancelled& cancelled = {});

    // POST /api/v1/extensions/scan (body "{}").
    [[nodiscard]] static PluginApiResponse scan(
        client::IHttpTransport& transport, const client::Cancelled& cancelled = {});
};

}  // namespace synth
