// Private candidate only. No method registration or capability advertisement.
#pragma once

#include "net/game_rpc_reads.hpp"
#include <array>
#include <mutex>

namespace synth::transport {

inline constexpr std::string_view position_snapshot_method = "actors.positions.snapshot";

// Channel thread. latest must poll the owning flat session's immutable ACK without waiting.
// Never resolve a new session by ID.
template<class Latest>
[[nodiscard]] RpcResult position_snapshot(const json::Value& params, std::chrono::milliseconds deadline,
                                         runtime::GameThreadDispatcher& dispatcher, core::CancellationToken session,
                                         Latest latest, std::function<bool()> stopping = {}) {
    using namespace game_rpc_detail;
    const auto invalid = RpcResult::failure("invalid_params");
    const auto failed = RpcResult::failure("failed");
    const auto* actors = params.find("actors");
    if (!actors || !actors->is_array() || actors->as_array().empty() ||
        actors->as_array().size() > BglPositions::MAX_ACTORS || params.as_object().size() != 7) return invalid;
    const auto clean = [](std::string_view text) {
        return std::ranges::none_of(text, [](unsigned char c) { return c < 32 || c == 127; });
    };
    for (auto key : {"request_id", "session_id", "playthrough_id", "context_request_id"}) {
        const auto* value = params.find(key);
        if (!value || !valid_scoped_id(*value)) return invalid;
        constexpr std::string_view chars = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789";
        const auto& id = value->as_string();
        if (chars.find(id.front()) == chars.npos ||
            id.find_first_not_of("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._:-") != id.npos)
            return invalid;
    }
    const auto& playthrough = params.find("playthrough_id")->as_string();
    if (playthrough == "unknown" || playthrough.starts_with("unbound:")) return invalid;
    for (auto key : {"generation", "context_sequence"}) {
        const auto* value = params.find(key);
        if (!value || !std::holds_alternative<std::uint64_t>(value->storage()) || !value->as_uint64() ||
            value->as_uint64() > core::RuntimeGeneration::maximum_wire_value) return invalid;
    }
    std::vector<BglPositions::Target> targets;
    for (const auto& actor : actors->as_array()) {
        const auto* form = actor.find("form_id");
        const auto* plugin = actor.find("origin_plugin");
        if (!form || !form->is_string() || !plugin || !plugin->is_string() || actor.as_object().size() != 2 ||
            plugin->as_string().size() <= 4 || !valid_plugin(plugin->as_string()) || !clean(plugin->as_string())) return invalid;
        const auto id = parse_hex_form(form->as_string());
        if (!id || *id == 0x14 || *id >= 0xFF000000u ||
            std::ranges::find(targets, *id, &BglPositions::Target::formId) != targets.end()) return invalid;
        targets.push_back({*id, plugin->as_string()});
    }

    const auto receipt = latest();
    if (!receipt || session.is_cancelled() || session.generation() != receipt->generation ||
        receipt->session_id != params.find("session_id")->as_string() ||
        receipt->generation.value() != params.find("generation")->as_uint64() ||
        receipt->playthrough_id != params.find("playthrough_id")->as_string() ||
        receipt->context_request_id != params.find("context_request_id")->as_string() ||
        receipt->sequence != params.find("context_sequence")->as_uint64()) return failed;
    // The session joins the channel, but a timed-out dispatcher command can outlive both.
    // Retire its borrowed poll callback before returning. Only the channel may wait.
    struct Poll {
        std::mutex mutex;
        bool closed{};
        Latest latest;
        explicit Poll(Latest fn) : latest(std::move(fn)) {}
    };
    struct Retire {
        std::shared_ptr<Poll> poll;
        ~Retire() {
            std::lock_guard lock{poll->mutex};
            poll->closed = true;
        }
    } retire{std::make_shared<Poll>(std::move(latest))};
    const auto current = [session, receipt, poll = retire.poll] {
        std::unique_lock lock{poll->mutex, std::try_to_lock};
        if (!lock || poll->closed) return false;
        return !session.is_cancelled() && !receipt->turn_owner.is_cancelled() &&
               receipt->turn_owner.generation() == receipt->generation && poll->latest() == receipt;
    };
    const auto expires = std::chrono::steady_clock::now() + deadline;
    using Read = std::optional<BglPositions::Read>;
    auto [status, read] = run_on_game_thread<Read>(dispatcher, receipt->generation,
        [session, &stopping] { return session.is_cancelled() || (stopping && stopping()); }, deadline,
        [current, receipt, targets, expires](runtime::IFalloutRuntime& runtime) -> Read {
            runtime.assert_game_thread();
            const auto ready = [&] {
                return runtime.variant() == core::RuntimeVariant::flat && runtime.generation() == receipt->generation &&
                       std::chrono::steady_clock::now() < expires && current();
            };
            if (!ready()) return {};
            auto observed = runtime.read_position_snapshot(targets);
            if (!ready() || !observed || observed->playthroughId != receipt->playthrough_id) return {};
            return observed;
        });
    if (status != GameReadStatus::ok) return read_failure(status);
    if (!read || read->samples.size() + read->missing.size() != targets.size()) return failed;
    std::array<bool, BglPositions::MAX_ACTORS> seen{};
    for (auto index : read->missing)
        if (index >= targets.size() || std::exchange(seen[index], true)) return failed;
    for (const auto& sample : read->samples) {
        auto target = std::ranges::find(targets, sample.formId, &BglPositions::Target::formId);
        if (target == targets.end() || sample.originPlugin != target->originPlugin ||
            !BglPositions::validPosition(sample) || std::exchange(seen[target - targets.begin()], true)) return failed;
        for (auto form : {&sample.cell, &sample.worldspace, &sample.location})
            if (form->formId && (form->formId >= 0xFF000000u || form->formId == 0x14 ||
                form->plugin.size() <= 4 || !valid_plugin(form->plugin) || !clean(form->plugin))) return failed;
    }
    try {
        auto result = actor_positions_result(*read, params.find("request_id")->as_string());
        if (result.find("truncated")->as_bool()) return failed;
        auto object = result.as_object();
        object.emplace_back("session_id", receipt->session_id);
        object.emplace_back("generation", receipt->generation.value());
        object.emplace_back("context_request_id", receipt->context_request_id);
        object.emplace_back("context_sequence", receipt->sequence);
        json::Value reply{std::move(object)};
        if (json::write(reply).size() > result_budget || !current() || std::chrono::steady_clock::now() >= expires)
            return failed;
        return RpcResult::success(std::move(reply));
    } catch (const json::Error&) {
        return failed;
    }
}

}  // namespace synth::transport
