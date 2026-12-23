// One flat NPC editor operation. The view names a listed NPC; the host supplies its placement and session data.
#pragma once

#include "protocol/json.hpp"
#include <atomic>
#include <memory>

namespace synth::client {

struct NativeNpcEditor {
    std::uint64_t opening, generation, request;
    // read, save, relations, relation, relationSave, schedules, history, historyAdd or move. A read names the view's listed NPC
    // (known:<page> or group:<page>:<index>) for the host to resolve.
    std::string editor, target;
    // The placement the host resolved for the read. Every later operation reuses it and never takes one from the view.
    std::string actor, plugin;
    // The NPC and revision the last NPC read showed. A save binds to both; the view never sends a revision.
    std::uint64_t shown{};
    std::string revision, expected;
    json::Value::Object columns;
    // The last relationship pair shown and its revision. A relationship save binds to them.
    std::uint64_t pairOther{};
    bool pairReversed{};
    std::int64_t pairRevision{-1};
    // A tab operation's validated wire members, and a move's visit, teleport or return.
    json::Value::Object tabFields;
    std::string move;
    std::atomic<std::shared_ptr<const std::string>> result{};

    // Admit one view command. Every operation after a read follows the last answered one and names only its NPC.
    [[nodiscard]] bool accept(std::string_view argCommand, const NativeNpcEditor* argPrevious);
    // The request members after the owner fields.
    [[nodiscard]] json::Value::Object fields() const;
    [[nodiscard]] std::string_view wireType() const;
    // No error text, even on malformed responses.
    [[nodiscard]] std::string unavailable() const;
    // Check the whole answer and every echoed owner field. Only an outcome that fits the operation reaches the view.
    [[nodiscard]] std::string decode(std::string_view argBody, const json::Value::Object& argExpected);

private:
    [[nodiscard]] json::Value::Object owner() const;
    void decodeTab(const json::Value& argValues, std::string_view argOutcome);
};

}  // namespace synth::client
