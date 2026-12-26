#pragma once

#include "client/menu_bridge_codec.hpp"
#include "core/save_context.hpp"
#include "features/npcs/CharacterPlacement.h"
#include "protocol/json.hpp"

#include <atomic>
#include <chrono>
#include <memory>
#include <random>
#include <string>
#include <vector>

namespace synth::client {

// Create Character requests of one flat wheel (POST /api/v1/character/creator). Each forwarded request carries a fresh
// UUID ticket; a spawn's ticket is granted to CharacterPlacement, so the server's character.spawn may place only what this
// open menu asked for. Only the private result slots cross the network lane. Every request gets one creatorReply.
class MenuCreator final {
    using Clock = std::chrono::steady_clock;
    using Action = MenuBridgeCodec::CreatorAction;
    struct Result {
        int status{};
        std::string body;
        std::atomic_bool done{};
    };
    struct Pending {
        Action action;
        std::shared_ptr<Result> result;
        Clock::time_point deadline;
        std::string grant;
    };
    std::vector<Pending> pending_;
    core::MenuBridge::Opening wheel_{};

    // A random version 4 UUID in lowercase text.
    static std::string ticket() {
        std::random_device entropy;
        core::PlaythroughUuid bytes{};
        for (auto& byte : bytes) byte = static_cast<std::uint8_t>(entropy());
        return core::uuid_text(core::uuid_v4(bytes));
    }

public:
    // The page sends a list and a catalog together, then single edits; more waiting requests than this are answered at once.
    static constexpr std::size_t MAX_PENDING = 4;
    // A request the server has not answered by then is answered with status 0 (the HTTP call itself is shorter).
    static constexpr auto WAIT = std::chrono::seconds{12};
    // LLM character generation and in-game Papyrus spawn need more headroom than fast catalog/list reads.
    static constexpr auto LONG_WAIT = std::chrono::seconds{25};

    [[nodiscard]] static constexpr std::chrono::seconds wait_for(std::string_view operation) noexcept {
        return (operation == "spawn" || operation == "generate") ? LONG_WAIT : WAIT;
    }

    void back() {
        for (const auto& item : pending_) if (!item.grant.empty()) CharacterPlacement::get().revoke(item.grant);
        pending_.clear();
        wheel_ = {};
    }

    [[nodiscard]] bool active() const { return !pending_.empty(); }

    // True while an in-flight spawn request needs live simulation frames so Papyrus CreateCharacterByFormIds can execute.
    [[nodiscard]] bool spawning() const noexcept {
        for (const auto& item : pending_) {
            if (item.action.operation == "spawn" && !item.result->done.load(std::memory_order_acquire)) return true;
        }
        return false;
    }

    // Forwards one request, or answers it at once with status 0 when it cannot be sent.
    template<class Owner>
    void start(Owner& owner, Action action, core::MenuBridge::Opening argWheel) {
        if (argWheel != wheel_) {
            back();
            wheel_ = argWheel;
        }
        auto result = std::make_shared<Result>();
        auto id = ticket();
        const auto timeout = wait_for(action.operation);
        const auto grant = action.operation == "spawn" ? id : std::string{};
        if (!grant.empty()) CharacterPlacement::get().grant(grant);
        if (pending_.size() >= MAX_PENDING ||
            !owner.creator_request(std::move(id), action.operation, action.payload, [slot = result, grant](int argStatus, std::string argBody) {
                if (!grant.empty()) CharacterPlacement::get().revoke(grant);
                slot->status = argStatus;
                slot->body = std::move(argBody);
                slot->done.store(true, std::memory_order_release);
            })) {
            if (!grant.empty()) CharacterPlacement::get().revoke(grant);
            result->done.store(true, std::memory_order_release);
        }
        pending_.push_back({std::move(action), std::move(result), Clock::now() + timeout, grant});
    }

    // Answers every finished or expired request of the current opening.
    void poll(const MenuBridgeCodec& codec, std::vector<std::string>& replies) {
        if (pending_.empty()) return;
        if (wheel_ != codec.opening()) {
            back();
            return;
        }
        const auto now = Clock::now();
        std::erase_if(pending_, [&](Pending& item) {
            const bool done = item.result->done.load(std::memory_order_acquire);
            if (!done && now < item.deadline) return false;
            if (!item.grant.empty()) CharacterPlacement::get().revoke(item.grant);
            json::Value body{nullptr};
            const int status = done ? item.result->status : 0;
            if (done && status >= 200 && status < 500) {
                try {
                    auto parsed = json::parse(item.result->body, {262144, 9, 32768, 2048, 2048});
                    if (parsed.is_object()) body = std::move(parsed);
                } catch (const json::Error&) {}
            }
            auto reply = codec.creator_reply(item.action, body.is_null() ? 0 : status, std::move(body));
            if (!reply.empty()) replies.push_back(std::move(reply));
            return true;
        });
    }
};

}  // namespace synth::client
