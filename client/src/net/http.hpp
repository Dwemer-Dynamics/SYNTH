#pragma once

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

enum class HttpMethod : unsigned char { get, post, put };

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
    // Optional X-Synth-Request marker (e.g. "diary-audio" on Flat).
    std::string request_marker;
    // Present only on a manual isolated portrait PUT. Its matching capture consumes the upload once.
    struct Portrait final {
        std::string session, capture;
        std::uint64_t generation{};
    } portrait{};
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
