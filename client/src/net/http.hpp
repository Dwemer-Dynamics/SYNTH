#pragma once

#include "core/cancellation.hpp"

#include <cstddef>
#include <cstdint>
#include <functional>
#include <optional>
#include <string>
#include <string_view>

namespace synth::client {

// Only paired fixtures negotiate profile edits. The host controls both the marker and the grant.
inline constexpr bool profileEditNegotiated = false;

// The flat profile editor's bodies name their type first. Only they get the editor marker and the 8 KiB limit.
[[nodiscard]] inline bool profileEditorBody(std::string_view argBody) noexcept {
    return argBody.starts_with(R"({"type":"settings.profile.)");
}

// The flat NPC editor's bodies name their type first. Only they get the NPC editor marker and the 32 KiB limit.
[[nodiscard]] inline bool npcEditorBody(std::string_view argBody) noexcept {
    return argBody.starts_with(R"({"type":"settings.npc.)");
}

// The chat Narrator tab's library bodies (POST /api/v1/narrator/native). A save carries four text fields, so it may reach
// 48 KiB; only a save gets the edit API marker.
inline constexpr std::size_t narratorLibraryBodyLimit = 49152;
[[nodiscard]] inline bool narratorLibrarySave(std::string_view argBody) noexcept {
    return argBody.starts_with(R"({"type":"narrator.library.save.v1",)");
}

enum class HttpMethod : unsigned char { get, post, put, patch, delete_ };

[[nodiscard]] constexpr std::string_view http_method_name(HttpMethod method) noexcept {
    switch (method) {
    case HttpMethod::get: return "GET";
    case HttpMethod::post: return "POST";
    case HttpMethod::put: return "PUT";
    case HttpMethod::patch: return "PATCH";
    case HttpMethod::delete_: return "DELETE";
    }
    return "GET";
}

// Serializes the HTTP/HTTPS origin ("scheme://host[:port]") of a configured server base URL,
// omitting default ports (80 for http, 443 for https) and rejecting credentials or invalid ports.
[[nodiscard]] inline std::string server_origin_from_base_url(std::string_view base_url) {
    std::string scheme;
    std::string_view rest;
    if (base_url.size() >= 7 &&
        (base_url[0] == 'h' || base_url[0] == 'H') &&
        (base_url[1] == 't' || base_url[1] == 'T') &&
        (base_url[2] == 't' || base_url[2] == 'T') &&
        (base_url[3] == 'p' || base_url[3] == 'P')) {
        if (base_url.substr(4, 3) == "://") {
            scheme = "http";
            rest = base_url.substr(7);
        } else if (base_url.size() >= 8 &&
                   (base_url[4] == 's' || base_url[4] == 'S') &&
                   base_url.substr(5, 3) == "://") {
            scheme = "https";
            rest = base_url.substr(8);
        } else {
            return {};
        }
    } else {
        return {};
    }
    const auto authority_end = rest.find_first_of("/?#");
    const auto authority = rest.substr(0, authority_end);
    if (authority.empty() || authority.find('@') != std::string_view::npos) return {};
    for (const char c : authority) {
        const auto byte = static_cast<unsigned char>(c);
        if (byte <= 0x20U || byte >= 0x7fU) return {};
    }
    std::string_view host;
    std::string_view port_text;
    if (authority.front() == '[') {
        const auto close = authority.find(']');
        if (close == std::string_view::npos || close <= 1) return {};
        host = authority.substr(0, close + 1);
        const auto after = authority.substr(close + 1);
        if (!after.empty()) {
            if (after.front() != ':' || after.size() < 2) return {};
            port_text = after.substr(1);
        }
    } else {
        const auto colon = authority.find(':');
        if (colon == std::string_view::npos) {
            host = authority;
        } else {
            if (authority.find(':', colon + 1) != std::string_view::npos) return {};
            host = authority.substr(0, colon);
            port_text = authority.substr(colon + 1);
            if (port_text.empty()) return {};
        }
    }
    if (host.empty()) return {};
    std::uint32_t port = (scheme == "https") ? 443U : 80U;
    if (!port_text.empty()) {
        if (port_text.size() > 5 || port_text.front() == '0') return {};
        std::uint32_t parsed{};
        for (const char c : port_text) {
            if (c < '0' || c > '9') return {};
            parsed = parsed * 10U + static_cast<std::uint32_t>(c - '0');
        }
        if (parsed == 0 || parsed > 65535U) return {};
        port = parsed;
    }
    std::string normalized_host{host};
    for (char& c : normalized_host) {
        if (c >= 'A' && c <= 'Z') c = static_cast<char>(c - 'A' + 'a');
    }
    const bool is_default_port = (scheme == "http" && port == 80U) || (scheme == "https" && port == 443U);
    if (is_default_port) return scheme + "://" + normalized_host;
    return scheme + "://" + normalized_host + ":" + std::to_string(port);
}

struct HttpRequest final {
    HttpMethod method{HttpMethod::get};
    std::string target;
    std::string content_type;
    std::string body;
    std::uint32_t timeout_ms{};
    std::string accept{"application/x-ndjson"};
    std::size_t maximum_response_bytes{4U * 1024U * 1024U};
    // A session binding (64 lowercase hex), sent as X-SYNTH-Binding; never in a body, URL or log.
    std::string binding;
    // Called on the sending worker, never the WinHTTP callback or game thread.
    std::function<bool(std::string_view)> response_chunk;
    // Keep the request layout identical in the core library and both plugins.
    enum class Common { none, negotiate, star };
    Common common{};
    // Optional X-Synth-Request marker (e.g. "diary-audio" or "plugins"). Sent on both Flat and VR.
    std::string request_marker;
    // When true, the transport attaches Origin: <scheme>://<host>[:<port>] computed from the server base URL.
    bool send_server_origin{false};
    // When true, request and response bodies may carry secrets and must never be written to diagnostics or logs.
    bool secret_body{false};
    // Present only on a manual isolated portrait PUT. Its matching capture consumes the upload once.
    struct Portrait final {
        std::string session, capture;
        std::uint64_t generation{};
    } portrait{};
    // Optional token for immediate transport cancellation wakeup without waiting for a poll slice.
    core::CancellationToken cancellation{};
};

struct HttpResponse final {
    int status{};
    std::string content_type;
    std::string body;
    std::optional<bool> synth_more;
};

enum class TransportFailure : unsigned char {
    none,
    timeout,
    cancelled,
    server_unavailable,
    protocol_error,
    response_too_large,
};

struct HttpResult final {
    TransportFailure failure{TransportFailure::none};
    HttpResponse response;
    [[nodiscard]] bool delivered() const noexcept { return failure == TransportFailure::none; }
};

// Predicates may be polled by a transport cancellation watcher: use thread-safe state.
using Cancelled = std::function<bool()>;

class IHttpTransport {
public:
    virtual ~IHttpTransport() = default;
    [[nodiscard]] virtual HttpResult send(const HttpRequest& request,
                                          const Cancelled& cancelled) = 0;
    // Transport eligibility only. The session must independently verify paired routes.
    [[nodiscard]] virtual bool supports_direct_menu() const noexcept { return false; }
    [[nodiscard]] virtual HttpResult send_direct_menu(const HttpRequest&, const Cancelled&) {
        return {TransportFailure::protocol_error, {}};
    }
    virtual void cancel_all() noexcept = 0;
};

}  // namespace synth::client
