// Typed HTTP client for /api/v1/extensions endpoints; see PluginSettingsClient.h.

#include "features/plugins/PluginSettingsClient.h"

#include <utility>

namespace synth {

namespace {

[[nodiscard]] bool is_lower_alnum(char c) noexcept {
    return (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9');
}

[[nodiscard]] bool is_segment_start(char c) noexcept {
    return (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') ||
           (c >= '0' && c <= '9') || c == '_' || c == '-';
}

[[nodiscard]] bool is_segment_char(char c) noexcept {
    return is_segment_start(c) || c == '.';
}

[[nodiscard]] PluginApiResponse execute(
    client::IHttpTransport& transport,
    const client::HttpRequest& request,
    const client::Cancelled& cancelled) {
    PluginApiResponse out;
    out.secret_body = request.secret_body;
    const auto result = transport.send(request, cancelled);
    out.transport_failure = result.failure;
    out.status = result.response.status;
    if (!result.delivered()) {
        return out;
    }
    if (result.response.body.size() > request.maximum_response_bytes) {
        out.transport_failure = client::TransportFailure::response_too_large;
        return out;
    }
    if (!result.response.body.empty()) {
        try {
            json::Limits limits;
            limits.maximum_bytes = request.maximum_response_bytes;
            limits.maximum_depth = 32;
            auto parsed = json::parse(result.response.body, limits);
            if (parsed.is_object()) {
                out.body = std::move(parsed);
            }
        } catch (...) {
            // Malformed or oversized JSON leaves out.body empty.
        }
    }
    return out;
}

}  // namespace

bool PluginSettingsClient::is_valid_plugin_id(std::string_view id) noexcept {
    if (id.empty() || id.size() > kMaxPluginIdBytes) return false;
    if (id.front() < 'a' || id.front() > 'z') return false;
    bool prev_hyphen = false;
    for (std::size_t i = 1; i < id.size(); ++i) {
        const char c = id[i];
        if (c == '-') {
            if (prev_hyphen) return false;
            prev_hyphen = true;
        } else if (is_lower_alnum(c)) {
            prev_hyphen = false;
        } else {
            return false;
        }
    }
    return !prev_hyphen;
}

bool PluginSettingsClient::is_valid_setting_key(std::string_view key) noexcept {
    if (key.empty() || key.size() > kMaxSettingKeyBytes) return false;
    if (key.front() < 'a' || key.front() > 'z') return false;
    for (std::size_t i = 1; i < key.size(); ++i) {
        const char c = key[i];
        if (!is_lower_alnum(c) && c != '_') return false;
    }
    return true;
}

std::string PluginSettingsClient::plugin_id_to_snake(std::string_view id) {
    std::string snake{id};
    for (char& c : snake) {
        if (c == '-') c = '_';
    }
    return snake;
}

std::string PluginSettingsClient::ascii_lower(std::string_view text) {
    std::string out{text};
    for (char& c : out) {
        if (c >= 'A' && c <= 'Z') c = static_cast<char>(c - 'A' + 'a');
    }
    return out;
}

bool PluginSettingsClient::is_safe_plugin_web_page_path(
    std::string_view path, std::string_view expected_plugin_id) noexcept {
    if (path.empty() || path.size() > 512) return false;
    std::string_view rest = path;
    if (rest.starts_with("plugin/")) {
        rest.remove_prefix(7);
    } else if (rest.starts_with("extensions/")) {
        rest.remove_prefix(11);
    } else {
        return false;
    }
    const auto slash = rest.find('/');
    if (slash == std::string_view::npos) return false;
    const auto id = rest.substr(0, slash);
    if (!is_valid_plugin_id(id)) return false;
    if (!expected_plugin_id.empty() && id != expected_plugin_id) return false;
    rest.remove_prefix(slash + 1);
    if (!rest.starts_with("web/")) return false;
    rest.remove_prefix(4);
    if (rest.empty()) return true;
    while (!rest.empty()) {
        const auto next = rest.find('/');
        const auto seg = rest.substr(0, next);
        if (seg.empty() || !is_segment_start(seg.front())) return false;
        for (std::size_t i = 1; i < seg.size(); ++i) {
            if (!is_segment_char(seg[i])) return false;
        }
        if (seg == "." || seg == "..") return false;
        if (next == std::string_view::npos) break;
        rest.remove_prefix(next + 1);
        if (rest.empty()) return false;
    }
    return true;
}

std::string PluginSettingsClient::build_plugin_image_url(
    std::string_view base_url, std::string_view plugin_id) {
    if (!is_valid_plugin_id(plugin_id)) return {};
    if (client::server_origin_from_base_url(base_url).empty()) return {};
    std::string base{base_url};
    while (!base.empty() && base.back() == '/') base.pop_back();
    if (base.empty()) return {};
    return base + "/api/v1/extensions/" + std::string{plugin_id} + "/image";
}

PluginApiResponse PluginSettingsClient::get_summaries(
    client::IHttpTransport& transport, const client::Cancelled& cancelled) {
    client::HttpRequest request;
    request.method = client::HttpMethod::get;
    request.target = "/api/v1/extensions?fields=summary";
    request.accept = "application/json";
    request.timeout_ms = kDefaultTimeoutMs;
    request.maximum_response_bytes = kMaxSummaryBytes;
    request.request_marker = std::string{kRequestMarker};
    request.send_server_origin = true;
    return execute(transport, request, cancelled);
}

PluginApiResponse PluginSettingsClient::get_sync_snapshot(
    client::IHttpTransport& transport, const client::Cancelled& cancelled) {
    client::HttpRequest request;
    request.method = client::HttpMethod::get;
    request.target = "/api/v1/extensions?fields=sync";
    request.accept = "application/json";
    request.timeout_ms = kDefaultTimeoutMs;
    request.maximum_response_bytes = kMaxSyncBytes;
    request.request_marker = std::string{kRequestMarker};
    request.send_server_origin = true;
    return execute(transport, request, cancelled);
}

PluginApiResponse PluginSettingsClient::get_settings(
    client::IHttpTransport& transport, std::string_view plugin_id,
    const client::Cancelled& cancelled) {
    if (!is_valid_plugin_id(plugin_id)) {
        PluginApiResponse bad;
        bad.invalid_argument = true;
        return bad;
    }
    client::HttpRequest request;
    request.method = client::HttpMethod::get;
    request.target = "/api/v1/extensions/" + std::string{plugin_id} + "/settings?for=game";
    request.accept = "application/json";
    request.timeout_ms = kDefaultTimeoutMs;
    request.maximum_response_bytes = kMaxFormBytes;
    request.request_marker = std::string{kRequestMarker};
    request.send_server_origin = true;
    return execute(transport, request, cancelled);
}

PluginApiResponse PluginSettingsClient::patch_settings(
    client::IHttpTransport& transport, std::string_view plugin_id,
    const json::Value& patch_object, const client::Cancelled& cancelled) {
    if (!is_valid_plugin_id(plugin_id) || !patch_object.is_object()) {
        PluginApiResponse bad;
        bad.invalid_argument = true;
        bad.secret_body = true;
        return bad;
    }
    std::string serialized;
    try {
        json::Limits limits;
        limits.maximum_bytes = kMaxPatchBodyBytes;
        limits.maximum_depth = 16;
        serialized = json::write(patch_object, limits);
    } catch (...) {
        PluginApiResponse bad;
        bad.invalid_argument = true;
        bad.secret_body = true;
        return bad;
    }
    if (serialized.empty() || serialized.size() > kMaxPatchBodyBytes) {
        PluginApiResponse bad;
        bad.invalid_argument = true;
        bad.secret_body = true;
        return bad;
    }
    client::HttpRequest request;
    request.method = client::HttpMethod::patch;
    request.target = "/api/v1/extensions/" + std::string{plugin_id} + "/settings?for=game";
    request.content_type = "application/json";
    request.accept = "application/json";
    request.body = std::move(serialized);
    request.timeout_ms = kDefaultTimeoutMs;
    request.maximum_response_bytes = kMaxFormBytes;
    request.request_marker = std::string{kRequestMarker};
    request.send_server_origin = true;
    request.secret_body = true;
    return execute(transport, request, cancelled);
}

PluginApiResponse PluginSettingsClient::set_enabled(
    client::IHttpTransport& transport, std::string_view plugin_id, bool enabled,
    const client::Cancelled& cancelled) {
    if (!is_valid_plugin_id(plugin_id)) {
        PluginApiResponse bad;
        bad.invalid_argument = true;
        return bad;
    }
    client::HttpRequest request;
    request.method = client::HttpMethod::post;
    request.target = "/api/v1/extensions/" + std::string{plugin_id} + (enabled ? "/enable" : "/disable");
    request.content_type = "application/json";
    request.accept = "application/json";
    request.body = "{}";
    request.timeout_ms = kDefaultTimeoutMs;
    request.maximum_response_bytes = kMaxSummaryBytes;
    request.request_marker = std::string{kRequestMarker};
    request.send_server_origin = true;
    return execute(transport, request, cancelled);
}

PluginApiResponse PluginSettingsClient::scan(
    client::IHttpTransport& transport, const client::Cancelled& cancelled) {
    client::HttpRequest request;
    request.method = client::HttpMethod::post;
    request.target = "/api/v1/extensions/scan";
    request.content_type = "application/json";
    request.accept = "application/json";
    request.body = "{}";
    request.timeout_ms = kDefaultTimeoutMs;
    request.maximum_response_bytes = kMaxSummaryBytes;
    request.request_marker = std::string{kRequestMarker};
    request.send_server_origin = true;
    return execute(transport, request, cancelled);
}

}  // namespace synth
