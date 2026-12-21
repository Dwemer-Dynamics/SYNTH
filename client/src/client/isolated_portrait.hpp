#pragma once

#include "media_capture/window_capture.hpp"

#include <bit>
#include <chrono>
#include <cstdint>
#include <utility>

namespace synth::client {

// Game-thread consumer of the optional v3 plugin ABI. Never load a DLL or retain game objects.
class IsolatedPortrait final {
    using Id = std::uint64_t;
    using Clock = std::chrono::steady_clock;
    struct Request {
        std::uint32_t size{sizeof(Request)}, base{}, reference{}, subject{0}; // portrait
        Id generation{};
        std::uint32_t priority{1}, timeout_ms{10000}; // manual
    };
    enum class Result : std::uint32_t { pending, ready, cancelled, failed, invalid };
    struct Interface {
        std::uint32_t size, version;
        Id (*acquire)() noexcept;
        void (*release)(Id) noexcept;
        Id (*generation)() noexcept;
        Id (*submit)(Id, const Request*, Id*) noexcept;
        Result (*poll)(Id, Id, std::uint8_t*, std::uint32_t) noexcept;
        void (*cancel)(Id, Id) noexcept;
        bool (*current)(const Request*, Id) noexcept;
    };
    static_assert(sizeof(Request) == 32 && sizeof(Interface) == 64);
    using Query = const Interface* (*)(std::uint32_t) noexcept;

public:
    enum class State { pending, ready, failed, stale };
    IsolatedPortrait() = default;
    IsolatedPortrait(const IsolatedPortrait&) = delete;
    IsolatedPortrait& operator=(const IsolatedPortrait&) = delete;

    // Skip the extra selection snapshot entirely on installations without a provider.
    [[nodiscard]] static bool installed() noexcept {
        return GetModuleHandleW(L"Afterglow.dll") != nullptr;
    }

    bool begin(std::uint32_t reference, std::uint32_t base) {
        if (api_ || !reference || !base) return false;
        const auto module = GetModuleHandleW(L"Afterglow.dll");
        if (!module) return false;
        const auto query = std::bit_cast<Query>(GetProcAddress(module, "Afterglow_QueryV3"));
        const auto* api = query ? query(3) : nullptr;
        if (!api || api->size < sizeof(Interface) || api->version != 3 || !api->acquire ||
            !api->release || !api->generation || !api->submit || !api->poll || !api->cancel ||
            !api->current) return false;
        request_ = Request{sizeof(Request), base, reference, 0, api->generation()};
        if (!request_.generation) return false;
        pixels_.bytes.resize(512 * 768 * 4);
        pixels_.width = 512;
        pixels_.height = 768;
        pixels_.straight_rgba = true;
        api_ = api;
        deadline_ = Clock::now() + std::chrono::milliseconds{request_.timeout_ms};
        owner_ = api_->acquire();
        if (owner_) ticket_ = api_->submit(owner_, &request_, &revision_);
        if (ticket_ && revision_) return true;
        reset();
        return false;
    }

    State poll(media_capture::CapturedPixels& out) {
        if (!ticket_ || api_->generation() != request_.generation) return State::stale;
        if (Clock::now() >= deadline_) return current() ? State::failed : State::stale;
        const auto result = api_->poll(owner_, ticket_, reinterpret_cast<std::uint8_t*>(pixels_.bytes.data()),
                                       static_cast<std::uint32_t>(pixels_.bytes.size()));
        if (result == Result::pending) return State::pending;
        if (result != Result::ready)
            return result == Result::failed && current() ? State::failed : State::stale;
        ticket_ = 0;
        out = std::move(pixels_);
        return State::ready;
    }

    [[nodiscard]] bool current() const {
        return api_ && revision_ && api_->current(&request_, revision_);
    }

    // Called by the main pump on completion and teardown, never from a worker or DLL detach.
    void reset() noexcept {
        if (ticket_) api_->cancel(owner_, ticket_);
        if (owner_) api_->release(owner_);
        api_ = nullptr;
        owner_ = ticket_ = revision_ = 0;
        pixels_ = {};
    }

private:
    const Interface* api_{};
    Request request_{};
    Id owner_{}, ticket_{}, revision_{};
    Clock::time_point deadline_{};
    media_capture::CapturedPixels pixels_;
};

}  // namespace synth::client
