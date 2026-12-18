// Private flat Settings experiment. Only the host sees receipts or request bodies.
#pragma once

#include "protocol/json.hpp"
#include <chrono>
#include <memory>
#include <optional>

namespace synth::client {

class NativeStars {
public:
    using Clock = std::chrono::steady_clock;
    using Id = std::uint64_t;
    struct Owner {
        std::shared_ptr<const void> publication;
        std::string session, playthrough, context, edit;
        Id generation{}, sequence{}, opening{};
        bool paired{};
        bool operator==(const Owner&) const = default;
    };
    struct Change {
        unsigned position;
        bool favorite;
    };

    NativeStars() = default;
    NativeStars(const NativeStars&) = delete;
    NativeStars& operator=(const NativeStars&) = delete;

    // Game thread only. Supply a newly accepted editable Globals read after draining prior writes.
    bool acknowledge(const Owner& argCurrent, Id argSerial);
    [[nodiscard]] std::optional<std::string> begin(const Owner& argCurrent, Id argSerial,
        Clock::time_point argDeadline, std::optional<Change> argChange = {});
    // Only a confirmed order can cross to the view. An empty order is a successful result.
    [[nodiscard]] std::optional<std::string> finish(const Owner& argCurrent, Id argSerial,
        int argStatus, std::string_view argBody);
    void cancel(Id argSerial);
    void retire();
    [[nodiscard]] bool blocksGlobalsSave() const { return pending || uncertain; }

private:
    Owner owner;
    Id serial{};
    Clock::time_point deadline{};
    json::Value::Object expected;
    std::string receipt, positions;
    bool pending{}, writing{}, uncertain{};
};

}  // namespace synth::client
