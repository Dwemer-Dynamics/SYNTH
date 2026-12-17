// One fixed operation per request. Never forward an arbitrary server field or a session id to the view.
#pragma once

#include "protocol/json.hpp"
#include <atomic>
#include <memory>

namespace synth::client {

struct NativeGlobals {
    std::uint64_t opening, generation, request;
    std::atomic<std::shared_ptr<const std::string>> result{};

    std::string expected, switches;
    std::string edit; // Published to the flat pump by the result store. Never sent to the DOM.

    // Match an exact view command against the last acknowledged read or save.
    [[nodiscard]] bool accept(std::string_view argCommand, const NativeGlobals* argPrevious);
    // Only the view ids cross the DOM boundary. The host supplies all session data.
    [[nodiscard]] json::Value::Object owner() const;
    // No error text, even on malformed responses.
    [[nodiscard]] std::string unavailable() const;
    // Decode a bounded answer and compare every echoed owner field before publishing any switch.
    [[nodiscard]] std::string decode(std::string_view argBody, const json::Value::Object& argExpected);
};

}  // namespace synth::client
