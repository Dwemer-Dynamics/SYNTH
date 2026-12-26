#pragma once

#include "net/http.hpp"

#if !defined(_WIN32)
#error "WinHttpTransport is available only in Windows plugin builds"
#endif

#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <windows.h>
#include <winhttp.h>

#include <algorithm>
#include <array>
#include <atomic>
#include <charconv>
#include <chrono>
#include <condition_variable>
#include <limits>
#include <memory>
#include <mutex>
#include <stdexcept>
#include <string>
#include <string_view>
#include <utility>

namespace synth::client {

namespace detail {

inline std::wstring utf8_to_wide(std::string_view value) {
    if (value.empty()) return {};
    const auto count = MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, value.data(),
                                            static_cast<int>(value.size()), nullptr, 0);
    if (count <= 0) throw std::invalid_argument{"invalid UTF-8 for WinHTTP"};
    std::wstring result(static_cast<std::size_t>(count), L'\0');
    if (MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, value.data(),
                            static_cast<int>(value.size()), result.data(), count) != count) {
        throw std::runtime_error{"unable to convert WinHTTP text"};
    }
    return result;
}

inline std::string wide_to_utf8(std::wstring_view value) {
    if (value.empty()) return {};
    const auto count = WideCharToMultiByte(CP_UTF8, WC_ERR_INVALID_CHARS, value.data(),
                                           static_cast<int>(value.size()), nullptr, 0, nullptr, nullptr);
    if (count <= 0) return {};
    std::string result(static_cast<std::size_t>(count), '\0');
    if (WideCharToMultiByte(CP_UTF8, WC_ERR_INVALID_CHARS, value.data(),
                            static_cast<int>(value.size()), result.data(), count, nullptr, nullptr) != count) {
        return {};
    }
    return result;
}

class InternetHandle final {
public:
    InternetHandle() = default;
    explicit InternetHandle(HINTERNET value) noexcept : value_{value} {}
    ~InternetHandle() { reset(); }
    InternetHandle(const InternetHandle&) = delete;
    InternetHandle& operator=(const InternetHandle&) = delete;
    InternetHandle(InternetHandle&& other) noexcept : value_{std::exchange(other.value_, nullptr)} {}
    InternetHandle& operator=(InternetHandle&& other) noexcept {
        if (this != &other) reset(std::exchange(other.value_, nullptr));
        return *this;
    }
    void reset(HINTERNET value = nullptr) noexcept {
        if (value_ != nullptr) WinHttpCloseHandle(value_);
        value_ = value;
    }
    [[nodiscard]] HINTERNET get() const noexcept { return value_; }
    [[nodiscard]] HINTERNET release() noexcept { return std::exchange(value_, nullptr); }
    [[nodiscard]] explicit operator bool() const noexcept { return value_ != nullptr; }

private:
    HINTERNET value_{};
};

// Loopback, RFC1918 LAN, link-local, .local, and unqualified LAN hostnames bypass Windows WPAD
// auto-proxy detection (which can stall WinHTTP requests by 50-250ms per connection).
[[nodiscard]] inline bool is_direct_host(std::wstring_view host) noexcept {
    if (host.empty()) return true;
    auto lower = [](wchar_t ch) noexcept -> wchar_t {
        return (ch >= L'A' && ch <= L'Z') ? static_cast<wchar_t>(ch - L'A' + L'a') : ch;
    };
    auto eq_ci = [&](std::wstring_view a, std::wstring_view b) noexcept {
        if (a.size() != b.size()) return false;
        for (std::size_t i = 0; i < a.size(); ++i) {
            if (lower(a[i]) != lower(b[i])) return false;
        }
        return true;
    };
    auto starts_ci = [&](std::wstring_view s, std::wstring_view prefix) noexcept {
        return s.size() >= prefix.size() && eq_ci(s.substr(0, prefix.size()), prefix);
    };
    auto ends_ci = [&](std::wstring_view s, std::wstring_view suffix) noexcept {
        return s.size() >= suffix.size() && eq_ci(s.substr(s.size() - suffix.size()), suffix);
    };
    if (eq_ci(host, L"localhost") || host == L"::1" || host == L"[::1]") return true;
    if (host.starts_with(L"127.") || host.starts_with(L"10.") ||
        host.starts_with(L"192.168.") || host.starts_with(L"169.254.") ||
        starts_ci(host, L"fe80:") || starts_ci(host, L"[fe80:")) return true;
    if (host.starts_with(L"172.")) {
        const auto dot = host.find(L'.', 4);
        if (dot != std::wstring_view::npos && dot > 4 && dot <= 6) {
            unsigned octet{};
            bool valid = true;
            for (std::size_t i = 4; i < dot; ++i) {
                if (host[i] < L'0' || host[i] > L'9') { valid = false; break; }
                octet = octet * 10U + static_cast<unsigned>(host[i] - L'0');
            }
            if (valid && octet >= 16U && octet <= 31U) return true;
        }
    }
    if (ends_ci(host, L".local") || ends_ci(host, L".localhost")) return true;
    if (host.find(L'.') == std::wstring_view::npos && host.find(L':') == std::wstring_view::npos) return true;
    return false;
}

// Owns the callback state until HANDLE_CLOSING, including cancelled operations.
class AsyncRequest final {
public:
    explicit AsyncRequest(HINTERNET handle, const core::CancellationToken& cancellation = {})
        : state_{std::make_shared<State>()}, handle_{handle} {
        // Register cancellation hook BEFORE installing the WinHTTP status callback so any
        // allocation failure exits cleanly without leaving a callback pointing at `this`.
        if (cancellation.generation().valid()) {
            has_token_wakeup_ = true;
            cancel_registration_ = cancellation.on_cancel([weak = std::weak_ptr<State>{state_}] {
                if (auto state = weak.lock()) {
                    {
                        std::scoped_lock lock{state->mutex};
                        state->cancel_requested = true;
                    }
                    state->changed.notify_all();
                }
            });
        }
        DWORD_PTR context = reinterpret_cast<DWORD_PTR>(this);
        if (!WinHttpSetOption(handle_.get(), WINHTTP_OPTION_CONTEXT_VALUE, &context, sizeof(context)))
            throw std::runtime_error{"WinHTTP request context setup failed"};
        if (WinHttpSetStatusCallback(handle_.get(), &callback,
                WINHTTP_CALLBACK_FLAG_ALL_COMPLETIONS | WINHTTP_CALLBACK_FLAG_HANDLES, 0)
                == WINHTTP_INVALID_STATUS_CALLBACK)
            throw std::runtime_error{"WinHTTP request callback setup failed"};
    }

    ~AsyncRequest() {
        cancel_registration_.reset();
        // All API invocations have returned before destruction. Closing cancels any
        // pending async operation, but its buffers and context must survive callbacks.
        WinHttpCloseHandle(handle_.release());
        std::unique_lock lock{state_->mutex};
        state_->changed.wait(lock, [this] { return state_->closed; });
    }
    AsyncRequest(const AsyncRequest&) = delete;
    AsyncRequest& operator=(const AsyncRequest&) = delete;
    void begin() {
        std::scoped_lock lock{state_->mutex};
        state_->completed = state_->error = state_->bytes = 0;
    }

    // Worker-only wait: cancellation never closes a handle from the game thread.
    // A CancellationToken wakeup notifies changed immediately (0ms poll lag), letting the
    // worker return ERROR_WINHTTP_OPERATION_CANCELLED and close the handle in ~AsyncRequest().
    [[nodiscard]] DWORD wait(DWORD expected, const Cancelled& cancelled,
                             std::chrono::steady_clock::time_point deadline) {
        const auto poll_slice = has_token_wakeup_
            ? std::chrono::milliseconds{250}
            : std::chrono::milliseconds{25};
        std::unique_lock lock{state_->mutex};
        while (state_->completed != expected && state_->error == 0) {
            if (state_->cancel_requested || (cancelled && cancelled())) return ERROR_WINHTTP_OPERATION_CANCELLED;
            const auto now = std::chrono::steady_clock::now();
            if (now >= deadline) return ERROR_WINHTTP_TIMEOUT;
            state_->changed.wait_until(lock, std::min(deadline, now + poll_slice));
        }
        if (state_->cancel_requested || (cancelled && cancelled())) return ERROR_WINHTTP_OPERATION_CANCELLED;
        if (std::chrono::steady_clock::now() >= deadline) return ERROR_WINHTTP_TIMEOUT;
        return state_->error;
    }

    [[nodiscard]] DWORD bytes() const {
        std::scoped_lock lock{state_->mutex};
        return state_->bytes;
    }

private:
    struct State final {
        mutable std::mutex mutex;
        std::condition_variable changed;
        DWORD completed{};
        DWORD error{};
        DWORD bytes{};
        bool closed{};
        bool cancel_requested{};
    };

    static void CALLBACK callback(HINTERNET, DWORD_PTR context, DWORD status,
                                   void* information, DWORD length) noexcept {
        if (context == 0) return;
        auto& self = *reinterpret_cast<AsyncRequest*>(context);
        auto& state = *self.state_;
        std::scoped_lock lock{state.mutex};
        if (status == WINHTTP_CALLBACK_STATUS_HANDLE_CLOSING) {
            state.closed = true;
        } else if (status == WINHTTP_CALLBACK_STATUS_REQUEST_ERROR &&
                   information != nullptr && length == sizeof(WINHTTP_ASYNC_RESULT)) {
            state.error = static_cast<WINHTTP_ASYNC_RESULT*>(information)->dwError;
        } else if (status == WINHTTP_CALLBACK_STATUS_DATA_AVAILABLE &&
                   information != nullptr && length == sizeof(DWORD)) {
            state.completed = status;
            state.bytes = *static_cast<DWORD*>(information);
        } else if (status == WINHTTP_CALLBACK_STATUS_SENDREQUEST_COMPLETE ||
                   status == WINHTTP_CALLBACK_STATUS_HEADERS_AVAILABLE ||
                   status == WINHTTP_CALLBACK_STATUS_READ_COMPLETE) {
            state.completed = status;
            state.bytes = length;
        }
        // Notify under the lock: the final callback must not touch state after the
        // destructor observes closed and destroys its condition variable.
        state.changed.notify_all();
    }

    std::shared_ptr<State> state_;
    InternetHandle handle_;
    core::CancellationRegistration cancel_registration_;
    bool has_token_wakeup_{};
};

}  // namespace detail

class WinHttpTransport final : public IHttpTransport {
public:
    WinHttpTransport(std::string base_url, std::uint32_t connect_timeout_ms)
        : base_url_{std::move(base_url)}, connect_timeout_ms_{connect_timeout_ms} {
        if (base_url_.empty() || connect_timeout_ms_ == 0) {
            throw std::invalid_argument{"WinHTTP transport requires a base URL and timeout"};
        }
        crack_base_url();
        const DWORD access_type = detail::is_direct_host(host_)
            ? WINHTTP_ACCESS_TYPE_NO_PROXY
            : WINHTTP_ACCESS_TYPE_AUTOMATIC_PROXY;
        session_.reset(WinHttpOpen(L"SYNTH/1", access_type,
                                   WINHTTP_NO_PROXY_NAME, WINHTTP_NO_PROXY_BYPASS, WINHTTP_FLAG_ASYNC));
        if (!session_) throw std::runtime_error{"WinHttpOpen failed"};
        WinHttpSetTimeouts(session_.get(), static_cast<int>(connect_timeout_ms_),
                           static_cast<int>(connect_timeout_ms_),
                           static_cast<int>(connect_timeout_ms_),
                           static_cast<int>(connect_timeout_ms_));
        connection_.reset(WinHttpConnect(session_.get(), host_.c_str(), port_, 0));
        if (!connection_) throw std::runtime_error{"WinHttpConnect failed"};
    }

    [[nodiscard]] HttpResult send(const HttpRequest& request,
                                  const Cancelled& cancelled) override {
        if (request.target == "/api/v1/settings/known") return {TransportFailure::protocol_error, {}};
        return send_impl(request, cancelled, false);
    }

    void cancel_all() noexcept override {
        cancellation_epoch_.fetch_add(1, std::memory_order_acq_rel);
    }

    // Accept only literal local HTTP and unambiguous installation directories.
    [[nodiscard]] bool supports_direct_menu() const noexcept override {
#if !defined(WINHTTP_OPTION_FAILED_CONNECTION_RETRIES) || !defined(WINHTTP_OPTION_DISABLE_GLOBAL_POOLING)
        return false;
#else
        std::string_view url{base_url_};
        if (!url.starts_with("http://") || url.size() > 2048) return false;
        url.remove_prefix(7);
        const auto slash = url.find('/');
        auto authority = url.substr(0, slash);
        if (authority.starts_with("127.0.0.1")) authority.remove_prefix(9);
        else if (authority.starts_with("[::1]")) authority.remove_prefix(5);
        else return false;
        if (!authority.empty()) {
            if (authority.front() != ':' || authority.size() < 2 || authority[1] == '0') return false;
            INTERNET_PORT port{};
            const auto end = authority.data() + authority.size();
            const auto parsed = std::from_chars(authority.data() + 1, end, port);
            if (parsed.ec != std::errc{} || parsed.ptr != end || port != port_) return false;
        }
        if (slash == url.npos) return true;
        auto path = url.substr(slash + 1);
        while (!path.empty()) {
            const auto next = path.find('/');
            const auto segment = path.substr(0, next);
            if (segment.empty() || segment == "." || segment == ".." ||
                segment.find_first_not_of("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-._~")
                    != segment.npos) return false;
            if (next == path.npos) break;
            path.remove_prefix(next + 1);
        }
        return true;
#endif
    }

    [[nodiscard]] static bool allows_direct_menu_request(const HttpRequest& request) noexcept {
        const bool profile = request.target == "/api/v1/dialogue/profile";
        const bool inspection = request.target == "/api/v1/settings/profiles";
#if defined(SYNTH_WITH_F4SEVR)
        constexpr bool star = false;
        if (request.common != HttpRequest::Common::none)
            return false;
#else
        const bool star = request.target == "/api/v1/settings/star";
        // The native codecs always serialize type first. Reject mismatched preferences at the wire boundary.
        if (star != (request.common == HttpRequest::Common::star) ||
            (star && !request.body.starts_with(R"({"type":"settings.star.v1",)") &&
                !request.body.starts_with(R"({"type":"settings.star.save.v1",)") &&
                !request.body.starts_with(R"({"type":"settings.star.v2",)") &&
                !request.body.starts_with(R"({"type":"settings.star.save.v2",)")) ||
            (request.common == HttpRequest::Common::negotiate &&
                (request.target != "/api/v1/settings/globals" ||
                    !request.body.starts_with(R"({"type":"settings.globals.v1",)"))))
            return false;
#endif
        const bool globals = inspection || star || request.target == "/api/v1/settings/globals";
        const bool known = request.target == "/api/v1/settings/known";
        if (known && (!request.binding.empty() ||
            (!request.body.starts_with(R"({"type":"settings.known.page.v1",)") &&
             !request.body.starts_with(R"({"type":"settings.known.detail.v1",)") &&
             !request.body.starts_with(R"({"type":"settings.known.page.v2",)") &&
             !request.body.starts_with(R"({"type":"settings.known.detail.v2",)") &&
             !request.body.starts_with(R"({"type":"settings.known.page.v3",)") &&
             !request.body.starts_with(R"({"type":"settings.known.detail.v3",)"))))
            return false;
        const bool exchange = request.target == "/api/v1/context/exchange";
        const bool reader = known || globals || exchange || request.target == "/api/v1/diary/page" ||
            request.target == "/api/v1/bgl/page" || request.target == "/api/v1/bgl/action" ||
            request.target == "/api/v1/bgl/map" || request.target == "/api/v1/narrator/native";
        const bool narrator = request.target == "/api/v1/narrator/native";
        const bool recent = request.target == "/api/v1/context/history-recent-delete";
        const bool creator = request.target == "/api/v1/character/creator";
        if (((recent || globals) && !request.binding.empty()) || (!profile && !reader && !recent && !creator &&
            request.target != "/api/v1/dialogue/suggestions" && request.target != "/api/v1/dialogue/scene-note") ||
            request.method != HttpMethod::post || request.content_type != "application/json" ||
            request.accept != "application/json" || request.body.empty() || request.body.size() > (exchange ? 2048U :
                inspection && npcEditorBody(request.body) ? 32768U : inspection && profileEditorBody(request.body) ? 8192U :
                narrator ? narratorLibraryBodyLimit : reader ? 1024U : recent ? 2048U : profile ? 20480U : creator ? 40960U : 4096U) ||
            request.response_chunk || !request.timeout_ms || request.timeout_ms > (creator ? 10000U : 8000U) ||
            !request.maximum_response_bytes || request.maximum_response_bytes > (known ? 655360U : inspection ? 524288U :
                request.target == "/api/v1/settings/globals" ? 12288U : star ? 8192U : recent || globals ? 2048U :
                reader ? 512U * 1024U : profile ? 131072U : creator ? 262144U : 16384U))
            return false;
        return true;
    }

    [[nodiscard]] HttpResult send_direct_menu(const HttpRequest& request,
                                              const Cancelled& cancelled) override {
        if (!allows_direct_menu_request(request) || !supports_direct_menu())
            return {TransportFailure::protocol_error, {}};
        return send_impl(request, cancelled, true);
    }

private:
    // Share the async lifetime, absolute deadline and cancellation epoch across both paths.
    [[nodiscard]] HttpResult send_impl(const HttpRequest& request, const Cancelled& cancelled, bool direct) {
#if defined(SYNTH_WITH_F4SEVR)
        if (!direct && request.common != HttpRequest::Common::none)
            return {TransportFailure::protocol_error, {}};
#else
        if (!direct && (request.common != HttpRequest::Common::none || request.target == "/api/v1/settings/star"))
            return {TransportFailure::protocol_error, {}};
#endif
        validate_request(request);
        const auto deadline = std::chrono::steady_clock::now() +
                              std::chrono::milliseconds{request.timeout_ms};
        const auto epoch = cancellation_epoch_.load(std::memory_order_acquire);
        const Cancelled stopped = [this, epoch, cancelled] {
            return cancellation_epoch_.load(std::memory_order_acquire) != epoch ||
                   (cancelled && cancelled());
        };
        if (stopped()) return {TransportFailure::cancelled, {}};
        if (request.body.size() > std::numeric_limits<DWORD>::max())
            return {TransportFailure::protocol_error, {}};

        const auto method = request.method == HttpMethod::get ? L"GET"
                            : request.method == HttpMethod::post ? L"POST"
                            : request.method == HttpMethod::put ? L"PUT"
                            : request.method == HttpMethod::patch ? L"PATCH" : L"DELETE";
        const auto target = target_for(request.target);
        std::wstring headers;
        if (direct && (request.target == "/api/v1/settings/globals" ||
                       (profileEditNegotiated && request.target == "/api/v1/settings/profiles")))
            headers += L"X-Synth-Request: edit-api\r\n";
        // Scope management consent to the two canonical selection messages. Inspection stays unmarked.
        if (direct && request.target == "/api/v1/settings/profiles" &&
            (request.body.starts_with(R"({"type":"settings.models.v1",)") ||
             request.body.starts_with(R"({"type":"settings.models.save.v1",)")))
            headers += L"X-Synth-Request: edit-api\r\nX-Synth-Models: selection-v1\r\n";
        // The profile editor is a separate management consent with its own marker.
        if (direct && request.target == "/api/v1/settings/profiles" && profileEditorBody(request.body))
            headers += L"X-Synth-Request: edit-api\r\nX-Synth-Profile-Editor: editor-v1\r\n";
        // The NPC editor is its own management consent on the same route.
        if (direct && request.target == "/api/v1/settings/profiles" && npcEditorBody(request.body))
            headers += L"X-Synth-Request: edit-api\r\nX-Synth-Npc-Editor: editor-v1\r\n";
        // A chat Narrator tab save is a management write, like the profile editor.
        if (direct && request.target == "/api/v1/narrator/native" && narratorLibrarySave(request.body))
            headers += L"X-Synth-Request: edit-api\r\n";
#if !defined(SYNTH_WITH_F4SEVR)
        // Older servers ignore this preference. Globals reads may return keys-v2 or legacy positions-v1.
        if (direct && request.target == "/api/v1/settings/globals")
            headers += L"X-SYNTH-Globals-Favorites: keys-v2\r\n";
        // Preserve the existing Globals preferences on ordinary saves. Star traffic gets edit-api plus v2 marker when negotiated.
        if (direct && request.target == "/api/v1/settings/star") {
            headers += L"X-Synth-Request: edit-api\r\n";
            if (request.body.starts_with(R"({"type":"settings.star.v2",)") ||
                request.body.starts_with(R"({"type":"settings.star.save.v2",)"))
                headers += L"X-Synth-Globals-Stars: independent-v2\r\n";
        }
        if (direct && request.target == "/api/v1/settings/globals" && request.common == HttpRequest::Common::negotiate)
            headers += L"X-Synth-Globals-Stars: independent-v2\r\n";
#endif
        // Keep enrollment on servers that ignore the separate snapshot preference.
        if (direct && request.target == "/api/v1/bgl/page") {
            headers += L"X-SYNTH-BGL-Roster: enrollment-v1\r\n";
            headers += L"X-SYNTH-BGL-Observation: snapshot-v1\r\n";
            headers += L"X-SYNTH-BGL-Columns: roster-v2\r\n";
        }
        if (!request.content_type.empty())
            headers += L"Content-Type: " + detail::utf8_to_wide(request.content_type) + L"\r\n";
        if (!request.accept.empty())
            headers += L"Accept: " + detail::utf8_to_wide(request.accept) + L"\r\n";
        if (!request.binding.empty())
            headers += L"X-SYNTH-Binding: " + detail::utf8_to_wide(request.binding) + L"\r\n";
        if (!request.request_marker.empty())
            headers += L"X-Synth-Request: " + detail::utf8_to_wide(request.request_marker) + L"\r\n";
        if (request.send_server_origin && !origin_.empty())
            headers += L"Origin: " + detail::utf8_to_wide(origin_) + L"\r\n";
        if (!request.portrait.capture.empty()) {
            headers += L"X-SYNTH-Portrait-Session: " + detail::utf8_to_wide(request.portrait.session) + L"\r\n";
            headers += L"X-SYNTH-Portrait-Generation: " + std::to_wstring(request.portrait.generation) + L"\r\n";
            headers += L"X-SYNTH-Portrait-Capture: " + detail::utf8_to_wide(request.portrait.capture) + L"\r\n";
        }
        // The read buffer outlives AsyncRequest even on cancellation or exceptions.
        std::array<char, 64U * 1024U> buffer;
        // A fresh direct session cannot inherit state from ordinary proxied requests.
        detail::InternetHandle local_session;
        detail::InternetHandle local_connection;
        if (direct) {
#if defined(WINHTTP_OPTION_FAILED_CONNECTION_RETRIES) && defined(WINHTTP_OPTION_DISABLE_GLOBAL_POOLING)
            local_session.reset(WinHttpOpen(L"SYNTH/1", WINHTTP_ACCESS_TYPE_NO_PROXY,
                WINHTTP_NO_PROXY_NAME, WINHTTP_NO_PROXY_BYPASS, WINHTTP_FLAG_ASYNC));
            WINHTTP_FAILED_CONNECTION_RETRIES retries{};
            BOOL isolate = TRUE;
            if (!local_session ||
                !WinHttpSetOption(local_session.get(), WINHTTP_OPTION_FAILED_CONNECTION_RETRIES,
                                  &retries, sizeof(retries)) ||
                !WinHttpSetOption(local_session.get(), WINHTTP_OPTION_DISABLE_GLOBAL_POOLING,
                                  &isolate, sizeof(isolate))) return failure_from_last_error(epoch);
            local_connection.reset(WinHttpConnect(local_session.get(), host_.c_str(), port_, 0));
            if (!local_connection) return failure_from_last_error(epoch);
#else
            return {TransportFailure::protocol_error, {}};
#endif
        }
        const auto connection = direct ? local_connection.get() : connection_.get();
        const auto handle = WinHttpOpenRequest(connection, method, target.c_str(),
            nullptr, WINHTTP_NO_REFERER, WINHTTP_DEFAULT_ACCEPT_TYPES,
            secure_ ? WINHTTP_FLAG_SECURE : 0);
        if (handle == nullptr) return failure_from_last_error(epoch);
        detail::AsyncRequest active{handle, request.cancellation};
        // Non-streamed or slow LLM replies can stay quiet while the model thinks; keep WinHTTP's per-read
        // receive timeout at least 120 s on non-direct calls while AsyncRequest::wait enforces request.timeout_ms.
        const auto receive_timeout_ms = direct ? request.timeout_ms : std::max<std::uint32_t>(request.timeout_ms, 120'000U);
        if (!WinHttpSetTimeouts(handle, static_cast<int>(connect_timeout_ms_),
                static_cast<int>(connect_timeout_ms_), static_cast<int>(request.timeout_ms),
                static_cast<int>(receive_timeout_ms))) return failure_from_last_error(epoch);

        if (direct) {
            DWORD disabled = WINHTTP_DISABLE_COOKIES | WINHTTP_DISABLE_REDIRECTS |
                             WINHTTP_DISABLE_AUTHENTICATION | WINHTTP_DISABLE_KEEP_ALIVE;
            DWORD header_limit = 16384;
            if (!WinHttpSetOption(handle, WINHTTP_OPTION_DISABLE_FEATURE, &disabled, sizeof(disabled)) ||
                !WinHttpSetOption(handle, WINHTTP_OPTION_MAX_RESPONSE_HEADER_SIZE,
                                  &header_limit, sizeof(header_limit))) return failure_from_last_error(epoch);
            if (stopped()) return {TransportFailure::cancelled, {}};
            if (std::chrono::steady_clock::now() >= deadline) return {TransportFailure::timeout, {}};
        }
        active.begin();
        if (!WinHttpSendRequest(handle,
                headers.empty() ? WINHTTP_NO_ADDITIONAL_HEADERS : headers.c_str(),
                headers.empty() ? 0 : static_cast<DWORD>(-1L),
                request.body.empty() ? WINHTTP_NO_REQUEST_DATA : const_cast<char*>(request.body.data()),
                static_cast<DWORD>(request.body.size()), static_cast<DWORD>(request.body.size()),
                reinterpret_cast<DWORD_PTR>(&active))) return failure_from_last_error(epoch);
        auto error = active.wait(WINHTTP_CALLBACK_STATUS_SENDREQUEST_COMPLETE, stopped, deadline);
        if (error != 0) return failure_from_last_error(epoch, error);

        active.begin();
        if (!WinHttpReceiveResponse(handle, nullptr)) return failure_from_last_error(epoch);
        error = active.wait(WINHTTP_CALLBACK_STATUS_HEADERS_AVAILABLE, stopped, deadline);
        if (error != 0) return failure_from_last_error(epoch, error);
        HttpResponse response;
        DWORD status_size = sizeof(DWORD);
        DWORD status{};
        if (!WinHttpQueryHeaders(handle, WINHTTP_QUERY_STATUS_CODE | WINHTTP_QUERY_FLAG_NUMBER,
                WINHTTP_HEADER_NAME_BY_INDEX, &status, &status_size, WINHTTP_NO_HEADER_INDEX))
            return failure_from_last_error(epoch);
        response.status = static_cast<int>(status);
        response.content_type = query_content_type(handle);
#if !defined(SYNTH_WITH_F4SEVR)
        if (const auto more = query_custom_header(handle, L"X-Synth-More"); !more.empty()) {
            response.synth_more = (more == "1");
        }
#endif

        for (;;) {
            if (stopped()) return {TransportFailure::cancelled, {}};
            auto requested = static_cast<DWORD>(buffer.size());
            if (request.response_chunk) {
                // Read only available bytes: a full-buffer read can wait for later sentences or EOF.
                active.begin();
                if (!WinHttpQueryDataAvailable(handle, nullptr)) return failure_from_last_error(epoch);
                error = active.wait(WINHTTP_CALLBACK_STATUS_DATA_AVAILABLE, stopped, deadline);
                if (error != 0) return failure_from_last_error(epoch, error);
                requested = std::min(requested, active.bytes());
                if (requested == 0) break;
            }
            active.begin();
            // In async mode the byte-count pointer must be null; the callback owns it.
            if (!WinHttpReadData(handle, buffer.data(), requested, nullptr))
                return failure_from_last_error(epoch);
            error = active.wait(WINHTTP_CALLBACK_STATUS_READ_COMPLETE, stopped, deadline);
            if (error != 0) return failure_from_last_error(epoch, error);
            const auto read = active.bytes();
            if (read == 0) break;
            if (read > buffer.size() || read > request.maximum_response_bytes - response.body.size())
                return {TransportFailure::response_too_large, {}};
            response.body.append(buffer.data(), read);
            if (response.status >= 200 && response.status < 300 && request.response_chunk &&
                !request.response_chunk(std::string_view{buffer.data(), read}))
                return {TransportFailure::protocol_error, std::move(response)};
        }
        return {TransportFailure::none, std::move(response)};
    }

    void crack_base_url() {
        auto wide = detail::utf8_to_wide(base_url_);
        URL_COMPONENTS parts{};
        parts.dwStructSize = sizeof(parts);
        parts.dwHostNameLength = static_cast<DWORD>(-1L);
        parts.dwUrlPathLength = static_cast<DWORD>(-1L);
        if (!WinHttpCrackUrl(wide.c_str(), static_cast<DWORD>(wide.size()), 0, &parts)) {
            throw std::invalid_argument{"invalid WinHTTP base URL"};
        }
        if (parts.nScheme != INTERNET_SCHEME_HTTP && parts.nScheme != INTERNET_SCHEME_HTTPS) {
            throw std::invalid_argument{"WinHTTP base URL must use HTTP or HTTPS"};
        }
        host_.assign(parts.lpszHostName, parts.dwHostNameLength);
        base_path_.assign(parts.lpszUrlPath, parts.dwUrlPathLength);
        if (base_path_.empty()) base_path_ = L"/";
        if (base_path_.back() != L'/') base_path_.push_back(L'/');
        port_ = parts.nPort;
        secure_ = parts.nScheme == INTERNET_SCHEME_HTTPS;
        origin_ = server_origin_from_base_url(base_url_);
    }

    void validate_request(const HttpRequest& request) const {
        const auto& portrait = request.portrait;
        if (!portrait.capture.empty() || !portrait.session.empty() || portrait.generation) {
            const auto valid = [](std::string_view id) {
                return !id.empty() && id.size() <= 128 &&
                    id.find_first_not_of("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._:-") == id.npos;
            };
            if (request.method != HttpMethod::put || !request.target.starts_with("/media.php/media/") ||
                request.content_type != "image/jpeg" || !valid(portrait.session) || !valid(portrait.capture) ||
                !portrait.generation) throw std::invalid_argument{"invalid isolated portrait upload"};
        }
        if (request.timeout_ms == 0 || request.maximum_response_bytes == 0
            || request.target.empty() || request.target.front() != '/'
            || request.binding.find_first_not_of("0123456789abcdef") != std::string::npos
            || request.request_marker.find_first_of("\r\n") != std::string::npos) {
            throw std::invalid_argument{"invalid WinHTTP request"};
        }
    }

    [[nodiscard]] std::wstring target_for(std::string_view target) const {
        auto relative = detail::utf8_to_wide(target);
        while (!relative.empty() && relative.front() == L'/') relative.erase(relative.begin());
        return base_path_ + relative;
    }

    [[nodiscard]] static std::string query_content_type(HINTERNET request) {
        DWORD size{};
        WinHttpQueryHeaders(request, WINHTTP_QUERY_CONTENT_TYPE, WINHTTP_HEADER_NAME_BY_INDEX,
                            nullptr, &size, WINHTTP_NO_HEADER_INDEX);
        if (GetLastError() != ERROR_INSUFFICIENT_BUFFER || size < sizeof(wchar_t)) return {};
        std::wstring value(size / sizeof(wchar_t), L'\0');
        if (!WinHttpQueryHeaders(request, WINHTTP_QUERY_CONTENT_TYPE, WINHTTP_HEADER_NAME_BY_INDEX,
                                 value.data(), &size, WINHTTP_NO_HEADER_INDEX)) return {};
        while (!value.empty() && value.back() == L'\0') value.pop_back();
        return detail::wide_to_utf8(value);
    }

#if !defined(SYNTH_WITH_F4SEVR)
    [[nodiscard]] static std::string query_custom_header(HINTERNET request, const wchar_t* name) {
        DWORD size{};
        WinHttpQueryHeaders(request, WINHTTP_QUERY_CUSTOM, name, nullptr, &size, WINHTTP_NO_HEADER_INDEX);
        if (GetLastError() != ERROR_INSUFFICIENT_BUFFER || size < sizeof(wchar_t)) return {};
        std::wstring value(size / sizeof(wchar_t), L'\0');
        if (!WinHttpQueryHeaders(request, WINHTTP_QUERY_CUSTOM, name, value.data(), &size, WINHTTP_NO_HEADER_INDEX))
            return {};
        while (!value.empty() && value.back() == L'\0') value.pop_back();
        return detail::wide_to_utf8(value);
    }
#endif

    [[nodiscard]] HttpResult failure_from_last_error(std::uint64_t cancellation_epoch,
                                                     DWORD error = GetLastError()) const noexcept {
        if (cancellation_epoch_.load(std::memory_order_acquire) != cancellation_epoch ||
            error == ERROR_WINHTTP_OPERATION_CANCELLED) {
            return {TransportFailure::cancelled, {}};
        }
        if (error == ERROR_WINHTTP_TIMEOUT) return {TransportFailure::timeout, {}};
        if (error == ERROR_WINHTTP_CANNOT_CONNECT || error == ERROR_WINHTTP_CONNECTION_ERROR
            || error == ERROR_WINHTTP_NAME_NOT_RESOLVED) {
            return {TransportFailure::server_unavailable, {}};
        }
        return {TransportFailure::protocol_error, {}};
    }

    std::string base_url_;
    std::string origin_;
    std::uint32_t connect_timeout_ms_{};
    std::wstring host_;
    std::wstring base_path_;
    INTERNET_PORT port_{};
    bool secure_{};
    detail::InternetHandle session_;
    detail::InternetHandle connection_;
    std::atomic_uint64_t cancellation_epoch_{};
};

}  // namespace synth::client
