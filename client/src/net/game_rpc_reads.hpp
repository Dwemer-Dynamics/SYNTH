#pragma once

#include "core/snapshot.hpp"
#include "core/quest_choices.hpp"
#include "features/bgl/BglCourierFees.h"
#include "features/bgl/BglLetterInbox.h"
#include "features/bgl/BglPositions.h"
#include "features/npcs/CharacterPlacement.h"
#include "features/npcs/NpcTravel.h"
#include "features/vision/NpcPerception.h"
#include "protocol/json.hpp"
#include "protocol/v1_codec.hpp"
#include "fallout/game_thread_dispatcher.hpp"
#include "net/game_rpc.hpp"

#include <algorithm>
#include <atomic>
#include <charconv>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <cstdio>
#include <functional>
#include <future>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <thread>
#include <utility>
#include <vector>

// Game-reading RPC methods (protocol v2 capability rpc.game; protocol/v2/README.md "Game RPC"). Every read of game state is
// queued on the game thread through GameThreadDispatcher and waited for at most the request's deadline_ms, so the channel
// thread that answers requests never blocks longer than that and wake hints keep flowing. game.state is the exception: it reads
// only what the game thread published at its last frame (GameStateProbe), so it answers even while the game is paused.
// Each result is sized to fit one 16 KiB frame; anything dropped sets `truncated`.
namespace synth::transport {

// What the game thread last saw, published once per plugin frame and read from the channel thread without waiting.
class GameStateProbe final {
public:
    using Clock = std::chrono::steady_clock;
    // A game thread that has not run the plugin's frame hook for this long is paused (load screen, pause, minimised game).
    static constexpr std::chrono::milliseconds stall_after{2'000};

    // Game thread, once per frame. `menu_open` is the game's menu mode; `dialogue_paused` is the session's own pause (a SYNTH
    // menu, or a game menu with menu pause on).
    void observe_frame(Clock::time_point now, bool menu_open, bool dialogue_paused) noexcept {
        menu_open_.store(menu_open, std::memory_order_relaxed);
        dialogue_paused_.store(dialogue_paused, std::memory_order_relaxed);
        last_frame_.store(now.time_since_epoch().count(), std::memory_order_release);
    }

    [[nodiscard]] json::Value read(Clock::time_point now) const {
        const auto stamp = last_frame_.load(std::memory_order_acquire);
        const auto menu_open = menu_open_.load(std::memory_order_relaxed);
        const auto dialogue_paused = dialogue_paused_.load(std::memory_order_relaxed);
        std::uint64_t age_ms = 4'294'967'295ULL;
        if (stamp != 0) {
            const auto age = std::chrono::duration_cast<std::chrono::milliseconds>(now - Clock::time_point{Clock::duration{stamp}});
            age_ms = std::min<std::uint64_t>(age.count() < 0 ? 0 : static_cast<std::uint64_t>(age.count()), 4'294'967'295ULL);
        }
        const auto paused = stamp == 0 || menu_open || dialogue_paused ||
                            age_ms >= static_cast<std::uint64_t>(stall_after.count());
        return json::Value{json::Value::Object{{"state", paused ? "paused" : "running"},
                                               {"menu_open", menu_open},
                                               {"frame_age_ms", age_ms}}};
    }

private:
    std::atomic<Clock::rep> last_frame_{0};
    std::atomic_bool menu_open_{false};
    std::atomic_bool dialogue_paused_{false};
};

enum class GameRead : unsigned char { scene, player_inventory, actor, perception };
enum class GameReadStatus : unsigned char { ok, busy, failed };

struct GameReadOutcome final {
    GameReadStatus status{GameReadStatus::failed};
    std::shared_ptr<const core::RuntimeSnapshot> snapshot;
    std::optional<NpcPerception::Scan> perception;  // GameRead::perception only; the snapshot is then empty.
};

// One fresh copied capture taken on the game thread, or busy/failed. `actor_form_id` is used only by GameRead::actor and
// GameRead::perception.
using GameReader = std::function<GameReadOutcome(GameRead read, std::uint32_t actor_form_id, std::chrono::milliseconds deadline)>;

namespace game_rpc_detail {

// Runs `capture` as a dispatcher command on the game thread and waits for it until a little before `deadline`. A command
// not run in time (the game thread is busy or paused) is busy; a stale generation, a stopped dispatcher, a stopping session
// or a capture that threw is failed (a throwing capture yields `Value{}`). A late capture is dropped.
template <class Value, class Capture>
[[nodiscard]] std::pair<GameReadStatus, Value> run_on_game_thread(runtime::GameThreadDispatcher& dispatcher,
                                                                 core::RuntimeGeneration generation,
                                                                 const std::function<bool()>& stopping,
                                                                 std::chrono::milliseconds deadline, Capture capture,
                                                                 std::string creatorTicket = {}) {
    const auto started = std::chrono::steady_clock::now();
    // Answer a little before the server's own deadline so the response is not dropped as late.
    const auto margin = std::min(std::chrono::milliseconds{50}, deadline / 10);
    const auto until = started + deadline - margin;
    if (stopping && stopping()) return {GameReadStatus::failed, Value{}};
    auto promise = std::make_shared<std::promise<Value>>();
    auto future = promise->get_future();
    // A creator callback can mutate the world. Either cancel it before it starts, or collect its
    // synchronous dispatch receipt. No game thread ever waits here for a script to return.
    auto pending = creatorTicket.empty() ? nullptr : std::make_shared<std::atomic_bool>(true);
    runtime::DispatchResult dispatch{};
    try {
        dispatch = dispatcher.try_enqueue(generation, [promise, capture = std::move(capture), pending, until, stopping,
                                                       ticket = std::move(creatorTicket)](runtime::IFalloutRuntime& fallout) {
            Value captured{};
            try {
                if (!pending || (pending->exchange(false) && !(stopping && stopping()) &&
                                 CharacterPlacement::get().owns(ticket) && std::chrono::steady_clock::now() < until)) {
                    captured = capture(fallout);
                }
            } catch (...) {
                captured = Value{};
            }
            promise->set_value(std::move(captured));
        });
    } catch (...) {
        return {GameReadStatus::failed, Value{}};
    }
    if (dispatch == runtime::DispatchResult::saturated) return {GameReadStatus::busy, Value{}};
    if (dispatch != runtime::DispatchResult::accepted) return {GameReadStatus::failed, Value{}};
    while (future.wait_for(std::chrono::milliseconds{10}) != std::future_status::ready) {
        const bool stop = stopping && stopping();
        if (stop || std::chrono::steady_clock::now() >= until) {
            if (pending && !pending->exchange(false)) continue;
            return {stop ? GameReadStatus::failed : GameReadStatus::busy, Value{}};
        }
    }
    return {GameReadStatus::ok, future.get()};
}

}  // namespace game_rpc_detail

// The reader the plugin uses: the capture runs as a dispatcher command on the game thread, and this thread waits for it
// until a little before the request's deadline (game_rpc_detail::run_on_game_thread).
[[nodiscard]] inline GameReader dispatched_game_reader(runtime::GameThreadDispatcher& dispatcher,
                                                       std::function<core::RuntimeGeneration()> generation,
                                                       std::function<bool()> stopping,
                                                       core::RuntimeVariant variant) {
    return [&dispatcher, generation = std::move(generation), stopping = std::move(stopping), variant](
               GameRead read, std::uint32_t actor_form_id, std::chrono::milliseconds deadline) -> GameReadOutcome {
        struct Captured final {
            std::shared_ptr<const core::RuntimeSnapshot> snapshot;
            std::optional<NpcPerception::Scan> perception;
        };
        auto [status, captured] = game_rpc_detail::run_on_game_thread<Captured>(
            dispatcher, generation(), stopping, deadline, [read, actor_form_id, variant](runtime::IFalloutRuntime& fallout) {
                Captured result;
                const auto now = core::SnapshotClock::now();
                if (read == GameRead::perception) {
                    result.perception = fallout.scan_perception(actor_form_id);
                } else if (read == GameRead::player_inventory) {
                    // Flat has an isolated inventory capture; VR reads the player (32-item cap) with its ordinary capture.
                    result.snapshot = fallout.capture_snapshot(now, variant == core::RuntimeVariant::flat
                                                                        ? runtime::RuntimeCapturePurpose::player_inventory
                                                                        : runtime::RuntimeCapturePurpose::dialogue);
                } else {
                    result.snapshot = fallout.capture_snapshot(now, runtime::RuntimeCapturePurpose::dialogue);
                    if (read == GameRead::actor && result.snapshot)
                        result.snapshot = fallout.enrich_actor_snapshot(result.snapshot, actor_form_id);
                }
                return result;
            });
        if (status != GameReadStatus::ok) return {status, nullptr};
        if (read == GameRead::perception) {
            if (!captured.perception) return {GameReadStatus::failed, nullptr};
            return {GameReadStatus::ok, nullptr, std::move(captured.perception)};
        }
        if (!captured.snapshot) return {GameReadStatus::failed, nullptr};
        return {GameReadStatus::ok, std::move(captured.snapshot)};
    };
}

// One actors.positions read on the game thread, or busy/failed with no read.
struct PositionsOutcome final {
    GameReadStatus status{GameReadStatus::failed};
    std::optional<BglPositions::Read> read;
};
using PositionsReader = std::function<PositionsOutcome(std::vector<BglPositions::Target> targets, std::chrono::milliseconds deadline)>;

// The positions reader the flat plugin uses; it waits like dispatched_game_reader.
[[nodiscard]] inline PositionsReader dispatched_positions_reader(runtime::GameThreadDispatcher& dispatcher,
                                                                 std::function<core::RuntimeGeneration()> generation,
                                                                 std::function<bool()> stopping) {
    return [&dispatcher, generation = std::move(generation), stopping = std::move(stopping)](
               std::vector<BglPositions::Target> targets, std::chrono::milliseconds deadline) -> PositionsOutcome {
        auto [status, read] = game_rpc_detail::run_on_game_thread<std::optional<BglPositions::Read>>(
            dispatcher, generation(), stopping, deadline, [targets = std::move(targets)](runtime::IFalloutRuntime& fallout) {
                const auto expected = targets.empty() ? 0 : targets.front().merchantGeneration;
                if (expected && fallout.generation().value() != expected) return std::optional<BglPositions::Read>{};
                auto result = fallout.read_actor_positions(targets);
                if (expected && fallout.generation().value() != expected) result.reset();
                return result;
            });
        if (status != GameReadStatus::ok) return {status, std::nullopt};
        if (!read) return {GameReadStatus::failed, std::nullopt};
        return {GameReadStatus::ok, std::move(read)};
    };
}

// NPC editor (npc.travel, npc.say; flat only): the game-thread step of a move, and the hand-over of one line.
using NpcTravelStarter = std::function<std::pair<GameReadStatus, std::optional<NpcTravel::Start>>(NpcTravel::Request,
                                                                                               std::chrono::milliseconds)>;
using NpcSayer = std::function<std::pair<GameReadStatus, bool>(NpcTravel::Request, std::string, std::chrono::milliseconds)>;

// The plugin's NPC editor runners: each runs its step as a dispatcher command on the game thread, waited for like a read.
[[nodiscard]] inline NpcTravelStarter dispatched_npc_travel(runtime::GameThreadDispatcher& dispatcher,
                                                            std::function<core::RuntimeGeneration()> generation,
                                                            std::function<bool()> stopping) {
    return [&dispatcher, generation = std::move(generation), stopping = std::move(stopping)](
               NpcTravel::Request request, std::chrono::milliseconds deadline) {
        const auto current = generation();
        if (request.expectedGeneration && request.expectedGeneration != current.value())
            return std::pair{GameReadStatus::failed, std::optional<NpcTravel::Start>{}};
        return game_rpc_detail::run_on_game_thread<std::optional<NpcTravel::Start>>(
            dispatcher, current, stopping, deadline,
            [request = std::move(request)](runtime::IFalloutRuntime& fallout) { return fallout.start_npc_travel(request); });
    };
}

[[nodiscard]] inline NpcSayer dispatched_npc_say(runtime::GameThreadDispatcher& dispatcher,
                                                 std::function<core::RuntimeGeneration()> generation,
                                                 std::function<bool()> stopping) {
    return [&dispatcher, generation = std::move(generation), stopping = std::move(stopping)](
               NpcTravel::Request request, std::string text, std::chrono::milliseconds deadline) {
        const auto current = generation();
        if (request.expectedGeneration && request.expectedGeneration != current.value())
            return std::pair{GameReadStatus::failed, false};
        return game_rpc_detail::run_on_game_thread<bool>(
            dispatcher, current, stopping, deadline,
            [request = std::move(request), text = std::move(text)](runtime::IFalloutRuntime& fallout) {
                return fallout.npc_say(request, text);
            });
    };
}

// The imported gesture check (gesture.check; flat only): one state per local FormID of the plugin.
using GestureChecker = std::function<std::pair<GameReadStatus, std::optional<std::vector<std::string_view>>>(
    std::string plugin, std::vector<std::uint32_t> local_ids, std::chrono::milliseconds deadline)>;

[[nodiscard]] inline GestureChecker dispatched_gesture_check(runtime::GameThreadDispatcher& dispatcher,
                                                             std::function<core::RuntimeGeneration()> generation,
                                                             std::function<bool()> stopping) {
    return [&dispatcher, generation = std::move(generation), stopping = std::move(stopping)](
               std::string plugin, std::vector<std::uint32_t> local_ids, std::chrono::milliseconds deadline) {
        return game_rpc_detail::run_on_game_thread<std::optional<std::vector<std::string_view>>>(
            dispatcher, generation(), stopping, deadline,
            [plugin = std::move(plugin), local_ids = std::move(local_ids)](runtime::IFalloutRuntime& fallout) {
                return fallout.check_gestures(plugin, local_ids);
            });
    };
}

// Create Character (character.spawn; flat only): the game-thread step that starts a placement, the step that names the
// placed actor, gives its items and applies disposition, and the step that requests travel afterwards.
struct CharacterSpawner final {
    std::function<std::pair<GameReadStatus, CharacterPlacement::Start>(CharacterPlacement::Request, std::chrono::milliseconds)> start;
    std::function<std::pair<GameReadStatus, std::optional<CharacterPlacement::Receipt>>(CharacterPlacement::Request, std::uint32_t, bool,
                                                                                        std::chrono::milliseconds)> finish;
    std::function<std::pair<GameReadStatus, std::optional<std::string>>(const CharacterPlacement::Request&, std::uint32_t,
                                                                        std::chrono::milliseconds)> start_travel;
    [[nodiscard]] explicit operator bool() const noexcept { return start && finish; }
};

[[nodiscard]] inline CharacterSpawner dispatched_character_spawn(runtime::GameThreadDispatcher& dispatcher,
                                                                 std::function<core::RuntimeGeneration()> generation,
                                                                 std::function<bool()> stopping) {
    CharacterSpawner spawner;
    spawner.start = [&dispatcher, generation, stopping](CharacterPlacement::Request request, std::chrono::milliseconds deadline) {
        const auto ticket = request.requestId;
        auto [status, start] = game_rpc_detail::run_on_game_thread<std::optional<CharacterPlacement::Start>>(
            dispatcher, generation(), stopping, deadline, [request = std::move(request)](runtime::IFalloutRuntime& fallout) {
                return std::optional<CharacterPlacement::Start>{fallout.start_character_spawn(request)};
            }, ticket);
        return std::pair{status, start.value_or(CharacterPlacement::Start{0, {}, "failed"})};
    };
    spawner.finish = [&dispatcher, generation, stopping](CharacterPlacement::Request request, std::uint32_t actor, bool repeated,
                                                         std::chrono::milliseconds deadline) {
        const auto ticket = request.requestId;
        return game_rpc_detail::run_on_game_thread<std::optional<CharacterPlacement::Receipt>>(
            dispatcher, generation(), stopping, deadline,
            [request = std::move(request), actor, repeated](runtime::IFalloutRuntime& fallout) {
                return fallout.finish_character_spawn(request, actor, repeated);
            }, ticket);
    };
    spawner.start_travel = [&dispatcher, generation, stopping](const CharacterPlacement::Request& request, std::uint32_t actor,
                                                               std::chrono::milliseconds deadline) {
        return game_rpc_detail::run_on_game_thread<std::optional<std::string>>(
            dispatcher, generation(), stopping, deadline,
            [actor, key = request.creationKey, destination = request.destination](runtime::IFalloutRuntime& fallout) {
                if (!destination || CharacterPlacement::get().placed(key) != actor) {
                    return std::optional<std::string>{};
                }
                return fallout.start_character_travel(actor, *destination);
            }, request.requestId);
    };
    return spawner;
}

#if !defined(SYNTH_WITH_F4SEVR)
// Background Life combat encounters & loot (bgl.encounter.{observe,apply,loot}; strictly flat only).
using BglEncounterRunner = std::function<std::pair<GameReadStatus, std::optional<runtime::IFalloutRuntime::BglEncounterOutcome>>(
    std::string_view method, const json::Value& params, std::chrono::milliseconds deadline)>;

[[nodiscard]] inline BglEncounterRunner dispatched_bgl_encounters(runtime::GameThreadDispatcher& dispatcher,
                                                                  std::function<core::RuntimeGeneration()> generation,
                                                                  std::function<bool()> stopping) {
    return [&dispatcher, generation = std::move(generation), stopping = std::move(stopping)](
               std::string_view method, const json::Value& params, std::chrono::milliseconds deadline) {
        return game_rpc_detail::run_on_game_thread<std::optional<runtime::IFalloutRuntime::BglEncounterOutcome>>(
            dispatcher, generation(), stopping, deadline,
            [method = std::string{method}, params](runtime::IFalloutRuntime& fallout) {
                return fallout.run_bgl_encounter(method, params);
            });
    };
}
#endif

namespace game_rpc_detail {

// The response frame around a result: {"schema":"synth.rpc.v1","type":"response","id":4294967295,"ok":true,"result":...}.
inline constexpr std::size_t frame_overhead = 96;
inline constexpr std::size_t result_budget = maximum_rpc_frame_bytes - frame_overhead;
inline constexpr std::uint32_t caps_form_id = 0x0000000F;

[[nodiscard]] inline std::string hex_form(std::uint32_t form_id) {
    char text[11]{};
    std::snprintf(text, sizeof(text), "0x%08X", form_id);
    return text;
}

[[nodiscard]] inline std::optional<std::uint32_t> parse_hex_form(std::string_view text) noexcept {
    if (text.size() != 10 || !text.starts_with("0x")) return std::nullopt;
    std::uint32_t value{};
    for (const char c : text.substr(2)) {
        value <<= 4;
        if (c >= '0' && c <= '9') value |= static_cast<std::uint32_t>(c - '0');
        else if (c >= 'A' && c <= 'F') value |= static_cast<std::uint32_t>(c - 'A' + 10);
        else return std::nullopt;
    }
    if (value == 0) return std::nullopt;
    return value;
}

[[nodiscard]] inline bool valid_plugin(std::string_view plugin) noexcept {
    return !plugin.empty() && plugin.size() <= 255 && plugin.find_first_of("/\\") == std::string_view::npos &&
           (plugin.ends_with(".esm") || plugin.ends_with(".esp") || plugin.ends_with(".esl"));
}

// Dropping rows can lower a complete observation to partial; it never raises one.
[[nodiscard]] inline std::string kept_observation(std::string_view observation, bool cut) {
    return observation == "complete" && cut ? std::string{"partial"} : std::string{observation};
}

[[nodiscard]] inline bool valid_scoped_id(const json::Value& value) noexcept {
    return value.is_string() && !value.as_string().empty() && value.as_string().size() <= 128;
}

[[nodiscard]] inline bool same_plugin(std::string_view left, std::string_view right) noexcept {
    return left.size() == right.size() && std::equal(left.begin(), left.end(), right.begin(), [](char a, char b) {
               const auto lower = [](char c) { return c >= 'A' && c <= 'Z' ? static_cast<char>(c - 'A' + 'a') : c; };
               return lower(a) == lower(b);
           });
}

// Returns the members of `params` only when every key is one of `allowed`; unknown keys are refused, never dropped.
[[nodiscard]] inline bool only_keys(const json::Value& params, std::initializer_list<std::string_view> allowed) {
    for (const auto& [key, value] : params.as_object()) {
        if (std::ranges::find(allowed, std::string_view{key}) == allowed.end()) return false;
    }
    return true;
}

// Builds `make(rows)` with the longest prefix of `rows` that fits the frame budget; `truncated` turns true when any row was
// dropped. Rows are measured one by one first, so a 512-item inventory is not re-encoded once per dropped item.
template <class Make>
[[nodiscard]] json::Value fit(json::Value::Array rows, bool truncated, Make make) {
    std::size_t fixed = json::write(make(json::Value::Array{}, true)).size();
    std::size_t used = fixed;
    std::size_t keep = 0;
    for (const auto& row : rows) {
        const auto size = json::write(row).size() + 1;
        if (used + size > result_budget) break;
        used += size;
        ++keep;
    }
    if (keep < rows.size()) {
        rows.resize(keep);
        truncated = true;
    }
    for (;;) {
        auto value = make(rows, truncated);
        if (json::write(value).size() <= result_budget || rows.empty()) return value;
        rows.pop_back();
        truncated = true;
    }
}

[[nodiscard]] inline json::Value::Array inventory_rows(const std::vector<core::InventoryItemSnapshot>& items, std::size_t limit,
                                                       bool& truncated) {
    json::Value::Array rows;
    for (const auto& item : items) {
        if (rows.size() == limit) {
            truncated = true;
            break;
        }
        rows.emplace_back(json::Value::Object{{"form_id", hex_form(item.form_id)},
                                              {"origin_plugin", item.origin_plugin},
                                              {"display_name", item.display_name},
                                              {"count", static_cast<std::uint64_t>(item.count)},
                                              {"value", static_cast<std::int64_t>(item.value)},
                                              {"weight", item.weight},
                                              {"form_type", static_cast<std::uint64_t>(item.form_type)},
                                              {"equipped", item.equipped}});
    }
    return rows;
}

[[nodiscard]] inline std::optional<std::uint64_t> observed_caps(const std::vector<core::InventoryItemSnapshot>& items) {
    for (const auto& item : items) {
        if (item.form_id == caps_form_id && same_plugin(item.origin_plugin, "Fallout4.esm")) return item.count;
    }
    return std::nullopt;
}

// Inventory body shared by inventory.player and actor.inventory: items, observation, caps and truncation.
[[nodiscard]] inline json::Value inventory_result(const core::ActorSnapshot& actor, std::size_t limit,
                                                  json::Value::Object head, json::Value::Object tail) {
    const auto& observation = actor.inventory_observation();
    const auto observed = observation == "complete" || observation == "partial";
    bool truncated = observation == "partial";
    auto rows = observed ? inventory_rows(actor.inventory(), limit, truncated) : json::Value::Array{};
    const auto caps = observed ? observed_caps(actor.inventory()) : std::nullopt;
    const auto quality = observed ? observation : std::string{"unavailable"};
    return fit(std::move(rows), truncated, [&](json::Value::Array items, bool cut) {
        auto object = head;
        object.emplace_back("items", std::move(items));
        object.emplace_back("inventory_observation", kept_observation(quality, cut));
        if (caps) object.emplace_back("caps", *caps);
        object.emplace_back("truncated", cut);
        for (const auto& member : tail) object.push_back(member);
        return json::Value{std::move(object)};
    });
}

}  // namespace game_rpc_detail

// The inventory.player result from a fresh capture. VR keeps its native 32-item limit; flat allows 512 before the frame cap.
[[nodiscard]] inline json::Value player_inventory_result(const core::RuntimeSnapshot& snapshot) {
    const auto limit = snapshot.variant() == core::RuntimeVariant::vr ? std::size_t{32} : std::size_t{512};
    return game_rpc_detail::inventory_result(snapshot.player(), limit, {}, {});
}

// The actor.inventory result for the exact actor, or nullopt when that actor (form, plugin and playthrough) is not in the capture.
[[nodiscard]] inline std::optional<json::Value> actor_inventory_result(const core::RuntimeSnapshot& snapshot, std::uint32_t form_id,
                                                                       std::string_view origin_plugin,
                                                                       std::string_view playthrough_id,
                                                                       const std::optional<std::string>& request_id) {
    const core::ActorSnapshot* found{};
    const auto matches = [&](const core::ActorSnapshot& actor) {
        return actor.form_id() == form_id && game_rpc_detail::same_plugin(actor.origin_plugin(), origin_plugin) &&
               actor.playthrough_id() == playthrough_id;
    };
    if (matches(snapshot.player())) found = &snapshot.player();
    for (const auto& actor : snapshot.actors()) {
        if (found == nullptr && matches(actor)) found = &actor;
    }
    if (found == nullptr) return std::nullopt;
    json::Value::Object identity{{"form_id", game_rpc_detail::hex_form(found->form_id())},
                                 {"origin_plugin", found->origin_plugin()},
                                 {"playthrough_id", found->playthrough_id()}};
    if (!found->name().empty() && found->name().size() <= 255) identity.emplace_back("display_name", found->name());
    json::Value::Object tail;
    if (request_id) tail.emplace_back("request_id", *request_id);
    const auto limit = snapshot.variant() == core::RuntimeVariant::vr ? std::size_t{32} : std::size_t{512};
    return game_rpc_detail::inventory_result(*found, limit, {{"actor", json::Value{std::move(identity)}}}, std::move(tail));
}

// The actor.perception result for the exact NPC, or nullopt when the scan is of another actor (plugin or playthrough).
[[nodiscard]] inline std::optional<json::Value> actor_perception_result(const NpcPerception::Scan& scan,
                                                                        std::string_view origin_plugin,
                                                                        std::string_view playthrough_id,
                                                                        const std::optional<std::string>& request_id) {
    if (!game_rpc_detail::same_plugin(scan.originPlugin, origin_plugin) || scan.playthroughId != playthrough_id) return std::nullopt;
    json::Value::Object identity{{"form_id", game_rpc_detail::hex_form(scan.formId)},
                                 {"origin_plugin", scan.originPlugin},
                                 {"playthrough_id", scan.playthroughId}};
    if (!scan.displayName.empty() && scan.displayName.size() <= 255) identity.emplace_back("display_name", scan.displayName);
    json::Value::Array rows;
    for (const auto& tag : scan.tags) {
        if (rows.size() == NpcPerception::MAX_TAGS) break;
        json::Value::Array flags;
        for (const auto& flag : tag.flags) flags.emplace_back(flag);
        json::Value::Object row{{"kind", tag.kind},
                                {"display_name", tag.displayName},
                                {"bearing", tag.bearing},
                                {"distance", std::clamp(tag.distance, 0.0, 8192.0)},
                                {"height", tag.height},
                                {"flags", std::move(flags)}};
        if (tag.formId != 0 && game_rpc_detail::valid_plugin(tag.originPlugin)) {
            row.emplace_back("form_id", game_rpc_detail::hex_form(tag.formId));
            row.emplace_back("origin_plugin", tag.originPlugin);
        }
        rows.emplace_back(std::move(row));
    }
    const auto truncated = scan.truncated || rows.size() < scan.tags.size();
    return game_rpc_detail::fit(std::move(rows), truncated, [&](json::Value::Array tags, bool cut) {
        json::Value::Object object{{"actor", json::Value{identity}},
                                   {"tags", std::move(tags)},
                                   {"perception_observation", scan.partial || cut ? "partial" : "complete"},
                                   {"fov_degrees", static_cast<std::uint64_t>(scan.fovDegrees)},
                                   {"range", scan.range},
                                   {"truncated", cut}};
        if (request_id) object.emplace_back("request_id", *request_id);
        return json::Value{std::move(object)};
    });
}

// The world.nearby_items result: items within `radius` (game units), nearest first as captured, at most `limit`.
[[nodiscard]] inline json::Value nearby_items_result(const core::RuntimeSnapshot& snapshot, std::optional<double> radius,
                                                     std::size_t limit) {
    bool truncated = false;
    json::Value::Array rows;
    for (const auto& item : snapshot.nearby_items()) {
        if (radius && item.distance > *radius) continue;
        if (rows.size() == limit) {
            truncated = true;
            break;
        }
        rows.emplace_back(json::Value::Object{{"reference_id", game_rpc_detail::hex_form(item.reference_id)},
                                              {"base_form_id", game_rpc_detail::hex_form(item.base_form_id)},
                                              {"base_origin_plugin", item.base_origin_plugin},
                                              {"display_name", item.display_name},
                                              {"distance", item.distance},
                                              {"count", static_cast<std::uint64_t>(item.count)},
                                              {"value", static_cast<std::int64_t>(item.value)},
                                              {"weight", item.weight},
                                              {"stealing", item.stealing},
                                              {"looking_at", item.looking_at},
                                              {"held", item.held}});
    }
    const auto observation = snapshot.nearby_items_observation();
    return game_rpc_detail::fit(std::move(rows), truncated, [&](json::Value::Array items, bool cut) {
        return json::Value{json::Value::Object{
            {"items", std::move(items)},
            {"nearby_items_observation", game_rpc_detail::kept_observation(observation, cut)},
            {"truncated", cut}}};
    });
}

// The quests.active result, echoing the session, playthrough and request ids.
[[nodiscard]] inline json::Value active_quests_result(const core::RuntimeSnapshot& snapshot, std::string_view session_id,
                                                      const std::optional<std::string>& request_id, bool include_tracking) {
    json::Value::Array rows;
    for (const auto& quest : snapshot.active_quests()) {
        rows.push_back(protocol_native::quest_state_value({game_rpc_detail::hex_form(quest.form_id), quest.origin_plugin,
                                                           quest.display_name, quest.editor_id, quest.current_stage,
                                                           quest.active_objectives, quest.objectives,
                                                           quest.objectives_observation, quest.tracked},
                                                          include_tracking));
    }
    bool truncated = snapshot.active_quests_observation() == "partial";
    if (rows.size() > 64) {
        rows.resize(64);
        truncated = true;
    }
    const auto observation = snapshot.active_quests_observation();
    return game_rpc_detail::fit(std::move(rows), truncated, [&](json::Value::Array quests, bool cut) {
        json::Value::Object object{{"session_id", std::string{session_id}}, {"playthrough_id", snapshot.player().playthrough_id()}};
        object.emplace_back("generation", snapshot.generation().value());
        if (request_id) object.emplace_back("request_id", *request_id);
        object.emplace_back("quests", std::move(quests));
        object.emplace_back("active_quests_observation", game_rpc_detail::kept_observation(observation, cut));
        object.emplace_back("truncated", cut);
        return json::Value{std::move(object)};
    });
}

// The actors.positions result: one sample per NPC found, the request indexes of those not found, and the echoed ids.
[[nodiscard]] inline json::Value actor_positions_result(const BglPositions::Read& read, const std::optional<std::string>& request_id) {
    using namespace game_rpc_detail;
    const auto add_form = [](json::Value::Object& row, std::string_view prefix, const BglPositions::Form& form) {
        if (form.formId == 0 || !valid_plugin(form.plugin)) return;
        row.emplace_back(std::string{prefix} + "_form_id", hex_form(form.formId));
        row.emplace_back(std::string{prefix} + "_plugin", form.plugin);
        if (!form.name.empty()) row.emplace_back(std::string{prefix} + "_name", form.name);
    };
    json::Value::Array rows;
    for (const auto& sample : read.samples) {
        if (rows.size() == BglPositions::MAX_ACTORS) break;
        json::Value::Object row{{"form_id", hex_form(sample.formId)},
                                {"origin_plugin", sample.originPlugin},
                                {"loaded", sample.loaded},
                                {"interior", sample.interior},
                                {"dead", sample.dead},
                                {"x", sample.x},
                                {"y", sample.y},
                                {"z", sample.z}};
        add_form(row, "cell", sample.cell);
        add_form(row, "worldspace", sample.worldspace);
        add_form(row, "location", sample.location);
        if (!sample.merchantStacks.empty()) {
            json::Value::Array stacks;
            for (const auto& stack : sample.merchantStacks) {
                json::Value::Object item{{"name", stack.name}, {"count", static_cast<std::uint64_t>(stack.count)}};
                if (stack.value > 0) item.emplace_back("base_value", static_cast<std::uint64_t>(stack.value));
                stacks.emplace_back(std::move(item));
            }
            row.emplace_back("merchant_stacks", std::move(stacks));
        }
        if (sample.restock.has_value()) {
            row.emplace_back("restock", *sample.restock);
        }
        rows.emplace_back(std::move(row));
    }
    json::Value::Array missing;
    for (const auto index : read.missing) {
        if (missing.size() == BglPositions::MAX_ACTORS) break;
        missing.emplace_back(static_cast<std::uint64_t>(index));
    }
    return fit(std::move(rows), false, [&](json::Value::Array positions, bool cut) {
        json::Value::Object object{{"playthrough_id", read.playthroughId}};
        if (request_id) object.emplace_back("request_id", *request_id);
        object.emplace_back("positions", std::move(positions));
        object.emplace_back("missing", missing);
        if (read.restock.has_value()) object.emplace_back("restock", *read.restock);
        object.emplace_back("truncated", cut);
        return json::Value{std::move(object)};
    });
}

// What the game-reading methods need from the session.
struct GameRpcReads final {
    std::string session_id;
    GameReader reader;                       // Empty: no game-state read is registered.
    const GameStateProbe* state{};           // Null: game.state is not registered.
    std::function<bool()> quest_tracking;    // Whether quest tracking is negotiated, for the `tracked` member.
    bool perception{};                       // Whether actor.perception is offered (flat only; VR has no scan).
    PositionsReader positions;               // Empty: actors.positions is not offered (flat only; VR has no reader).
    bool letters{};                          // Whether bgl.letter.deliver and .collect are offered (flat only; VR has no message box yet).
    NpcTravelStarter travel;                 // Empty: npc.travel is not offered (flat only; VR moves no one).
    NpcSayer say;                            // Empty: npc.say is not offered (flat only, like npc.travel).
    GestureChecker gestures;                 // Empty: gesture.check is not offered (flat only; VR plays no gesture).
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR) && defined(SYNTH_FLAT_POSITION_FIXTURE) && SYNTH_FLAT_POSITION_FIXTURE == 1
    RpcMethodTable::Method snapshot{};
#endif
    CharacterSpawner spawn{};                // Empty: character.spawn is not offered (flat only; VR places no one).
    RpcMethodTable::Method order{};          // Empty: npc.order is not offered (flat only; client/automation_rpc.hpp).
    RpcMethodTable::Method automation{};     // Empty: automation.state is not offered (flat only; client/automation_rpc.hpp).
    RpcMethodTable::Method cue{};            // Empty: narrator.cue is not offered (flat only; client/automation_rpc.hpp).
#if !defined(SYNTH_WITH_F4SEVR)
    BglEncounterRunner encounters{};         // Empty: bgl.encounter.* are not offered (flat only; VR returns method_unavailable).
#endif
};

namespace game_rpc_detail {

[[nodiscard]] inline RpcResult read_failure(GameReadStatus status) {
    return RpcResult::failure(status == GameReadStatus::busy ? "busy" : "failed");
}

[[nodiscard]] inline std::optional<std::string> request_id(const json::Value& params) {
    const auto* value = params.find("request_id");
    if (value == nullptr) return std::nullopt;
    return value->as_string();
}

// A bgl.letter.deliver text: a non-blank string of at most `max` UTF-8 characters and `max_bytes` bytes.
[[nodiscard]] inline bool valid_letter_text(const json::Value* value, std::size_t max, std::size_t max_bytes) {
    if (value == nullptr || !value->is_string()) return false;
    const auto& text = value->as_string();
    if (text.size() > max_bytes || text.find_first_not_of(" \t\r\n") == std::string::npos) return false;
    const auto characters = std::ranges::count_if(text, [](char c) { return (static_cast<unsigned char>(c) & 0xC0) != 0x80; });
    return static_cast<std::size_t>(characters) <= max;
}

// The NPC editor's request: exactly the playthrough, the session, the request id, the NPC (form id and plugin) and `extra`
// (and `second`, when named), for this session. Nothing for anything else, the player or a form created in the save (0xFF......).
[[nodiscard]] inline std::optional<NpcTravel::Request> npc_editor_request(const json::Value& params, std::string_view session,
                                                                          std::string_view extra,
                                                                          std::string_view second = {}) {
    const auto* expected = params.find("errand_generation");
    if (expected && (!std::holds_alternative<std::uint64_t>(expected->storage()) || !expected->as_uint64() ||
                     expected->as_uint64() > core::RuntimeGeneration::maximum_wire_value))
        return std::nullopt;
    if (params.as_object().size() != (expected ? 7u : 6u) + (second.empty() ? 0u : 1u) ||
        !only_keys(params, {"playthrough_id", "session_id", "request_id", "form_id", "origin_plugin", extra, "errand_generation",
                            second.empty() ? extra : second}))
        return std::nullopt;
    const auto* playthrough = params.find("playthrough_id");
    const auto* session_id = params.find("session_id");
    const auto* request = params.find("request_id");
    const auto* form = params.find("form_id");
    const auto* plugin = params.find("origin_plugin");
    if (!playthrough || !valid_scoped_id(*playthrough) || !session_id || !valid_scoped_id(*session_id) || !request ||
        !valid_scoped_id(*request) || !form || !form->is_string() || !plugin || !plugin->is_string() ||
        !valid_plugin(plugin->as_string()) || session_id->as_string() != session)
        return std::nullopt;
    const auto form_id = parse_hex_form(form->as_string());
    if (!form_id || *form_id == 0x14 || (*form_id >> 24) == 0xFF) return std::nullopt;
    return NpcTravel::Request{*form_id, plugin->as_string(), playthrough->as_string(),
                              NpcTravel::Action::VISIT, expected ? expected->as_uint64() : 0, 0, {}};
}

// A character.spawn request (protocol v2 $defs/params/character.spawn): the eight required keys plus optional
// `location` and `destination` ({plugin, baseid} or null), for this session.
[[nodiscard]] inline std::optional<CharacterPlacement::Request> character_spawn_request(const json::Value& params, std::string_view session) {
    if (!params.is_object() || params.as_object().size() < 8 || params.as_object().size() > 10 ||
        !only_keys(params, {"playthrough_id", "session_id", "request_id", "creation_key", "name", "allow_new", "character", "items",
                            "location", "destination"}))
        return std::nullopt;
    const auto text = [&params](const char* key, std::size_t most) -> const std::string* {
        const auto* value = params.find(key);
        return value && value->is_string() && !value->as_string().empty() && value->as_string().size() <= most ? &value->as_string()
                                                                                                                : nullptr;
    };
    const auto local = [](std::string_view hex) -> std::optional<std::uint32_t> {
        if (hex.size() != 6) return std::nullopt;
        for (const char c : hex) {
            if (!((c >= '0' && c <= '9') || (c >= 'A' && c <= 'F'))) return std::nullopt;
        }
        std::uint32_t value{};
        const auto [end, error] = std::from_chars(hex.data(), hex.data() + hex.size(), value, 16);
        if (error != std::errc{} || end != hex.data() + hex.size() || !value) return std::nullopt;
        return value;
    };
    const auto* playthrough = text("playthrough_id", 128);
    const auto* session_id = text("session_id", 128);
    const auto* request = text("request_id", 36);
    const auto* key = text("creation_key", 36);
    const auto* name = text("name", 960);  // 240 characters of UTF-8
    const auto* allow = params.find("allow_new");
    const auto* character = params.find("character");
    const auto* items = params.find("items");
    if (!playthrough || !session_id || *session_id != session || !request || request->size() != 36 || !key || key->size() != 36 ||
        !name || name->find_first_of(std::string_view{"\0\r\n\t", 4}) != std::string::npos || !allow || !allow->is_bool() ||
        !character || !character->is_object() || character->as_object().size() != 5 || !items || !items->is_array() ||
        items->as_array().size() > CharacterPlacement::MAX_ITEMS)
        return std::nullopt;
    const auto word = [character](const char* member) -> std::string {
        const auto* value = character->find(member);
        return value && value->is_string() ? value->as_string() : std::string{};
    };
    const auto face = local(word("face"));
    const auto race = word("race"), sex = word("sex"), protection = word("protection"), disposition = word("disposition");
    if (!face || (race != "human" && race != "ghoul") || (sex != "male" && sex != "female") ||
        (protection != "normal" && protection != "protected" && protection != "essential") ||
        (disposition != "neutral" && disposition != "friendly" && disposition != "hostile"))
        return std::nullopt;
    CharacterPlacement::Request result{*playthrough, *request, *key, *name, allow->as_bool(), *face, sex == "female", race == "ghoul",
        protection == "protected" ? CharacterPlacement::Protection::PROTECTED
        : protection == "essential" ? CharacterPlacement::Protection::ESSENTIAL : CharacterPlacement::Protection::NORMAL,
        disposition == "friendly" ? CharacterPlacement::Disposition::FRIENDLY
        : disposition == "hostile" ? CharacterPlacement::Disposition::HOSTILE : CharacterPlacement::Disposition::NEUTRAL, {},
        std::nullopt, std::nullopt};
    for (const auto& row : items->as_array()) {
        if (!row.is_object() || row.as_object().size() != 3) return std::nullopt;
        const auto* id = row.find("id");
        const auto* count = row.find("count");
        const auto* equip = row.find("equip");
        const auto item = id && id->is_string() ? local(id->as_string()) : std::nullopt;
        if (!item || !count || !std::holds_alternative<std::uint64_t>(count->storage()) || count->as_uint64() < 1 ||
            count->as_uint64() > 1'000'000 || !equip || !equip->is_bool() ||
            std::ranges::any_of(result.items, [&](const CharacterPlacement::Item& seen) { return seen.local == *item; }))
            return std::nullopt;
        result.items.push_back({*item, static_cast<std::uint32_t>(count->as_uint64()), equip->as_bool()});
    }
    const auto parse_location = [&](const char* field, std::optional<CharacterPlacement::LocationTarget>& out) -> bool {
        const auto* value = params.find(field);
        if (!value || value->is_null()) {
            out = std::nullopt;
            return true;
        }
        if (!value->is_object() || value->as_object().size() != 2 || !only_keys(*value, {"plugin", "baseid"})) return false;
        const auto* plugin = value->find("plugin");
        const auto* baseid = value->find("baseid");
        if (!plugin || !plugin->is_string() || plugin->as_string() != "Fallout4.esm" || !baseid || !baseid->is_string()) return false;
        const auto& hex = baseid->as_string();
        if (hex.size() != 8 || !hex.starts_with("00")) return false;
        const auto parsed = local(std::string_view{hex}.substr(2));
        if (!parsed) return false;
        out = CharacterPlacement::LocationTarget{plugin->as_string(), *parsed};
        return true;
    };
    if (!parse_location("location", result.location) || !parse_location("destination", result.destination)) return std::nullopt;
    return result;
}

// The echoed ids of an NPC editor request, to which the result adds its own members.
[[nodiscard]] inline json::Value::Object npc_editor_echo(const json::Value& params) {
    json::Value::Object echo;
    for (const auto* key : {"playthrough_id", "session_id", "request_id", "form_id", "origin_plugin"})
        echo.emplace_back(key, *params.find(key));
    if (const auto* expected = params.find("errand_generation")) echo.emplace_back("errand_generation", *expected);
    return echo;
}

}  // namespace game_rpc_detail

// The full method table of a session: the game reads it can serve, then ping and session.info listing them.
[[nodiscard]] inline RpcMethodTable game_rpc_methods(SessionFacts facts, GameRpcReads reads) {
    using namespace game_rpc_detail;
    RpcMethodTable table;
    if (reads.state != nullptr) {
        table.add("game.state", [state = reads.state](const json::Value& params) {
            if (!params.as_object().empty()) return RpcResult::failure("invalid_params");
            return RpcResult::success(state->read(GameStateProbe::Clock::now()));
        });
    }
    if (reads.reader) {
        const auto reader = reads.reader;
        table.add("inventory.player", [reader](const json::Value& params, std::chrono::milliseconds deadline) {
            if (!params.as_object().empty()) return RpcResult::failure("invalid_params");
            const auto read = reader(GameRead::player_inventory, 0, deadline);
            if (read.status != GameReadStatus::ok) return read_failure(read.status);
            return RpcResult::success(player_inventory_result(*read.snapshot));
        });
        table.add("world.nearby_items", [reader](const json::Value& params, std::chrono::milliseconds deadline) {
            if (!only_keys(params, {"radius", "limit"})) return RpcResult::failure("invalid_params");
            std::optional<double> radius;
            std::size_t limit = 50;
            if (const auto* value = params.find("radius")) {
                const auto* number = std::get_if<std::uint64_t>(&value->storage());
                if (!number || *number < 1 || *number > 5'000) return RpcResult::failure("invalid_params");
                radius = static_cast<double>(*number);
            }
            if (const auto* value = params.find("limit")) {
                const auto* number = std::get_if<std::uint64_t>(&value->storage());
                if (!number || *number < 1 || *number > 50) return RpcResult::failure("invalid_params");
                limit = static_cast<std::size_t>(*number);
            }
            const auto read = reader(GameRead::scene, 0, deadline);
            if (read.status != GameReadStatus::ok) return read_failure(read.status);
            return RpcResult::success(nearby_items_result(*read.snapshot, radius, limit));
        });
        table.add("quests.active", [reader, session = reads.session_id, tracking = reads.quest_tracking](
                                       const json::Value& params, std::chrono::milliseconds deadline) {
            if (!only_keys(params, {"playthrough_id", "request_id", "dialogue"})) return RpcResult::failure("invalid_params");
            const auto* dialogue = params.find("dialogue");
            if (dialogue && (!dialogue->is_string() || (dialogue->as_string() != "choices.v1" &&
                dialogue->as_string() != "choices.v2") ||
                !params.find("request_id") || !params.find("playthrough_id"))) return RpcResult::failure("invalid_params");
            const auto* playthrough = params.find("playthrough_id");
            const auto* request = params.find("request_id");
            if ((playthrough && !valid_scoped_id(*playthrough)) || (request && !valid_scoped_id(*request)))
                return RpcResult::failure("invalid_params");
            if (dialogue) core::quest_choices.request(core::QuestChoices::Clock::now());
            const auto read = reader(GameRead::scene, 0, deadline);
            if (read.status != GameReadStatus::ok) return read_failure(read.status);
            if (playthrough && read.snapshot->player().playthrough_id() != playthrough->as_string()) return RpcResult::failure("failed");
            if (dialogue) {
                const auto now = core::QuestChoices::Clock::now();
                const auto generation = read.snapshot->generation().value();
                return RpcResult::success(json::Value::Object{{"session_id", session}, {"generation", generation},
                    {"request_id", request->as_string()}, {"playthrough_id", playthrough->as_string()},
                    {"quests", json::Value::Array{}}, {"dialogue", core::quest_choices.read(
                        now, generation, playthrough->as_string(), dialogue->as_string() == "choices.v2")}});
            }
            return RpcResult::success(active_quests_result(*read.snapshot, session, request_id(params), tracking && tracking()));
        });
        table.add("actor.inventory", [reader](const json::Value& params, std::chrono::milliseconds deadline) {
            if (!only_keys(params, {"form_id", "origin_plugin", "playthrough_id", "request_id"})) return RpcResult::failure("invalid_params");
            const auto* form = params.find("form_id");
            const auto* plugin = params.find("origin_plugin");
            const auto* playthrough = params.find("playthrough_id");
            const auto* request = params.find("request_id");
            if (!form || !form->is_string() || !plugin || !plugin->is_string() || !valid_plugin(plugin->as_string()) ||
                !playthrough || !valid_scoped_id(*playthrough) || (request && !valid_scoped_id(*request)))
                return RpcResult::failure("invalid_params");
            const auto form_id = parse_hex_form(form->as_string());
            if (!form_id) return RpcResult::failure("invalid_params");
            const auto read = reader(*form_id == 0x14 ? GameRead::player_inventory : GameRead::actor, *form_id, deadline);
            if (read.status != GameReadStatus::ok) return read_failure(read.status);
            auto result = actor_inventory_result(*read.snapshot, *form_id, plugin->as_string(), playthrough->as_string(), request_id(params));
            if (!result) return RpcResult::failure("failed");
            return RpcResult::success(std::move(*result));
        });
    }
    if (reads.reader && reads.perception) {
        table.add("actor.perception", [reader = reads.reader](const json::Value& params, std::chrono::milliseconds deadline) {
            if (!only_keys(params, {"form_id", "origin_plugin", "playthrough_id", "request_id"})) return RpcResult::failure("invalid_params");
            const auto* form = params.find("form_id");
            const auto* plugin = params.find("origin_plugin");
            const auto* playthrough = params.find("playthrough_id");
            const auto* request = params.find("request_id");
            if (!form || !form->is_string() || !plugin || !plugin->is_string() || !valid_plugin(plugin->as_string()) ||
                !playthrough || !valid_scoped_id(*playthrough) || (request && !valid_scoped_id(*request)))
                return RpcResult::failure("invalid_params");
            const auto form_id = parse_hex_form(form->as_string());
            if (!form_id || *form_id == 0x14) return RpcResult::failure("invalid_params");
            const auto read = reader(GameRead::perception, *form_id, deadline);
            if (read.status != GameReadStatus::ok) return read_failure(read.status);
            if (!read.perception) return RpcResult::failure("failed");
            auto result = actor_perception_result(*read.perception, plugin->as_string(), playthrough->as_string(), request_id(params));
            if (!result) return RpcResult::failure("failed");
            return RpcResult::success(std::move(*result));
        });
    }
    if (reads.positions) {
        table.add("actors.positions", [read_positions = reads.positions, session = reads.session_id](const json::Value& params, std::chrono::milliseconds deadline) {
            if (!only_keys(params, {"actors", "playthrough_id", "request_id", "merchant_generation", "session_id", "barter", "restock"})) return RpcResult::failure("invalid_params");
            const auto* actors = params.find("actors");
            const auto* playthrough = params.find("playthrough_id");
            const auto* request = params.find("request_id");
            if (!actors || !actors->is_array() || actors->as_array().empty() || actors->as_array().size() > BglPositions::MAX_ACTORS ||
                !playthrough || !valid_scoped_id(*playthrough) || (request && !valid_scoped_id(*request)))
                return RpcResult::failure("invalid_params");
            const auto* generation = params.find("merchant_generation");
            const auto* owner = params.find("session_id");
            const auto* barter = params.find("barter");
            const auto* restock = params.find("restock");
            if (restock && (!generation || !restock->is_bool())) return RpcResult::failure("invalid_params");
            if (barter && (!generation || !barter->is_string() || (barter->as_string() != "quantity" && barter->as_string() != "recent" &&
                barter->as_string() != "history" && barter->as_string() != "selection") || actors->as_array().size() != 1))
                return RpcResult::failure("invalid_params");
            if (generation || owner) {
                if (!generation || !owner || !valid_scoped_id(*owner) || owner->as_string() != session || !request ||
                    !std::holds_alternative<std::uint64_t>(generation->storage()) || !generation->as_uint64() ||
                    generation->as_uint64() > core::RuntimeGeneration::maximum_wire_value || actors->as_array().size() > 2 ||
                    playthrough->as_string() == "unknown" || playthrough->as_string().starts_with("unbound:"))
                    return RpcResult::failure("invalid_params");
            }
            std::vector<BglPositions::Target> targets;
            for (const auto& actor : actors->as_array()) {
                if (!actor.is_object() || actor.as_object().size() != 2) return RpcResult::failure("invalid_params");
                const auto* form = actor.find("form_id");
                const auto* plugin = actor.find("origin_plugin");
                if (!form || !form->is_string() || !plugin || !plugin->is_string() || !valid_plugin(plugin->as_string()))
                    return RpcResult::failure("invalid_params");
                const auto form_id = parse_hex_form(form->as_string());
                if (!form_id) return RpcResult::failure("invalid_params");
                if (generation && (!*form_id || *form_id == 0x14 || *form_id >= 0xFF000000 ||
                    (!targets.empty() && targets.front().formId == *form_id))) return RpcResult::failure("invalid_params");
                targets.push_back({*form_id, plugin->as_string(), generation ? generation->as_uint64() : 0,
                    barter && barter->as_string() == "quantity", barter && barter->as_string() != "quantity",
                    barter && barter->as_string() == "history", barter && barter->as_string() == "selection",
                    restock != nullptr && restock->as_bool()});
            }
            const auto read = read_positions(std::move(targets), deadline);
            if (read.status != GameReadStatus::ok) return read_failure(read.status);
            if (read.read->playthroughId != playthrough->as_string()) return RpcResult::failure("failed");
            auto result = actor_positions_result(*read.read, request_id(params));
            if (generation) {
                auto object = result.as_object();
                if (barter) {
                    if (read.read->samples.size() != 1 || !read.read->missing.empty() ||
                        result.find("truncated")->as_bool()) return RpcResult::failure("failed");
                    const auto encode = [](const BglPositions::Quote& quote) {
                        json::Value::Object lot{
                            {"name", quote.name}, {"side", std::string{quote.vendorSells ? "vendor" : "player"}},
                            {"index", static_cast<std::uint64_t>(quote.index)}, {"count", static_cast<std::uint64_t>(quote.count)},
                            {"total_caps", static_cast<std::uint64_t>(quote.total)}};
                        if (quote.ageMs) lot.emplace_back("age_ms", static_cast<std::uint64_t>(*quote.ageMs));
                        return lot;
                    };
                    if (barter->as_string() == "history") {
                        const auto& sample = read.read->samples.front();
                        if (!sample.loaded || sample.dead || read.read->history.size() > 4) return RpcResult::failure("failed");
                        json::Value::Array history;
                        for (const auto& quote : read.read->history) {
                            if (!quote.ageMs) return RpcResult::failure("failed");
                            history.emplace_back(encode(quote));
                        }
                        object.emplace_back("barter_history", std::move(history));
                    } else {
                        if (!read.read->quote || (barter->as_string() != "quantity") != read.read->quote->ageMs.has_value())
                            return RpcResult::failure("failed");
                        object.emplace_back("barter_quote", encode(*read.read->quote));
                    }
                }
                object.emplace_back("merchant_generation", generation->as_uint64());
                object.emplace_back("session_id", session);
                result = json::Value{std::move(object)};
                if (json::write(result).size() > result_budget) return RpcResult::failure("failed");
            }
            return RpcResult::success(std::move(result));
        });
    }
    if (reads.letters) {
        // Background Life courier: keeps the letter for the game thread's message box, or answers the state of a known one.
        table.add("bgl.letter.deliver", [](const json::Value& params) {
            using Inbox = BglLetterInbox;
            const auto* playthrough = params.find("playthrough_id");
            const auto* id = params.find("letter_id");
            const auto* mode = params.find("mode");
            const auto* letter_id = id == nullptr ? nullptr : std::get_if<std::uint64_t>(&id->storage());
            if (!playthrough || !valid_scoped_id(*playthrough) || !letter_id || *letter_id == 0 || !mode || !mode->is_string())
                return RpcResult::failure("invalid_params");
            const auto deliver = mode->as_string() == "deliver";
            if (!deliver && mode->as_string() != "status") return RpcResult::failure("invalid_params");
            Inbox::Answer answer{};
            if (deliver) {
                if (!only_keys(params, {"playthrough_id", "letter_id", "mode", "from_name", "title", "body"}) || params.as_object().size() != 6)
                    return RpcResult::failure("invalid_params");
                const auto* from = params.find("from_name");
                const auto* title = params.find("title");
                const auto* body = params.find("body");
                if (!valid_letter_text(from, Inbox::MAX_FROM, Inbox::MAX_FROM * 4) || !valid_letter_text(title, Inbox::MAX_TITLE, Inbox::MAX_TITLE * 4) ||
                    !valid_letter_text(body, Inbox::MAX_BODY, Inbox::MAX_BODY_BYTES))
                    return RpcResult::failure("invalid_params");
                answer = Inbox::get().deliver(playthrough->as_string(), *letter_id, from->as_string(), title->as_string(), body->as_string());
            } else {
                if (!only_keys(params, {"playthrough_id", "letter_id", "mode"})) return RpcResult::failure("invalid_params");
                answer = Inbox::get().status(playthrough->as_string(), *letter_id);
            }
            if (answer == Inbox::Answer::not_ready) return RpcResult::failure("failed");
            if (answer == Inbox::Answer::full) return RpcResult::failure("busy");
            const auto state = answer == Inbox::Answer::queued    ? "queued"
                               : answer == Inbox::Answer::delivered ? "delivered"
                               : answer == Inbox::Answer::read      ? "read"
                                                                     : "unknown";
            return RpcResult::success(json::Value{json::Value::Object{
                {"playthrough_id", playthrough->as_string()}, {"letter_id", *letter_id}, {"state", std::string{state}}}});
        });
        // The courier's fee for a letter the player wrote: keeps the question for the game thread's message box, or answers
        // how it stands.
        table.add("bgl.letter.collect", [](const json::Value& params) {
            using Fees = BglCourierFees;
            const auto number = [&params](std::string_view key, std::uint64_t maximum) -> std::uint64_t {
                const auto* value = params.find(key);
                const auto* held = value == nullptr ? nullptr : std::get_if<std::uint64_t>(&value->storage());
                return held == nullptr || *held > maximum ? 0 : *held;
            };
            const auto* playthrough = params.find("playthrough_id");
            const auto* mode = params.find("mode");
            const auto* to = params.find("to_name");
            const auto generation = number("errand_generation", core::RuntimeGeneration::maximum_wire_value);
            const auto letter = number("letter_id", core::RuntimeGeneration::maximum_wire_value);
            const auto fee = number("fee", Fees::MAX_FEE);
            if (!only_keys(params, {"playthrough_id", "errand_generation", "letter_id", "mode", "to_name", "fee"}) || !playthrough ||
                !valid_scoped_id(*playthrough) || !generation || !letter || !fee || !mode || !mode->is_string() ||
                (mode->as_string() != "ask" && mode->as_string() != "release") || !valid_letter_text(to, Fees::MAX_TO, Fees::MAX_TO * 4))
                return RpcResult::failure("invalid_params");
            const auto answer = Fees::get().collect(playthrough->as_string(), generation, letter, mode->as_string() == "release",
                                                    to->as_string(), static_cast<std::uint32_t>(fee));
            if (answer.refusal == Fees::Refusal::not_ready) return RpcResult::failure("failed");
            if (answer.refusal == Fees::Refusal::full) return RpcResult::failure("busy");
            const auto state = answer.state == Fees::State::paid       ? "paid"
                               : answer.state == Fees::State::free     ? "free"
                               : answer.state == Fees::State::declined ? "declined"
                               : answer.state == Fees::State::unknown  ? "unknown"
                                                                       : "waiting";
            return RpcResult::success(json::Value{json::Value::Object{
                {"playthrough_id", playthrough->as_string()}, {"errand_generation", generation}, {"letter_id", letter},
                {"state", std::string{state}}, {"charged", std::uint64_t{answer.charged}}}});
        });
    }
    if (reads.travel) {
        // NPC editor Visit, Bring here and Send back: the game thread checks and starts the move, then this thread waits for
        // the script's answer until a little before the deadline. A move that has not answered is `failed`: it may still
        // happen, and the server never retries it. A request for another session is `invalid_params`.
        table.add("npc.travel", [travel = reads.travel, session = reads.session_id](const json::Value& params,
                                                                                  std::chrono::milliseconds deadline) {
            const auto until = std::chrono::steady_clock::now() + deadline - std::min(std::chrono::milliseconds{50}, deadline / 10);
            auto request = npc_editor_request(params, session, "action");
            const auto* action = params.find("action");
            if (!request || !action || !action->is_string()) return RpcResult::failure("invalid_params");
            const auto word = action->as_string();
            if (word == "visit") request->action = NpcTravel::Action::VISIT;
            else if (word == "teleport") request->action = NpcTravel::Action::TELEPORT;
            else if (word == "return") request->action = NpcTravel::Action::RETURN;
            else return RpcResult::failure("invalid_params");
            const auto npc = request->formId;
            const auto [status, start] = travel(std::move(*request), deadline);
            if (status != GameReadStatus::ok) return read_failure(status);
            if (!start) return RpcResult::failure("failed");
            std::optional<NpcTravel::Result> result;
            if (start->outcome) result = NpcTravel::Result{*start->outcome, NpcTravel::get().hasReturn(npc)};
            while (!result && std::chrono::steady_clock::now() < until) {
                std::this_thread::sleep_for(std::chrono::milliseconds{10});
                result = NpcTravel::get().result(start->ticket);
            }
            if (!result) return RpcResult::failure("failed");
            const auto* outcome = result->outcome == NpcTravel::Outcome::DONE        ? "done"
                                  : result->outcome == NpcTravel::Outcome::NO_RETURN ? "no_return"
                                  : result->outcome == NpcTravel::Outcome::FULL      ? "full"
                                                                                     : "blocked";
            auto echo = npc_editor_echo(params);
            echo.emplace_back("action", word);
            echo.emplace_back("outcome", std::string{outcome});
            echo.emplace_back("can_return", result->canReturn);
            return RpcResult::success(json::Value{std::move(echo)});
        });
    }
    if (reads.travel) {
        // Background Life sends one NPC to a discovered place while neither is loaded. Waits for the script like npc.travel; an
        // unanswered move is `failed` and never retried by the server.
        table.add("bgl.travel", [travel = reads.travel, session = reads.session_id](const json::Value& params,
                                                                                  std::chrono::milliseconds deadline) {
            const auto until = std::chrono::steady_clock::now() + deadline - std::min(std::chrono::milliseconds{50}, deadline / 10);
            auto request = npc_editor_request(params, session, "location_form_id", "location_origin_plugin");
            const auto* form = params.find("location_form_id");
            const auto* plugin = params.find("location_origin_plugin");
            if (!request || !request->expectedGeneration || !form || !form->is_string() || !plugin || !plugin->is_string() ||
                !valid_plugin(plugin->as_string()))
                return RpcResult::failure("invalid_params");
            const auto place = parse_hex_form(form->as_string());
            if (!place || *place == 0) return RpcResult::failure("invalid_params");
            request->action = NpcTravel::Action::PLACE;
            request->locationForm = *place;
            request->locationPlugin = plugin->as_string();
            const auto [status, start] = travel(std::move(*request), deadline);
            if (status != GameReadStatus::ok) return read_failure(status);
            if (!start) return RpcResult::failure("failed");
            auto outcome = start->outcome;
            while (!outcome && std::chrono::steady_clock::now() < until) {
                std::this_thread::sleep_for(std::chrono::milliseconds{10});
                if (const auto result = NpcTravel::get().result(start->ticket)) outcome = result->outcome;
            }
            if (!outcome) return RpcResult::failure("failed");
            auto echo = npc_editor_echo(params);
            echo.emplace_back("location_form_id", form->as_string());
            echo.emplace_back("location_origin_plugin", plugin->as_string());
            echo.emplace_back("outcome", std::string{*outcome == NpcTravel::Outcome::DONE ? "done" : "blocked"});
            return RpcResult::success(json::Value{std::move(echo)});
        });
    }
    if (reads.say) {
        // NPC editor Say a line: `sent` once the exact-speech queue took the line for the named live NPC. Voice, subtitles and
        // lip movement then follow the normal external_tts route.
        table.add("npc.say", [say = reads.say, session = reads.session_id](const json::Value& params, std::chrono::milliseconds deadline) {
            auto request = npc_editor_request(params, session, "text");
            const auto* text = params.find("text");
            if (!request || !valid_letter_text(text, 500, 1000)) return RpcResult::failure("invalid_params");
            const auto [status, sent] = say(std::move(*request), text->as_string(), deadline);
            if (status != GameReadStatus::ok) return read_failure(status);
            auto echo = npc_editor_echo(params);
            echo.emplace_back("state", std::string{sent ? "sent" : "not_sent"});
            return RpcResult::success(json::Value{std::move(echo)});
        });
    }
    if (reads.gestures) {
        // The Animations page's Batch Upload: whether each IDLE of one plugin exists in this game and an NPC can play it.
        table.add("gesture.check", [check = reads.gestures, session = reads.session_id](const json::Value& params,
                                                                                       std::chrono::milliseconds deadline) {
            const auto* session_id = params.find("session_id");
            const auto* request = params.find("request_id");
            const auto* plugin = params.find("plugin");
            const auto* forms = params.find("form_ids");
            if (params.as_object().size() != 4 || !session_id || !valid_scoped_id(*session_id) || session_id->as_string() != session ||
                !request || !valid_scoped_id(*request) || !plugin || !plugin->is_string() ||
                !protocol_native::gesture_plugin(plugin->as_string()) || !forms || !forms->is_array() || forms->as_array().empty() ||
                forms->as_array().size() > 32)
                return RpcResult::failure("invalid_params");
            std::vector<std::uint32_t> local_ids;
            for (const auto& form : forms->as_array()) {
                // `0x` and six hex digits: the FormID inside the plugin, without the load order byte.
                const auto text = form.is_string() ? form.as_string() : std::string{};
                const auto local = text.size() == 8 && text.starts_with("0x") ? parse_hex_form("0x00" + text.substr(2)) : std::nullopt;
                if (!local) return RpcResult::failure("invalid_params");
                local_ids.push_back(*local);
            }
            const auto [status, states] = check(plugin->as_string(), local_ids, deadline);
            if (status != GameReadStatus::ok) return read_failure(status);
            if (!states || states->size() != local_ids.size()) return RpcResult::failure("failed");
            json::Value::Array rows;
            for (std::size_t index = 0; index < local_ids.size(); ++index)
                rows.emplace_back(json::Value::Object{{"form_id", forms->as_array()[index].as_string()},
                                                      {"state", std::string{(*states)[index]}}});
            return RpcResult::success(json::Value{json::Value::Object{{"session_id", session_id->as_string()},
                {"request_id", request->as_string()}, {"plugin", plugin->as_string()}, {"states", std::move(rows)}}});
        });
    }
    if (reads.spawn) {
        // Create Character: only a spawn the open in-game menu forwarded (its one-use ticket) may place anyone. The game thread
        // checks the request and starts the placement script, this thread waits for the script's answer, then the game thread
        // names the actor and gives its items. A placement that has not answered is `failed`: it may still happen, and a retry
        // with the same creation key then answers that actor. `invalid_params` means nothing was placed.
        table.add("character.spawn", [spawn = reads.spawn, session = reads.session_id](const json::Value& params,
                                                                                     std::chrono::milliseconds deadline) {
            const auto until = std::chrono::steady_clock::now() + deadline - std::min(std::chrono::milliseconds{50}, deadline / 10);
            auto request = character_spawn_request(params, session);
            if (!request) return RpcResult::failure("invalid_params");
            auto& book = CharacterPlacement::get();
            const auto admission = book.acquire(request->requestId, until);
            if (admission == CharacterPlacement::Admission::invalid) return RpcResult::failure("invalid_params");
            if (admission == CharacterPlacement::Admission::busy) return RpcResult::failure("busy");
            struct Release {
                const std::string& ticket;
                ~Release() { CharacterPlacement::get().revoke(ticket); }
            } release{request->requestId};
            const auto live = [&] { return book.owns(request->requestId); };
            const auto [status, start] = spawn.start(*request, deadline);
            if (status != GameReadStatus::ok) return read_failure(status);
            if (!start.error.empty()) return RpcResult::failure(start.error);
            std::uint32_t actor = start.existing;
            const bool repeated = actor != 0;
            while (!actor && live()) {
                const auto answer = CharacterPlacement::get().result(start.ticket);
                if (answer && !*answer) return RpcResult::failure("failed");
                if (answer) actor = *answer;
                else std::this_thread::sleep_for(std::chrono::milliseconds{10});
            }
            if (!actor || !live()) return RpcResult::failure("failed");
            const auto left = std::chrono::duration_cast<std::chrono::milliseconds>(until - std::chrono::steady_clock::now());
            if (left <= std::chrono::milliseconds{0}) return RpcResult::failure("failed");
            const auto [finished, receipt] = spawn.finish(*request, actor, repeated, left);
            if (finished != GameReadStatus::ok || !receipt) return RpcResult::failure("failed");
            bool complete = receipt->complete;
            const bool async_steps = !receipt->dispositionTicket.empty() || receipt->requestTravel;
            if (!receipt->dispositionTicket.empty()) {
                std::optional<bool> disposition;
                while (live()) {
                    disposition = book.stepResult(receipt->dispositionTicket);
                    if (disposition) break;
                    std::this_thread::sleep_for(std::chrono::milliseconds{10});
                }
                if (!disposition) CharacterPlacement::get().finishStep(receipt->dispositionTicket, false);
                complete &= disposition.value_or(false);
            }
            if (receipt->requestTravel) {
                std::optional<NpcTravel::Result> travel;
                const auto remaining = std::chrono::duration_cast<std::chrono::milliseconds>(until - std::chrono::steady_clock::now());
                if (spawn.start_travel && live() && remaining > std::chrono::milliseconds{0}) {
                    const auto [travel_status, ticket] = spawn.start_travel(*request, receipt->actor, remaining);
                    if (travel_status == GameReadStatus::ok && ticket && !ticket->empty()) {
                        while (live()) {
                            travel = NpcTravel::get().result(*ticket);
                            if (travel) break;
                            std::this_thread::sleep_for(std::chrono::milliseconds{10});
                        }
                        if (!travel) NpcTravel::get().finished(*ticket, NpcTravel::SCRIPT_BLOCKED, 0);
                    }
                }
                complete &= travel && travel->outcome == NpcTravel::Outcome::DONE;
            }
            if (async_steps) {
                book.recordCompletion(request->creationKey, receipt->actor, complete);
            }
            json::Value::Object result;
            for (const auto* key : {"playthrough_id", "session_id", "request_id", "creation_key"}) result.emplace_back(key, *params.find(key));
            result.emplace_back("rid", hex_form(receipt->actor));
            if (!receipt->runtimeId.empty()) result.emplace_back("runtime_actor_id", receipt->runtimeId);
            result.emplace_back("complete", complete);
            result.emplace_back("repeated", repeated);
            return RpcResult::success(json::Value{std::move(result)});
        });
    }
    if (reads.order) table.add("npc.order", std::move(reads.order));
    if (reads.automation) table.add("automation.state", std::move(reads.automation));
    if (reads.cue) table.add("narrator.cue", std::move(reads.cue));
#if !defined(SYNTH_WITH_F4SEVR)
    if (facts.runtime_variant == "flat" && reads.encounters) {
        const auto bind_encounter = [&table, runner = reads.encounters, session = reads.session_id](std::string method) {
            table.add(method, [runner, session, method](const json::Value& params, std::chrono::milliseconds deadline) {
                const auto* session_id = params.find("session_id");
                if (!session_id || !valid_scoped_id(*session_id) || session_id->as_string() != session) {
                    return RpcResult::failure("invalid_params");
                }
                const auto [status, outcome] = runner(method, params, deadline);
                if (status != GameReadStatus::ok) return read_failure(status);
                if (!outcome) return RpcResult::failure("method_unavailable");
                if (!outcome->ok) {
                    return RpcResult::failure(outcome->error.empty() ? std::string{"failed"} : outcome->error);
                }
                if (json::write(outcome->result).size() > result_budget) {
                    return RpcResult::failure("failed");
                }
                return RpcResult::success(std::move(outcome->result));
            });
        };
        bind_encounter("bgl.encounter.observe");
        bind_encounter("bgl.encounter.apply");
        bind_encounter("bgl.encounter.loot");
    }
#endif
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR) && defined(SYNTH_FLAT_POSITION_FIXTURE) && SYNTH_FLAT_POSITION_FIXTURE == 1
    if (facts.runtime_variant == "flat" && reads.snapshot)
        table.add("actors.positions.snapshot", std::move(reads.snapshot));
#endif
    add_session_rpc_methods(table, std::move(facts));
    return table;
}

}  // namespace synth::transport
