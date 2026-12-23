#pragma once

#include "actions/player_confirm.hpp"
#include "client/synth_client.hpp"
#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include "core/task_lanes.hpp"
#include "protocol/json.hpp"
#include "protocol/v1_codec.hpp"

#include <atomic>
#include <chrono>
#include <cstddef>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <utility>
#include <variant>

namespace synth::client {

// In-game Hypnosis for one flat runtime session (npc.hypnosis.v1, server CharacterManager\NpcHypnosisWire):
// `/hypnosis <instruction>` rewrites the addressed NPC's core, backstory, occupation, personality, speech style and goals with the server's NPC editor
// Hypnosis, and `/hypnosis undo` puts back the profile from before the last one. The player confirms each in the Allow/Cancel
// box first; the command is never player speech or history. One request runs at a time. The last undo token lives in
// memory only, so it is lost on a load or restart; the NPC editor's profile history can still revert the change.
//
// Threads: parse and start run on the game thread with copied values; the request runs on the session's network lane,
// which the session joins before this object is destroyed. A new runtime generation is a new object.
class HypnosisCommand final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Notify = std::function<void(std::string)>;
    // Network worker, holding begin_context_turn(): publish the copied scene and return its exact binding.
    using Publish = std::function<RequestOutcome(const Snapshot&, core::CancellationToken)>;

    static constexpr std::size_t max_instruction_characters = 500;

    struct Dependencies final {
        SynthClient& client;
        tasks::TaskLanes& network;
        const std::atomic_bool& terminal;
        core::CancellationToken session;
        Publish publish;
        Notify notify;
    };

    enum class Kind { apply, undo, malformed };
    struct Command final {
        Kind kind{Kind::malformed};
        std::string instruction;
    };

    explicit HypnosisCommand(Dependencies dependencies)
        : client_{dependencies.client}, network_{dependencies.network}, terminal_{dependencies.terminal},
          session_{std::move(dependencies.session)}, publish_{std::move(dependencies.publish)},
          notify_{std::move(dependencies.notify)} {
        if (!publish_ || !notify_) throw std::invalid_argument{"hypnosis requires publication and notification sinks"};
    }

    HypnosisCommand(const HypnosisCommand&) = delete;
    HypnosisCommand& operator=(const HypnosisCommand&) = delete;

    // `/hypnosis undo`, or `/hypnosis ` and an instruction of 1 to 500 characters of UTF-8 text without control characters.
    // Anything else starting with the `/hypnosis` word is malformed; text that does not is not a command.
    [[nodiscard]] static std::optional<Command> parse(std::string_view text) {
        constexpr std::string_view space{" \t\r\n\v\f"}, token{"/hypnosis"};
        const auto begin = text.find_first_not_of(space);
        if (begin == std::string_view::npos) return std::nullopt;
        text = text.substr(begin, text.find_last_not_of(space) - begin + 1);
        if (!text.starts_with(token) || (text.size() > token.size() && space.find(text[token.size()]) == std::string_view::npos))
            return std::nullopt;
        auto rest = text.substr(token.size());
        const auto start = rest.find_first_not_of(space);
        rest = start == std::string_view::npos ? std::string_view{} : rest.substr(start);
        if (rest == "undo") return Command{Kind::undo, {}};
        if (rest.empty() || !json::detail::valid_utf8(rest)) return Command{};
        std::size_t characters{};
        for (const auto ch : rest) {
            const auto byte = static_cast<unsigned char>(ch);
            if (byte < 0x20 || byte == 0x7F) return Command{};
            if ((byte & 0xC0) != 0x80) ++characters;
        }
        if (characters > max_instruction_characters) return Command{};
        return Command{Kind::apply, std::string{rest}};
    }

    // Game thread: start one confirmed request for `actor`, the NPC an ordinary typed turn would address now. The
    // scene is published before the box opens, so the request binds to the scene the command was typed in.
    void start(Snapshot snapshot, Command command, std::optional<protocol_native::Identity> actor) {
        std::string refusal;
        if (command.kind == Kind::malformed)
            refusal = "Use /hypnosis <instruction> (up to 500 characters) or /hypnosis undo";
        else if (!client_.uses_npc_hypnosis_contract() || !actions::confirm::prompt().installed())
            refusal = "SYNTH Hypnosis is not available in this game version";
        else if (!client_.npc_hypnosis_ready() || terminal_.load(std::memory_order_acquire))
            refusal = "SYNTH Hypnosis is off. Turn on NPC Hypnosis in the server Settings";
        else if (!snapshot || snapshot->generation() != session_.generation())
            refusal = "SYNTH Hypnosis: try again";
        if (refusal.empty() && command.kind == Kind::undo) {
            std::scoped_lock lock{mutex_};
            if (!last_) refusal = "SYNTH Hypnosis: nothing to undo in this session";
            else actor = last_->actor;
        }
        if (refusal.empty() && command.kind == Kind::apply && !actor) refusal = "SYNTH Hypnosis: look at the NPC first";
        if (refusal.empty() && busy_.exchange(true, std::memory_order_acq_rel)) refusal = "SYNTH Hypnosis is already running";
        if (!refusal.empty()) { notify_(std::move(refusal)); return; }
        // Owned by the submitted task: a rejected, expired, cancelled or finished task releases the slot once.
        struct Release final {
            explicit Release(std::atomic_bool& value) noexcept : busy{value} {}
            Release(const Release&) = delete;
            Release& operator=(const Release&) = delete;
            ~Release() { busy.store(false, std::memory_order_release); }
            std::atomic_bool& busy;
        };
        auto release = std::make_shared<Release>(busy_);
        const auto accepted = network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{30}, session_,
            [this, release, snapshot = std::move(snapshot), command = std::move(command), actor = std::move(*actor)](
                const core::CancellationToken& cancellation) {
                if (!stopped(cancellation)) run(snapshot, command, actor, cancellation);
            });
        if (accepted != tasks::SubmitResult::accepted) notify_("SYNTH network queue is full; Hypnosis was not sent");
    }

    // What the chat's Hypnosis mode and Undo Hypnosis button show: whether start() would take a request now (and why
    // not), whether an undo token is held and for whom, and whether a request is running.
    struct State final {
        bool offered{};
        std::string reason;
        bool undo{};
        std::string undo_name;
        bool busy{};
        bool operator==(const State&) const = default;
    };

    // Game thread: the same checks start() makes, without the snapshot.
    [[nodiscard]] State state() const {
        State result;
        if (!client_.uses_npc_hypnosis_contract() || !actions::confirm::prompt().installed())
            result.reason = "Hypnosis is not available in this game version.";
        else if (!client_.npc_hypnosis_ready() || terminal_.load(std::memory_order_acquire))
            result.reason = "Hypnosis is off. Turn on NPC Hypnosis in the server Settings.";
        result.offered = result.reason.empty();
        result.busy = busy_.load(std::memory_order_acquire);
        std::scoped_lock lock{mutex_};
        if (last_) {
            result.undo = true;
            result.undo_name = last_->actor.display_name.empty() ? std::string{"this NPC"} : last_->actor.display_name;
        }
        return result;
    }

private:
    struct Applied final {
        protocol_native::Identity actor;
        protocol_native::NpcHypnosisUndo undo;
    };

    [[nodiscard]] bool stopped(const core::CancellationToken& cancellation) const noexcept {
        return cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire);
    }

    // Network worker, the only request in flight.
    void run(const Snapshot& snapshot, const Command& command, const protocol_native::Identity& actor,
             const core::CancellationToken& cancellation) {
        const auto undo = command.kind == Kind::undo;
        const auto name = actor.display_name.empty() ? std::string{"this NPC"} : actor.display_name;
        std::optional<protocol_native::NpcHypnosisUndo> token;
        if (undo) {
            std::scoped_lock lock{mutex_};
            if (!last_) return;
            token = last_->undo;
        }
        try {
            ContextBinding binding;
            {
                const auto context_turn = client_.begin_context_turn();
                const auto context = publish_(snapshot, cancellation);
                if (stopped(cancellation)) return;
                if (context.status != RequestStatus::complete) {
                    notify_("SYNTH Hypnosis could not publish the scene; nothing changed");
                    return;
                }
                binding = context.context_binding;
            }
            const auto answer = actions::confirm::prompt().ask(undo
                ? "Put back " + name + "'s core, backstory, occupation, personality, speech style and goals from before the last Hypnosis?"
                : "Rewrite " + name + "'s profile from this instruction?\n\n" + command.instruction,
                session_, terminal_);
            if (stopped(cancellation) || answer == actions::confirm::Answer::withdrawn) return;
            if (answer != actions::confirm::Answer::yes) { notify_("SYNTH Hypnosis cancelled; nothing changed"); return; }
            binding.cancellation = cancellation;
            const auto outcome = client_.send_npc_hypnosis(std::move(binding), [&](const protocol_native::EventContext& event) {
                return protocol_native::encode_npc_hypnosis(event, actor, command.instruction, token);
            });
            if (stopped(cancellation)) return;
            notify_(finish(outcome, undo, actor, name));
        } catch (const std::exception&) {
            if (!stopped(cancellation)) notify_("SYNTH Hypnosis could not be sent; nothing changed");
        }
    }

    // Network worker: the HUD notice for the outcome; an applied change keeps its undo token, an undo spends it.
    [[nodiscard]] std::string finish(const RequestOutcome& outcome, bool undo, const protocol_native::Identity& actor,
                                     const std::string& name) {
        const protocol_native::Status* status{};
        for (const auto& line : outcome.lines)
            if (const auto* found = std::get_if<protocol_native::Status>(&line.payload)) status = found;
        const auto result = status ? protocol_native::npc_hypnosis_result(*status) : std::nullopt;
        if (outcome.status == RequestStatus::complete && result) {
            std::scoped_lock lock{mutex_};
            if (undo) {
                last_.reset();
                return result->changed ? name + "'s Hypnosis was undone" : name + " was already as before";
            }
            if (!result->undo) return name + " is unchanged; the answer matched the current profile";
            last_ = Applied{actor, *result->undo};
            return name + " was hypnotised. /hypnosis undo puts the old profile back";
        }
        const auto code = status ? std::string_view{status->code} : std::string_view{};
        if (code == "disabled") return "SYNTH Hypnosis is off. Turn on NPC Hypnosis in the server Settings";
        if (code == "no_connector") return "SYNTH Hypnosis needs a Dynamic Profile connector in the server Settings";
        if (code == "not_found") return "SYNTH Hypnosis: " + name + " is not registered yet; talk to them first";
        if (code == "profile_locked") return "SYNTH Hypnosis: " + name + "'s profile is locked";
        if (code == "changed_meanwhile") return "SYNTH Hypnosis: " + name + "'s profile changed meanwhile; nothing was stored";
        if (code == "stale_revision") {
            std::scoped_lock lock{mutex_};
            last_.reset();
            return "SYNTH Hypnosis: " + name + "'s profile changed since; use the NPC editor's history to revert";
        }
        if (code == "not_generated") return "SYNTH Hypnosis: the model gave no usable answer; nothing was stored";
        return "SYNTH Hypnosis could not be confirmed; check the NPC in the NPC editor";
    }

    SynthClient& client_;
    tasks::TaskLanes& network_;
    const std::atomic_bool& terminal_;
    const core::CancellationToken session_;
    const Publish publish_;
    const Notify notify_;
    std::atomic_bool busy_{};
    mutable std::mutex mutex_;
    std::optional<Applied> last_;
};

}  // namespace synth::client
