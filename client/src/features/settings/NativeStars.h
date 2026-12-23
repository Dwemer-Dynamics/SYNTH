// Flat Common membership codec. Only the host sees receipts or request bodies.
#pragma once

#include "protocol/json.hpp"
#include <chrono>
#include <memory>
#include <optional>
#include <string>
#include <vector>

namespace synth::client {

class NativeStars {
public:
    using Clock = std::chrono::steady_clock;
    using Id = std::uint64_t;
    enum class Mode { positions_v1, keys_v2 };
    struct Owner {
        std::shared_ptr<const void> publication;
        std::string session, playthrough, context, edit;
        Id generation{}, sequence{}, opening{};
        bool paired{};
        bool operator==(const Owner&) const = default;
    };
    struct Change {
        unsigned position{};
        bool favorite{};
        std::string key{};
    };
    struct Result {
        Mode mode{Mode::positions_v1};
        std::string positions;
        std::vector<std::string> keys;
    };

    NativeStars() = default;
    NativeStars(const NativeStars&) = delete;
    NativeStars& operator=(const NativeStars&) = delete;

    // Game thread only. Supply a newly accepted editable Globals read after draining prior writes.
    bool acknowledge(const Owner& argCurrent, Id argSerial, Mode argMode = Mode::positions_v1);
    [[nodiscard]] std::optional<std::string> begin(const Owner& argCurrent, Id argSerial,
        Clock::time_point argDeadline, std::optional<Change> argChange = {});
    // Only a confirmed order can cross to the view. An empty order is a successful result.
    [[nodiscard]] std::optional<Result> finish(const Owner& argCurrent, Id argSerial,
        int argStatus, std::string_view argBody);
    void cancel(Id argSerial);
    void retire();
    [[nodiscard]] bool blocksGlobalsSave() const { return pending || uncertain; }
    [[nodiscard]] Mode mode() const { return activeMode; }

private:
    Owner owner;
    Mode activeMode{Mode::positions_v1};
    Id serial{};
    Clock::time_point deadline{};
    json::Value::Object expected;
    std::string receipt, positions;
    std::vector<std::string> keys;
    bool pending{}, writing{}, uncertain{};
};

}  // namespace synth::client
