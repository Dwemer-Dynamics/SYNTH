// One flat NPC editor read or save. The view names a listed NPC; the host supplies its placement and session data.
#pragma once

#include "protocol/json.hpp"
#include <atomic>
#include <memory>

namespace synth::client {

struct NativeNpcEditor {
    std::uint64_t opening, generation, request;
    // read or save. A read names the view's listed NPC (known:<page> or group:<page>:<index>) for the host to resolve.
    std::string editor, target;
    // The placement the host resolved for the read. A save reuses it and never takes one from the view.
    std::string actor, plugin;
    // The NPC and revision the last read showed. A save binds to both; the view never sends a revision.
    std::uint64_t shown{};
    std::string revision, expected;
    json::Value::Object columns;
    std::atomic<std::shared_ptr<const std::string>> result{};

    // Admit one view command. Saves follow the last editor read and name only the NPC it showed.
    [[nodiscard]] bool accept(std::string_view argCommand, const NativeNpcEditor* argPrevious);
    // The request members after the owner fields.
    [[nodiscard]] json::Value::Object fields() const;
    [[nodiscard]] std::string_view wireType() const;
    // No error text, even on malformed responses.
    [[nodiscard]] std::string unavailable() const;
    // Check the whole snapshot and every echoed owner field. Only an outcome that fits the operation reaches the view.
    [[nodiscard]] std::string decode(std::string_view argBody, const json::Value::Object& argExpected);

private:
    [[nodiscard]] json::Value::Object owner() const;
};

}  // namespace synth::client
