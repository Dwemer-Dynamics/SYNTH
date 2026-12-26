#pragma once

#include "protocol/json.hpp"

#include <algorithm>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <exception>
#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <unordered_map>
#include <type_traits>
#include <utility>
#include <variant>
#include <vector>

// Optional game RPC (protocol v2 capability rpc.game), carried on the wake-up channel's WebSocket. The server may ask the running
// game a small closed set of questions; the client answers only methods that were registered for a feature it really has and
// fails closed (method_unavailable) for everything else. Frames: protocol/v2/schemas/rpc-frame.schema.json. Nothing here touches
// game state: a method that needs it must be registered by code that owns a thread-safe way to read it.
namespace synth::transport {

inline constexpr std::size_t maximum_rpc_frame_bytes = 16'384;
inline constexpr std::string_view rpc_schema = "synth.rpc.v1";

// The closed method list of the schema; a request for anything else is not even parsed as a request.
inline constexpr std::string_view rpc_methods[] = {"ping",        "session.info",  "inventory.player", "world.nearby_items",
                                                   "game.state",  "quests.active", "actor.inventory", "actor.perception",
                                                   "actors.positions", "bgl.letter.deliver", "actors.positions.snapshot",
                                                   "npc.travel",  "npc.say", "gesture.check", "character.spawn",
                                                   "npc.order",   "automation.state", "bgl.travel",
                                                   "narrator.cue", "bgl.letter.collect",
                                                   "bgl.encounter.observe", "bgl.encounter.apply", "bgl.encounter.loot"};

[[nodiscard]] constexpr bool is_rpc_method(std::string_view method) noexcept {
    for (const auto known : rpc_methods) if (known == method) return true;
    return false;
}

// The outcome of one request: a result object, or a closed error code (never free text).
struct RpcResult final {
    bool ok{};
    json::Value result{json::Value::Object{}};
    std::string error;

    [[nodiscard]] static RpcResult success(json::Value value) { return RpcResult{true, std::move(value), {}}; }
    [[nodiscard]] static RpcResult failure(std::string code) { return RpcResult{false, json::Value::Object{}, std::move(code)}; }
};

// `deadline` is the request's deadline_ms: a handler must answer within it, so the channel thread never waits longer.
using RpcHandler = std::function<RpcResult(std::string_view method, const json::Value& params, std::chrono::milliseconds deadline)>;

// What the channel needs to bind its connection to the session and answer requests.
struct RpcBinding final {
    std::string session_id;
    std::string token;
    RpcHandler handler;

    [[nodiscard]] bool operator==(const RpcBinding& other) const noexcept {
        return session_id == other.session_id && token == other.token;
    }
};

struct RpcRequest final {
    std::uint32_t id{};
    std::string method;
    json::Value params{json::Value::Object{}};
    std::uint32_t deadline_ms{};
};

struct RpcHelloAck final {};

[[nodiscard]] inline bool valid_rpc_token(std::string_view token) noexcept {
    if (token.size() != 64) return false;
    for (const char c : token) if (!((c >= '0' && c <= '9') || (c >= 'a' && c <= 'f'))) return false;
    return true;
}

[[nodiscard]] inline std::string rpc_hello_frame(const RpcBinding& binding) {
    return json::write(json::Value{json::Value::Object{{"schema", std::string{rpc_schema}},
                                                       {"type", "hello"},
                                                       {"session_id", binding.session_id},
                                                       {"token", binding.token}}});
}

[[nodiscard]] inline std::string rpc_response_frame(std::uint32_t id, const RpcResult& outcome) {
    json::Value::Object frame{{"schema", std::string{rpc_schema}}, {"type", "response"}, {"id", static_cast<std::uint64_t>(id)}, {"ok", outcome.ok}};
    if (outcome.ok) frame.emplace_back("result", outcome.result);
    else frame.emplace_back("error", outcome.error);
    return json::write(json::Value{std::move(frame)});
}

// Strict reading of a server frame: a hello_ack or a request. Anything else (including a hint frame) is nullopt.
[[nodiscard]] inline std::optional<std::variant<RpcHelloAck, RpcRequest>> parse_rpc_frame(std::string_view frame) noexcept {
    if (frame.empty() || frame.size() > maximum_rpc_frame_bytes) return std::nullopt;
    try {
        const auto value = json::parse(frame);
        if (!value.is_object()) return std::nullopt;
        const auto* schema = value.find("schema");
        const auto* type = value.find("type");
        if (!schema || !schema->is_string() || schema->as_string() != rpc_schema || !type || !type->is_string()) return std::nullopt;
        const auto members = value.as_object().size();
        if (type->as_string() == "hello_ack") {
            if (members != 2) return std::nullopt;
            return RpcHelloAck{};
        }
        if (type->as_string() != "request" || members != 6) return std::nullopt;
        const auto* id = value.find("id");
        const auto* method = value.find("method");
        const auto* params = value.find("params");
        const auto* deadline = value.find("deadline_ms");
        if (!id || !method || !params || !deadline || !method->is_string() || !params->is_object()) return std::nullopt;
        const auto* id_number = std::get_if<std::uint64_t>(&id->storage());
        const auto* deadline_number = std::get_if<std::uint64_t>(&deadline->storage());
        if (!id_number || *id_number < 1 || *id_number > 4'294'967'295ULL) return std::nullopt;
        if (!deadline_number || *deadline_number < 100 || *deadline_number > 10'000) return std::nullopt;
        if (!is_rpc_method(method->as_string()) || params->as_object().size() > 10) return std::nullopt;
        return RpcRequest{static_cast<std::uint32_t>(*id_number), method->as_string(), *params,
                          static_cast<std::uint32_t>(*deadline_number)};
    } catch (...) {
        return std::nullopt;
    }
}

// The methods this client really answers. A method is answerable only if code that can read its game data registered it; any
// other listed method is method_unavailable. A handler that throws is `failed`, never a crash of the channel thread.
class RpcMethodTable final {
public:
    using Method = std::function<RpcResult(const json::Value& params, std::chrono::milliseconds deadline)>;

    // Accepts a handler of (params, deadline) or, for methods that never wait, of (params) alone.
    template <class Function>
    void add(std::string name, Function function) {
        if (!is_rpc_method(name)) return;
        if constexpr (std::is_invocable_r_v<RpcResult, Function&, const json::Value&, std::chrono::milliseconds>) {
            methods_[std::move(name)] = Method{std::move(function)};
        } else {
            static_assert(std::is_invocable_r_v<RpcResult, Function&, const json::Value&>, "an RPC method takes params");
            methods_[std::move(name)] = [function = std::move(function)](const json::Value& params, std::chrono::milliseconds) {
                return function(params);
            };
        }
    }

    [[nodiscard]] RpcResult handle(std::string_view method, const json::Value& params,
                                   std::chrono::milliseconds deadline = std::chrono::milliseconds{2'000}) const {
        const auto found = methods_.find(std::string{method});
        if (found == methods_.end() || !found->second) return RpcResult::failure("method_unavailable");
        try {
            return found->second(params, deadline);
        } catch (...) {
            return RpcResult::failure("failed");
        }
    }

    // The registered method names, sorted: session.info advertises them so a server never calls what this client lacks.
    [[nodiscard]] std::vector<std::string> names() const {
        std::vector<std::string> result;
        for (const auto& entry : methods_) result.push_back(entry.first);
        std::ranges::sort(result);
        return result;
    }

    [[nodiscard]] RpcHandler handler() const {
        return [table = *this](std::string_view method, const json::Value& params, std::chrono::milliseconds deadline) {
            return table.handle(method, params, deadline);
        };
    }

private:
    std::unordered_map<std::string, Method> methods_;
};

struct SessionFacts final {
    std::string client_version;
    std::string runtime_variant;
    std::string runtime_version;
};

// Adds ping and session.info to a table that already holds every game-reading method. Both only touch immutable facts, so they
// are safe on the channel thread. session.info lists the final method set (its own name included), so it must be added last.
inline void add_session_rpc_methods(RpcMethodTable& table, SessionFacts facts) {
    table.add("ping", [](const json::Value& params) {
        if (!params.as_object().empty()) return RpcResult::failure("invalid_params");
        return RpcResult::success(json::Value::Object{{"pong", true}});
    });
    auto names = table.names();
    names.emplace_back("session.info");
    std::ranges::sort(names);
    json::Value::Array methods;
    for (auto& name : names) methods.emplace_back(std::move(name));
    table.add("session.info", [facts = std::move(facts), methods = std::move(methods)](const json::Value& params) {
        if (!params.as_object().empty()) return RpcResult::failure("invalid_params");
        return RpcResult::success(json::Value::Object{{"client_version", facts.client_version},
                                                      {"runtime_variant", facts.runtime_variant},
                                                      {"runtime_version", facts.runtime_version},
                                                      {"methods", methods}});
    });
}

// ping and session.info alone, for a session without game reads (game_rpc_reads.hpp adds those).
[[nodiscard]] inline RpcMethodTable basic_rpc_methods(SessionFacts facts) {
    RpcMethodTable table;
    add_session_rpc_methods(table, std::move(facts));
    return table;
}

}  // namespace synth::transport
