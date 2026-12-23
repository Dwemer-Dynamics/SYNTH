// Game-thread adapter for the flat Settings DOM.
#pragma once

#include "StarSession.h"

namespace synth::client {

class StarBridge {
public:
    using Id = StarSession::Id;
    using Deadline = StarSession::Deadline;

    // A hidden view must synchronously close and lose its sampled opening before dispatch.
    StarBridge(tasks::TaskLanes& argLane, std::atomic_size_t& argGlobalsWrites,
        std::atomic_size_t& argProfileWrites, StarSession::Token argSession,
        StarSession::Current argCurrent, StarSession::Exchange argExchange);
    void close();
    bool busy() const { return pending.has_value() || host.pending != nullptr; }
    // A dashboard handoff must preserve unresolved writes and drafts retained by the host.
    [[nodiscard]] bool blocksWeb() const {
        return busy() || host.fenced() || host.view.conflict || host.view.draft != host.view.baseline;
    }
    [[nodiscard]] bool command(std::string_view argBody, Deadline argEnd);
    [[nodiscard]] std::optional<std::string> pump();

private:
    enum class Operation { read, save, stars, change, draft };
    struct Pending {
        Operation operation;
        Id number;
        Deadline end;
    };
    bool receive(const json::Value& argMessage, std::string_view argBody, Deadline argEnd);

    StarSession host;
    bool draftMode{};
    std::optional<Pending> pending;
    Id opening{}, generation{}, request{}, base{}, ticket{}, display{}, sequence{};
    std::optional<std::string> shown;
    std::optional<std::vector<std::string>> shownKeys;
};

}  // namespace synth::client
