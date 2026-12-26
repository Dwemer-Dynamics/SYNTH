#pragma once

#include "net/winhttp_transport.hpp"
#include "net/notify_wake.hpp"

#include <atomic>
#include <condition_variable>
#include <cstdint>
#include <memory>
#include <mutex>
#include <string>
#include <string_view>
#include <utility>

namespace synth::client {

// Blocking WinHTTP WebSocket receive for the optional wake-up and game RPC channel. It uses its own synchronous
// session, never the request transport's, so it cannot delay or be delayed by a protocol request. Plain ws:// on
// purpose: a refused or failed connection only means the client keeps polling.
class WinHttpNotifyConnection final : public transport::INotifyConnection {
public:
    static constexpr std::size_t maximum_message_bytes = transport::maximum_rpc_frame_bytes;

    // Appends one UTF-8 fragment onto `frame` if the combined payload stays within `maximum_message_bytes`.
    [[nodiscard]] static bool accept_fragment(std::string& frame, std::string_view chunk) {
        if (chunk.size() > maximum_message_bytes || frame.size() > maximum_message_bytes - chunk.size())
            return false;
        frame.append(chunk.data(), chunk.size());
        return true;
    }

    WinHttpNotifyConnection(detail::InternetHandle session, detail::InternetHandle connection, HINTERNET socket) noexcept
        : session_{std::move(session)}, connection_{std::move(connection)}, socket_{socket} {}

    ~WinHttpNotifyConnection() override {
        abort();
        std::unique_lock lock{socket_mutex_};
        send_done_cv_.wait(lock, [this] { return active_sends_ == 0; });
        const HINTERNET remaining = std::exchange(socket_, nullptr);
        lock.unlock();
        if (remaining != nullptr) WinHttpCloseHandle(remaining);
    }

    [[nodiscard]] transport::ReceiveResult receive(std::string& frame) override {
        frame.clear();
        std::array<char, 1024> buffer;
        for (;;) {
            HINTERNET socket{};
            {
                std::scoped_lock lock{socket_mutex_};
                if (aborted_ || socket_ == nullptr) return transport::ReceiveResult::closed;
                socket = socket_;
            }
            DWORD read{};
            WINHTTP_WEB_SOCKET_BUFFER_TYPE type{};
            const auto error = WinHttpWebSocketReceive(socket, buffer.data(), static_cast<DWORD>(buffer.size()), &read, &type);
            if (error != ERROR_SUCCESS) return transport::ReceiveResult::failed;
            if (type == WINHTTP_WEB_SOCKET_CLOSE_BUFFER_TYPE) return transport::ReceiveResult::closed;
            if (type != WINHTTP_WEB_SOCKET_UTF8_MESSAGE_BUFFER_TYPE && type != WINHTTP_WEB_SOCKET_UTF8_FRAGMENT_BUFFER_TYPE)
                return transport::ReceiveResult::failed; // The channel never sends binary frames.
            if (!accept_fragment(frame, std::string_view{buffer.data(), read})) return transport::ReceiveResult::failed;
            if (type == WINHTTP_WEB_SOCKET_UTF8_MESSAGE_BUFFER_TYPE) return transport::ReceiveResult::frame;
        }
    }

    // Game RPC replies and hello frames: one UTF-8 text frame. May be called from the reader thread or the
    // dedicated RPC worker (serialized by LiveConnection::send_mutex); active_sends_ defers WinHttpCloseHandle
    // from abort() until WinHttpWebSocketSend returns so the handle is never closed under an active send.
    [[nodiscard]] bool send(std::string_view frame) override {
        if (frame.empty() || frame.size() > transport::maximum_rpc_frame_bytes) return false;
        HINTERNET socket{};
        {
            std::scoped_lock lock{socket_mutex_};
            if (aborted_ || socket_ == nullptr) return false;
            socket = socket_;
            ++active_sends_;
        }
        struct SendGuard final {
            WinHttpNotifyConnection& self;
            ~SendGuard() {
                HINTERNET to_close{};
                {
                    std::scoped_lock lock{self.socket_mutex_};
                    if (--self.active_sends_ == 0) {
                        if (self.aborted_ && self.socket_ != nullptr) {
                            to_close = std::exchange(self.socket_, nullptr);
                        }
                        self.send_done_cv_.notify_all();
                    }
                }
                if (to_close != nullptr) WinHttpCloseHandle(to_close);
            }
        } guard{*this};
        return WinHttpWebSocketSend(socket, WINHTTP_WEB_SOCKET_UTF8_MESSAGE_BUFFER_TYPE,
                                    const_cast<char*>(frame.data()), static_cast<DWORD>(frame.size())) == ERROR_SUCCESS;
    }

    // Closes the socket handle when no send is active (waking a blocked receive immediately); if a send is
    // currently inside WinHttpWebSocketSend, marks aborted_ so SendGuard closes the handle the moment it returns.
    void abort() noexcept override {
        HINTERNET to_close{};
        {
            std::scoped_lock lock{socket_mutex_};
            if (aborted_) return;
            aborted_ = true;
            if (active_sends_ == 0 && socket_ != nullptr) {
                to_close = std::exchange(socket_, nullptr);
            }
        }
        if (to_close != nullptr) WinHttpCloseHandle(to_close);
    }

private:
    detail::InternetHandle session_;
    detail::InternetHandle connection_;
    std::mutex socket_mutex_;
    std::condition_variable send_done_cv_;
    HINTERNET socket_{};
    bool aborted_{};
    std::size_t active_sends_{};
};

class WinHttpNotifyTransport final : public transport::INotifyTransport {
public:
    explicit WinHttpNotifyTransport(std::uint32_t connect_timeout_ms = 2'000) : connect_timeout_ms_{connect_timeout_ms} {}

    [[nodiscard]] std::unique_ptr<transport::INotifyConnection> connect(std::string_view host, std::uint16_t port) override {
        if (host.empty() || port == 0) return nullptr;
        try {
            const auto wide_host = detail::utf8_to_wide(host);
            detail::InternetHandle session{WinHttpOpen(L"SYNTH/1", WINHTTP_ACCESS_TYPE_NO_PROXY, WINHTTP_NO_PROXY_NAME,
                                                       WINHTTP_NO_PROXY_BYPASS, 0)};
            if (!session) return nullptr;
            // Bounded connect and send; the receive timeout stays unlimited because the channel is quiet between hints.
            WinHttpSetTimeouts(session.get(), static_cast<int>(connect_timeout_ms_), static_cast<int>(connect_timeout_ms_),
                               static_cast<int>(connect_timeout_ms_), 0);
            detail::InternetHandle connection{WinHttpConnect(session.get(), wide_host.c_str(), port, 0)};
            if (!connection) return nullptr;
            detail::InternetHandle request{WinHttpOpenRequest(connection.get(), L"GET", L"/", nullptr, WINHTTP_NO_REFERER,
                                                              WINHTTP_DEFAULT_ACCEPT_TYPES, 0)};
            if (!request) return nullptr;
            if (!WinHttpSetOption(request.get(), WINHTTP_OPTION_UPGRADE_TO_WEB_SOCKET, nullptr, 0)) return nullptr;
            if (!WinHttpSendRequest(request.get(), WINHTTP_NO_ADDITIONAL_HEADERS, 0, WINHTTP_NO_REQUEST_DATA, 0, 0, 0) ||
                !WinHttpReceiveResponse(request.get(), nullptr))
                return nullptr;
            const HINTERNET socket = WinHttpWebSocketCompleteUpgrade(request.get(), 0);
            if (socket == nullptr) return nullptr;
            return std::make_unique<WinHttpNotifyConnection>(std::move(session), std::move(connection), socket);
        } catch (...) {
            return nullptr;
        }
    }

private:
    std::uint32_t connect_timeout_ms_;
};

}  // namespace synth::client
