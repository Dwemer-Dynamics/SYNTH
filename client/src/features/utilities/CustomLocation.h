// Custom Location, the Utilities card that names the outdoor spot the player stands on (CHIM 4's Custom Location, screen
// 106): look up the place whose radius holds the spot, save a new one with a name, size, types and description, change the
// one shown, or remove it. The places are the server's named places (LocationManager\LocationPlaces, core_location_place),
// the same the `/place` chat command and the Locations page edit; NPCs hear of the one the player stands in.
//
// The server reads the player's position over game RPC, as for `/place`, so the card sends no coordinates: it rides
// rpc.game and is offered only after an init that granted place_editor. One request is on its way at a time; the card's
// buttons wait for its answer, which always says which place holds the spot. A change or removal names the place the card
// showed, and is sent only while that is still the place shown.
//
// Threads: start runs on the game thread with copied values; the request runs on the session's network lane, which the
// session joins before this object is destroyed. A load or reconnect builds a new session, so the state never outlives
// the playthrough it describes.
#pragma once

#include "client/synth_client.hpp"
#include "core/cancellation.hpp"
#include "core/task_lanes.hpp"
#include "features/utilities/UtilitiesReadback.h"
#include "protocol/json.hpp"
#include "protocol/v1_codec.hpp"

#include <algorithm>
#include <array>
#include <atomic>
#include <chrono>
#include <exception>
#include <memory>
#include <mutex>
#include <string>
#include <string_view>
#include <utility>
#include <variant>
#include <vector>

namespace synth::utilities {

class CustomLocation final {
public:
    enum class Action { look, create, update, remove };

    // One press of the card. place_id names the place shown, for update and remove; radius 0 keeps the size on update.
    struct Request final {
        Action action{Action::look};
        std::uint64_t place_id{};
        std::string name, description;
        std::uint32_t radius{};
        std::vector<std::string> tags;
    };

    struct Dependencies final {
        client::SynthClient& client;
        tasks::TaskLanes& network;
        const std::atomic_bool& terminal;
        core::CancellationToken session;
    };

    static constexpr std::size_t max_name_characters = 80;
    static constexpr std::size_t max_description_characters = 1000;
    // The card's sizes (CHIM 4's), in game units: a camp, a homestead, a settlement, a town.
    static constexpr std::array<std::uint32_t, 4> sizes{512, 1024, 2048, 4096};
    // The types the server takes (LocationPlaces::CUSTOM_TAGS), in its order.
    static constexpr std::array<std::string_view, 8> types{"home", "camp", "settlement", "city", "bar", "shop", "farm", "landmark"};

    explicit CustomLocation(Dependencies dependencies)
        : client_{dependencies.client}, network_{dependencies.network}, terminal_{dependencies.terminal},
          session_{std::move(dependencies.session)} {}

    CustomLocation(const CustomLocation&) = delete;
    CustomLocation& operator=(const CustomLocation&) = delete;

    // Whether the server offered the card: place_editor over game RPC.
    [[nodiscard]] bool available() const noexcept {
        return client_.place_editor_ready() && !terminal_.load(std::memory_order_acquire);
    }

    // Game thread: checks the press and queues its request. False when the card is not offered, a request is on its way, the
    // values are unusable or the press was for a place no longer shown; the card then shows the state again.
    bool start(Request request) {
        if (!available()) return false;
        {
            std::scoped_lock lock{mutex_};
            if (state_.busy) return false;
            if ((request.action == Action::update || request.action == Action::remove) &&
                (!state_.has_place || request.place_id != state_.place_id)) {
                settle(PlaceReadback::Phase::refused, PlaceReadback::Refusal::changed);
                return false;
            }
            if (!usable(request)) {
                settle(PlaceReadback::Phase::refused, PlaceReadback::Refusal::bad_body);
                return false;
            }
            state_.busy = true;
        }
        const auto accepted = network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{30}, session_,
            [this, release = std::make_shared<Release>(*this), request = std::move(request)](const core::CancellationToken& cancellation) {
                run(request, cancellation);
            });
        if (accepted == tasks::SubmitResult::accepted) return true;
        // A rejected task was destroyed with its Release, which already freed the card as failed.
        return false;
    }

    // Any thread: what the card shows. Unavailable until the server offers the card; idle before the first answer.
    [[nodiscard]] PlaceReadback readback() const {
        if (!available()) return {};
        std::scoped_lock lock{mutex_};
        return state_;
    }

private:
    // Owned by the submitted task: a task that expired in the queue, was cancelled or threw never answered, so the card is
    // freed as failed when the task is destroyed. A task that answered freed it already.
    struct Release final {
        explicit Release(CustomLocation& owner) noexcept : owner{owner} {}
        Release(const Release&) = delete;
        Release& operator=(const Release&) = delete;
        ~Release() {
            std::scoped_lock lock{owner.mutex_};
            if (owner.state_.busy) owner.settle(PlaceReadback::Phase::failed, PlaceReadback::Refusal::none);
        }
        CustomLocation& owner;
    };

    // Under mutex_: ends a press without an answer to apply, keeping the place shown.
    void settle(PlaceReadback::Phase phase, PlaceReadback::Refusal refusal) {
        state_.busy = false;
        state_.phase = phase;
        state_.refusal = refusal;
        ++state_.answer;
    }

    // A name of 1 to 80 characters and a description of up to 1000 (line breaks allowed), UTF-8 without other control
    // characters; a card size; types from the server's list without repeats.
    [[nodiscard]] static bool clean(std::string_view value, std::size_t maximum, bool line_breaks) {
        if (!json::detail::valid_utf8(value)) return false;
        std::size_t characters{};
        for (const auto ch : value) {
            const auto byte = static_cast<unsigned char>(ch);
            if ((byte < 0x20 && !(line_breaks && byte == '\n')) || byte == 0x7F) return false;
            if ((byte & 0xC0) != 0x80) ++characters;
        }
        return characters <= maximum;
    }
    [[nodiscard]] static bool usable(const Request& request) {
        const bool writes = request.action == Action::create || request.action == Action::update;
        if (!writes) return request.name.empty() && request.description.empty() && !request.radius && request.tags.empty();
        const auto blank = request.name.find_first_not_of(" \t") == std::string::npos;
        if ((request.action == Action::create ? blank : !request.name.empty() && blank) ||
            !clean(request.name, max_name_characters, false) || !clean(request.description, max_description_characters, true) ||
            (request.radius && !std::ranges::contains(sizes, request.radius)) ||
            (request.action == Action::create && !request.radius) || request.tags.size() > types.size()) return false;
        for (std::size_t index = 0; index < request.tags.size(); ++index) {
            if (!std::ranges::contains(types, std::string_view{request.tags[index]}) ||
                std::find(request.tags.begin(), request.tags.begin() + static_cast<std::ptrdiff_t>(index), request.tags[index]) !=
                    request.tags.begin() + static_cast<std::ptrdiff_t>(index)) return false;
        }
        return true;
    }

    // Network worker, the only request in flight: sends it and keeps the server's answer for the card.
    void run(const Request& request, const core::CancellationToken& cancellation) {
        static constexpr std::string_view actions[]{"look", "create", "update", "remove"};
        json::Value::Object payload{{"action", std::string{actions[static_cast<int>(request.action)]}}};
        if (request.action == Action::update || request.action == Action::remove) payload.emplace_back("place_id", request.place_id);
        if (request.action == Action::create || request.action == Action::update) {
            if (!request.name.empty()) payload.emplace_back("name", request.name);
            // An empty description clears it on update and is left out on create.
            if (request.action == Action::update || !request.description.empty()) payload.emplace_back("description", request.description);
            if (request.radius) payload.emplace_back("radius", std::uint64_t{request.radius});
            json::Value::Array tags;
            for (const auto& tag : request.tags) tags.emplace_back(tag);
            payload.emplace_back("tags", std::move(tags));
        }
        auto next = PlaceReadback{};
        next.phase = PlaceReadback::Phase::failed;
        bool answered{};
        try {
            const auto outcome = client_.send_place_action(std::move(payload));
            // The server's ingress refuses a payload it cannot take (such as format characters in a name) with 422.
            if (outcome.status == client::RequestStatus::http_failure && outcome.http_status == 422) {
                answered = true;
                next.phase = PlaceReadback::Phase::refused;
                next.refusal = PlaceReadback::Refusal::bad_body;
            }
            for (const auto& line : outcome.lines) {
                const auto* status = std::get_if<protocol_native::Status>(&line.payload);
                if (outcome.status != client::RequestStatus::complete || !status) continue;
                if (status->code == "place_result" && status->place_state) {
                    answered = true;
                    apply(next, *status->place_state);
                } else if (status->code == "place_refused") {
                    answered = true;
                    next.phase = PlaceReadback::Phase::refused;
                    next.refusal = refusal(status->detail);
                }
            }
        } catch (const std::exception&) {}
        if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
        std::scoped_lock lock{mutex_};
        if (!answered || next.phase == PlaceReadback::Phase::refused) {
            // A refusal or a lost answer keeps the place shown, unless the server says it is gone, or a look found no spot
            // to read (indoors, or no position): then no place holds the player.
            settle(next.phase, next.refusal);
            if (next.refusal == PlaceReadback::Refusal::not_found || (answered && request.action == Action::look)) clear(state_);
        } else {
            next.answer = state_.answer + 1;
            state_ = std::move(next);
        }
    }

    static void apply(PlaceReadback& state, const protocol_native::PlaceState& answer) {
        using Phase = PlaceReadback::Phase;
        state.phase = answer.outcome == "found" ? Phase::found : answer.outcome == "none" ? Phase::none
            : answer.outcome == "created" ? Phase::created : answer.outcome == "updated" ? Phase::updated : Phase::removed;
        state.count = answer.count;
        state.limit = answer.limit;
        if (!answer.here) return;
        state.has_place = true;
        state.place_id = answer.here->place_id;
        state.name = answer.here->name;
        state.description = answer.here->description;
        state.tags = answer.here->tags;
        state.radius = static_cast<std::uint64_t>(answer.here->radius);
    }

    static void clear(PlaceReadback& state) {
        state.has_place = false;
        state.place_id = state.radius = 0;
        state.name.clear();
        state.description.clear();
        state.tags.clear();
    }

    [[nodiscard]] static PlaceReadback::Refusal refusal(std::string_view reason) {
        using Refusal = PlaceReadback::Refusal;
        if (reason == "interior") return Refusal::interior;
        if (reason == "no_position") return Refusal::no_position;
        if (reason == "no_game") return Refusal::no_game;
        if (reason == "name_taken") return Refusal::name_taken;
        if (reason == "limit") return Refusal::limit;
        if (reason == "not_found") return Refusal::not_found;
        if (reason == "unavailable") return Refusal::unavailable;
        return Refusal::bad_body;
    }

    client::SynthClient& client_;
    tasks::TaskLanes& network_;
    const std::atomic_bool& terminal_;
    const core::CancellationToken session_;
    mutable std::mutex mutex_;
    PlaceReadback state_{PlaceReadback::Phase::idle};
};

} // namespace synth::utilities
