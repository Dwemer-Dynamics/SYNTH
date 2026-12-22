// One bounded operation per request. Never forward an arbitrary server field or a session id to the view.
#pragma once

#include "protocol/json.hpp"
#include <atomic>
#include <memory>

namespace synth::client {

struct NativeProfiles {
    std::uint64_t opening, generation, request;
    std::string expected, edit;
    std::uint64_t profile{};
    bool memory{};
    std::vector<std::uint64_t> editorIds;
    bool models{};
    std::string selection;
    std::uint64_t choice{};
    json::Value catalog; // Retain only the validated display projection for the next command.
    // Profile editor: the operation, its validated fields, and the shown profile and revision a write binds to.
    // The view never sends a revision. The host fills expected from the last editor read.
    std::string editor;
    json::Value::Object editorFields;
    std::uint64_t shown{};
    std::string revision;
    // Bind each save to the last acknowledged assignment or model catalog.
    [[nodiscard]] bool accept(std::string_view argCommand, const NativeProfiles* argPrevious);
    std::atomic<std::shared_ptr<const std::string>> result{};

    // Only the view ids cross the DOM boundary. The host supplies all session data.
    [[nodiscard]] json::Value::Object owner() const;
    // No error text, even on malformed responses.
    [[nodiscard]] std::string unavailable() const;
    // Decode a bounded answer and compare every echoed owner field before publishing a profile.
    [[nodiscard]] std::string decode(std::string_view argBody, const json::Value::Object& argExpected);
    // The wire type of this request.
    [[nodiscard]] std::string_view wireType() const;

private:
    [[nodiscard]] bool acceptEditor(const json::Value& argCommand, const NativeProfiles* argPrevious);
    [[nodiscard]] std::string decodeEditor(std::string_view argBody, const json::Value::Object& argExpected);
};

}  // namespace synth::client
