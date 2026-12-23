// Keep DOM counters independent of the transport and its private ownership stamps.
#include "StarBridge.h"

#include <algorithm>

namespace synth::client {
namespace {
constexpr std::uint64_t maxId = core::RuntimeGeneration::maximum_wire_value;

const json::Value& required(const json::Value& argObject, std::string_view argName) {
    if (auto value = argObject.find(argName)) return *value;
    throw std::invalid_argument{"missing command field"};
}

json::Value::Array toJsonArray(const std::vector<std::string>& argKeys) {
    json::Value::Array out;
    out.reserve(argKeys.size());
    for (const auto& key : argKeys) out.emplace_back(key);
    return out;
}
}  // namespace

StarBridge::StarBridge(tasks::TaskLanes& argLane, std::atomic_size_t& argGlobalsWrites,
    std::atomic_size_t& argProfileWrites, StarSession::Token argSession,
    StarSession::Current argCurrent, StarSession::Exchange argExchange)
    : host(argLane, argGlobalsWrites, argProfileWrites, argSession, std::move(argCurrent),
          std::move(argExchange)) {}

void StarBridge::close() {
    host.close();
    draftMode = false;
    pending.reset();
    shown.reset();
    shownKeys.reset();
    base = sequence = 0;
}

bool StarBridge::command(std::string_view argBody, Deadline argEnd) {
    if (pending || host.pending || host.session.is_cancelled() || argEnd <= NativeStars::Clock::now())
        return false;
    try {
        return receive(json::parse(argBody, {1024, 2, 256, 1, 8}), argBody, argEnd);
    } catch (const std::exception&) {
        return false;
    }
}

bool StarBridge::receive(const json::Value& argMessage, std::string_view argBody, Deadline argEnd) {
    const auto field = [&](std::string_view argName) -> const auto& { return required(argMessage, argName); };
    if (base && !host.current(opening)) close();
    const auto live = host.sample();
    if (!live.paired || !live.publication || !live.opening || live.opening < opening ||
        live.opening > maxId || live.generation != host.session.generation().value() ||
        field("opening").as_string() != std::to_string(live.opening) ||
        field("generation").as_string() != std::to_string(live.generation)) return false;
    const auto& type = field("type").as_string();
    const auto count = argMessage.as_object().size();
    if (type == "settings.globals.v1" && count == 4) {
        // A lost command cannot strand the next read. Only reads may jump a gap.
        const auto next = field("request").as_uint64();
        NativeGlobals read{live.opening, live.generation, next};
        if (!next || next > maxId || (live.opening == opening && next <= request) ||
            !read.accept(argBody, nullptr)) return false;
        if (opening != live.opening) {
            opening = live.opening;
            generation = live.generation;
            // The view may retain its last display across openings in the same document.
            ticket = 0;
        }
        close();
        request = next;
        if (!host.read(opening, next, argEnd)) return false;
        pending = Pending{Operation::read, next, argEnd};
        return true;
    }

    if (!base || live.opening != opening || !host.current(opening) ||
        field("base").as_uint64() != base) return false;
    if (type == "settings.draft.v1") {
        if (count != 7 || (!draftMode && !host.negotiated) || host.fenced() ||
            sequence >= maxId || field("sequence").as_uint64() != sequence + 1) return false;
        const auto& bits = field("bits").as_string();
        const auto& action = field("action").as_string();
        // Only an explicit choice may rebase a conflicted draft.
        if (action == "keep") {
            if (!host.view.conflict || bits != host.view.draft) return false;
        } else if (action == "discard") {
            if (bits != host.view.observed) return false;
        } else if (action != "edit" || host.view.conflict) return false;
        if (!host.edit(opening, base, bits)) return false;
        draftMode = true;
        pending = Pending{Operation::draft, ++sequence, argEnd};
        return true;
    }
    if (type == "settings.globals.v1") {
        NativeGlobals save{opening, generation, request + 1};
        if (count != 6 || request >= maxId || host.view.conflict || host.fenced() ||
            !save.accept(argBody, host.globals.get()) || save.switches == host.view.baseline ||
            (draftMode && save.switches != host.view.draft) ||
            !host.edit(opening, base, save.switches)) return false;
        shown.reset();
        shownKeys.reset();
        base = 0;
        ++request;
        if (!host.save(opening, request - 1, argEnd)) {
            close();
            return false;
        }
        pending = Pending{Operation::save, request, argEnd};
        return true;
    }
    const auto next = field("ticket").as_uint64();
    const bool hasFavorites = host.view.favoriteKeys.has_value() || host.view.positions.has_value();
    if (!host.negotiated || !hasFavorites || next <= ticket || next > maxId ||
        ((host.view.conflict || host.fenced()) && !(host.reconcile && type == "settings.common.read.v1"))) return false;
    if (type == "settings.common.read.v1" && count == 5 && display < maxId) {
        shown.reset();
        shownKeys.reset();
        ticket = next;
        if (!host.stars(opening, argEnd)) return false;
        draftMode = true;
        pending = Pending{Operation::stars, next, argEnd};
        return true;
    }
    if (host.view.starMode == NativeStars::Mode::keys_v2) {
        if (type != "settings.common.set.v2" || count != 8 || next != ticket + 1 ||
            !shownKeys || shownKeys != host.view.favoriteKeys || field("display").as_uint64() != display)
            return false;
        const auto& key = field("key").as_string();
        const auto favorite = field("favorite").as_bool();
        if (!NativeGlobals::validFavoriteKey(key) ||
            (std::find(shownKeys->begin(), shownKeys->end(), key) != shownKeys->end()) == favorite)
            return false;
        shownKeys.reset();
        ticket = next;
        if (!host.change(opening, host.view.display, {0U, favorite, key}, argEnd)) return false;
        pending = Pending{Operation::change, next, argEnd};
        return true;
    }
    if (type != "settings.common.set.v1" || count != 8 || next != ticket + 1 ||
        !shown || shown != host.view.positions || field("display").as_uint64() != display) return false;
    const auto position = field("position").as_uint64();
    const auto favorite = field("favorite").as_bool();
    if (!position || position > 8 || (shown->find(static_cast<char>('0' + position)) != shown->npos) == favorite)
        return false;
    shown.reset();
    ticket = next;
    if (!host.change(opening, host.view.display, {static_cast<unsigned>(position), favorite}, argEnd))
        return false;
    pending = Pending{Operation::change, next, argEnd};
    return true;
}

std::optional<std::string> StarBridge::pump() {
    // Idle frames must not revoke a draft during a transient context lock. Every
    // incoming command and outstanding completion checks the publication again.
    if (!busy()) return {};
    auto view = host.pump();
    auto live = host.sample();
    live.edit = host.owner.edit;
    if (host.session.is_cancelled() || !live.paired || !live.publication || live != host.owner) {
        close();
        return {};
    }
    if (!pending || host.pending) return {};
    const auto [operation, number, end] = *pending;
    pending.reset();
    if (operation == Operation::draft) {
        if (NativeStars::Clock::now() >= end || !host.current(opening)) {
            close();
            return {};
        }
        return json::write(json::Value::Object{{"type", "settings.draft.result.v1"},
            {"opening", std::to_string(opening)}, {"generation", std::to_string(generation)},
            {"base", base}, {"sequence", number}, {"bits", host.view.draft}, {"ok", true}});
    }
    if (NativeStars::Clock::now() >= end) {
        close();
        view.reset();
    }
    if (operation == Operation::stars || operation == Operation::change) {
        json::Value::Object result{{"type", "settings.common.result.v1"}, {"opening", std::to_string(opening)},
            {"generation", std::to_string(generation)}, {"base", host.view.base}, {"ticket", number},
            {"ok", view.has_value()}};
        if (!view && operation == Operation::change && host.atCapacity)
            result.emplace_back("capacity", true);
        if (!view && operation == Operation::stars && host.current(opening) && !host.fenced())
            result.emplace_back("switchesOnly", true);
        if (view) {
            if (view->starMode == NativeStars::Mode::keys_v2 && view->favoriteKeys) {
                result.emplace_back("keys", toJsonArray(*view->favoriteKeys));
                if (operation == Operation::stars) shownKeys = view->favoriteKeys;
                result.emplace_back("display", shownKeys ? ++display : Id{});
            } else {
                result.emplace_back("positions", *view->positions);
                if (operation == Operation::stars) shown = view->positions;
                result.emplace_back("display", shown ? ++display : Id{});
            }
        }
        return json::write(result);
    }

    NativeGlobals projection{opening, generation, number};
    if (!view) return projection.unavailable();
    base = number;
    auto result = projection.owner();
    result.emplace_back("ok", true);
    result.emplace_back("editable", view->editable);
    result.emplace_back("revision", host.revision);
    result.emplace_back("values", NativeGlobals::project(view->observed));
    if (operation == Operation::read) {
        if (view->favoriteKeys) result.emplace_back("favorites_keys", toJsonArray(*view->favoriteKeys));
        else if (view->positions) result.emplace_back("favorites", *view->positions);
        const bool stars = host.negotiated && ticket < maxId && display < maxId;
        if (stars) {
            result.emplace_back("commonTicket", ticket + 1);
            if (view->starMode == NativeStars::Mode::keys_v2) result.emplace_back("commonMode", "keys-v2");
        }
        if (host.reconcile) result.emplace_back("reconcile", true);
        // Preserve a dirty session across a downgrade without granting star access.
        draftMode = view->editable && view->draft != view->observed;
        if (stars || draftMode) result.emplace_back("draftSequence", sequence);
    } else draftMode = false;
    result.emplace_back("draft", view->draft);
    result.emplace_back("conflict", view->conflict);
    return json::write(result);
}

}  // namespace synth::client
