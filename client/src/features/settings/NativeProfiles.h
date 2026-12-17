// One fixed read per request. Never forward an arbitrary server field or a session id to the view.
#pragma once

#include "protocol/json.hpp"
#include <atomic>
#include <memory>

namespace synth::client {

struct NativeProfiles {
    std::uint64_t opening, generation, request;
    std::atomic<std::shared_ptr<const std::string>> result{};

    // Only the view ids cross the DOM boundary. The host supplies all session data.
    [[nodiscard]] json::Value::Object owner() const;
    // No error text, even on malformed responses.
    [[nodiscard]] std::string unavailable() const;
    // Decode a bounded answer and compare every echoed owner field before publishing a profile.
    [[nodiscard]] std::string decode(std::string_view argBody, const json::Value::Object& argExpected) const;
};

}  // namespace synth::client
