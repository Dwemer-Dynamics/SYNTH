#pragma once

#include "client/synth_client.hpp"
#include "core/cancellation.hpp"
#include "core/task_lanes.hpp"
#include "protocol/json.hpp"
#include "protocol/v1_codec.hpp"

#include <atomic>
#include <chrono>
#include <cstddef>
#include <exception>
#include <functional>
#include <memory>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <utility>
#include <variant>

namespace synth::client {

// `/place <name>` or `/place <name> | <short description>` from the SYNTH chat: names the spot the player stands on, exactly
// as the server's Locations page does (server LocationManager\LocationPlaceWire). The server reads the position over game
// RPC, so the command rides rpc.game and is sent only after an init that granted place_names. It reads nothing from the
// engine, so VR builds it too; the server refuses when it cannot read a position. The command is never player speech or history.
//
// Threads: parse and start run on the game thread with copied values; the request runs on the session's network lane, which
// the session joins before this object is destroyed. A new runtime generation is a new object.
class NamedPlaceCommand final {
public:
    using Notify = std::function<void(std::string)>;

    static constexpr std::size_t max_name_characters = 80;
    static constexpr std::size_t max_description_characters = 1000;

    struct Dependencies final {
        SynthClient& client;
        tasks::TaskLanes& network;
        const std::atomic_bool& terminal;
        core::CancellationToken session;
        Notify notify;
    };

    // help: `/place` alone, or a name or description that is empty, too long or holds control characters.
    struct Command final {
        bool help{true};
        std::string name, description;
    };

    explicit NamedPlaceCommand(Dependencies dependencies)
        : client_{dependencies.client}, network_{dependencies.network}, terminal_{dependencies.terminal},
          session_{std::move(dependencies.session)}, notify_{std::move(dependencies.notify)} {
        if (!notify_) throw std::invalid_argument{"named places require a notification sink"};
    }

    NamedPlaceCommand(const NamedPlaceCommand&) = delete;
    NamedPlaceCommand& operator=(const NamedPlaceCommand&) = delete;

    // Text starting with the `/place` word is a command: trimmed, split on the first " | " into a name of 1 to 80 and a
    // description of up to 1000 characters of UTF-8 text without control characters. Other text is not a command.
    [[nodiscard]] static std::optional<Command> parse(std::string_view text) {
        constexpr std::string_view space{" \t\r\n\v\f"}, token{"/place"};
        const auto trim = [&](std::string_view value) {
            const auto begin = value.find_first_not_of(space);
            return begin == std::string_view::npos ? std::string_view{} : value.substr(begin, value.find_last_not_of(space) - begin + 1);
        };
        text = trim(text);
        if (!text.starts_with(token) || (text.size() > token.size() && space.find(text[token.size()]) == std::string_view::npos))
            return std::nullopt;
        const auto rest = trim(text.substr(token.size()));
        const auto bar = rest.find(" | ");
        const auto name = trim(rest.substr(0, bar));
        const auto description = bar == std::string_view::npos ? std::string_view{} : trim(rest.substr(bar + 3));
        if (name.empty() || !clean(name, max_name_characters) || !clean(description, max_description_characters)) return Command{};
        return Command{false, std::string{name}, std::string{description}};
    }

    // Game thread: show the help, or send the request when the server granted place names and none is in flight.
    void start(Command command) {
        if (command.help) {
            notify_("Use /place <name> or /place <name> | <short description> to name the spot you stand on (outdoors only)");
            return;
        }
        if (!client_.place_names_ready() || terminal_.load(std::memory_order_acquire)) {
            notify_("Your server cannot name places");
            return;
        }
        if (busy_.exchange(true, std::memory_order_acq_rel)) {
            notify_("SYNTH is already naming a place");
            return;
        }
        const auto accepted = network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{30}, session_,
            [this, release = std::make_shared<Release>(busy_), command = std::move(command)](const core::CancellationToken& cancellation) {
                if (!stopped(cancellation)) name_place(command, cancellation);
            });
        if (accepted != tasks::SubmitResult::accepted) notify_("SYNTH network queue is full; the place was not named");
    }

private:
    // Owned by the submitted task: a rejected, expired, cancelled or finished task clears the in-flight flag once.
    struct Release final {
        explicit Release(std::atomic_bool& value) noexcept : busy{value} {}
        Release(const Release&) = delete;
        Release& operator=(const Release&) = delete;
        ~Release() { busy.store(false, std::memory_order_release); }
        std::atomic_bool& busy;
    };

    [[nodiscard]] static bool clean(std::string_view value, std::size_t maximum) {
        if (!json::detail::valid_utf8(value)) return false;
        std::size_t characters{};
        for (const auto ch : value) {
            const auto byte = static_cast<unsigned char>(ch);
            if (byte < 0x20 || byte == 0x7F) return false;
            if ((byte & 0xC0) != 0x80) ++characters;
        }
        return characters <= maximum;
    }

    [[nodiscard]] bool stopped(const core::CancellationToken& cancellation) const noexcept {
        return cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire);
    }

    // Network worker, the only request in flight: send it and show the server's answer as a chat notice.
    void name_place(const Command& command, const core::CancellationToken& cancellation) {
        RequestOutcome outcome;
        try {
            outcome = client_.send_place_name(command.name, command.description);
        } catch (const std::exception&) {
            if (!stopped(cancellation)) notify_("SYNTH could not send the place name; nothing changed");
            return;
        }
        if (stopped(cancellation)) return;
        const protocol_native::Status* status{};
        for (const auto& line : outcome.lines)
            if (const auto* found = std::get_if<protocol_native::Status>(&line.payload)) status = found;
        const auto code = outcome.status == RequestStatus::complete && status ? std::string_view{status->code} : std::string_view{};
        const auto reason = status ? std::string_view{status->detail} : std::string_view{};
        if (code == "place_named") notify_("Named this place: " + (status->detail.empty() ? command.name : status->detail));
        else if (code != "place_refused") notify_("SYNTH could not confirm the place; check the Locations page");
        else if (reason == "interior") notify_("SYNTH can only name places outdoors, not inside");
        else if (reason == "name_taken") notify_("SYNTH already has a place named " + command.name);
        else if (reason == "limit") notify_("SYNTH place limit reached for this playthrough; remove one on the Locations page");
        else if (reason == "no_position") notify_("SYNTH could not read your position here");
        else if (reason == "no_game") notify_("SYNTH server cannot reach the game to read your position");
        else if (reason == "unavailable") notify_("SYNTH places: the server is not ready for this save yet; try again");
        else notify_("SYNTH refused that place name");
    }

    SynthClient& client_;
    tasks::TaskLanes& network_;
    const std::atomic_bool& terminal_;
    const core::CancellationToken session_;
    const Notify notify_;
    std::atomic_bool busy_{};
};

}  // namespace synth::client
