// Flat Settings session. The game thread owns all state except the queued exchange.
#pragma once

#include "NativeStars.h"
#include "core/task_lanes.hpp"
#include "features/settings/NativeGlobals.h"

namespace synth::client {

class StarSession {
public:
    using Owner = NativeStars::Owner;
    using Id = NativeStars::Id;
    using Deadline = NativeStars::Clock::time_point;
    using Token = core::CancellationToken;
    using Reply = std::pair<int, std::string>;
    // Sample the immutable paired publication and opening on either thread. Never supply an edit.
    using Current = std::function<Owner()>;
    enum class Kind { read, save, stars, change };
    // Bind the queued publication, child cancellation and absolute expiry to a single send.
    class Request {
        friend class StarSession;
        Request(const std::string& argBody, const Token& argToken, const Owner& argOwner, Kind argKind, Deadline argEnd)
            : body(argBody), token(argToken), bound(argOwner), kind(argKind), end(argEnd) {}
    public:
        Request(const Request&) = delete;
        const std::string& body;
        const Token& token;
        const Owner& bound;
        const Kind kind;
        const Deadline end;
    };
    // Synchronous worker call only. Only submit can pair a codec body with its operation.
    using Exchange = std::function<Reply(const Request&)>;
    struct View {
        std::string baseline, draft, observed;
        std::optional<std::string> positions;
        std::optional<std::vector<std::string>> favoriteKeys;
        NativeStars::Mode starMode{NativeStars::Mode::positions_v1};
        Id base{}, display{};
        bool editable{}, conflict{};
    };

    // The lane and both existing session counters outlive all queued tasks.
    StarSession(tasks::TaskLanes& argLane, std::atomic_size_t& argGlobalsWrites,
        std::atomic_size_t& argProfileWrites, Token argSession, Current argCurrent, Exchange argExchange);
    ~StarSession() { close(); }
    void close();
    bool read(Id argOpening, Id argRequest, Deadline argEnd);
    bool edit(Id argOpening, Id argBase, std::string argBits);
    bool save(Id argOpening, Id argBase, Deadline argEnd);
    bool stars(Id argOpening, Deadline argEnd);
    bool change(Id argOpening, Id argDisplay, NativeStars::Change argChange, Deadline argEnd);
    // Poll even when the menu is closed. Only accepted completions produce a projection.
    std::optional<View> pump();
    bool fenced() const { return switchUnknown || reconcile || codec.blocksGlobalsSave(); }

private:
    friend class StarBridge;
    struct Work;
    bool submit(Kind argKind, Deadline argEnd, std::optional<NativeStars::Change> argChange = {});
    bool current(Id argOpening) const;
    void abandon();

    tasks::TaskLanes& lane;
    std::atomic_size_t& globalsWrites;
    std::atomic_size_t& profileWrites;
    Token session;
    Current sample;
    Exchange exchangeRequest;
    NativeStars codec;
    Owner owner;
    std::string lastEdit, revision;
    bool atCapacity{};
    Id serial{}, lastRequest{}, lastOpening{};
    std::shared_ptr<Work> pending;
    std::shared_ptr<NativeGlobals> globals;
    View view;
    bool switchUnknown{}, negotiated{}, reconcile{};
};

}  // namespace synth::client
