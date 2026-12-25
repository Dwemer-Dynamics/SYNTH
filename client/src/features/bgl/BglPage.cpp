// Validate echoed request identity and bound the roster or history data before display.
#include "features/bgl/BglPage.h"

#include <cmath>
#include <set>
#include <stdexcept>

namespace synth {

// Compare every echoed field regardless of JSON object order, then project only display fields.
BglPage BglPage::decode(std::string_view argBody, const json::Value& argExpected) {
    const auto field = [](const json::Value& argObj, std::string_view argKey) -> const json::Value& {
        const auto* value = argObj.find(argKey);
        if (!value) throw std::invalid_argument{"missing Background Life field"};
        return *value;
    };
    const auto text = [&](const json::Value& argRow, std::string_view argKey, std::size_t argLimit) {
        const auto& value = field(argRow, argKey).as_string();
        if (value.size() > argLimit || value.find('\0') != std::string::npos) throw std::invalid_argument{"invalid Background Life text"};
        return value;
    };
    const auto digest = [](const std::string& argValue) {
        return argValue.size() == 64 && argValue.find_first_not_of("0123456789abcdef") == std::string::npos;
    };
    // Only roster replies can nest a combat flag one level below a row field.
    const bool roster = field(argExpected, "actor").as_string().empty();
    const auto reply = json::parse(argBody, {roster ? 262144U : 131072U, roster ? 5U : 4U, 2400, 200, roster ? 13U : 11U});
    const auto& request = field(reply, "request");
    if (reply.as_object().size() != 6 || !field(reply, "ok").as_bool() ||
        field(reply, "type").as_string() != "bgl.page.v1.result" || request.as_object().size() != 11)
        throw std::invalid_argument{"invalid Background Life reply"};
    for (const auto& [key, value] : argExpected.as_object())
        if (field(request, key) != value) throw std::invalid_argument{"wrong Background Life owner"};

    BglPage result;
    const auto& rows = field(reply, "rows").as_array();
    const auto page = field(request, "page").as_uint64();
    result.more = field(reply, "more").as_bool();
    result.revision = text(reply, "revision", 64);
    if (roster ? result.more || !result.revision.empty() || page :
        !digest(result.revision) || rows.size() > 10 || page > 9 ||
        (page && rows.empty()) || (!field(request, "revision").as_string().empty() &&
            field(request, "revision").as_string() != result.revision) ||
        (result.more && (rows.size() != 10 || page == 9)))
        throw std::invalid_argument{"invalid Background Life window"};
    std::set<std::string> forms, handles;
    // Enforce one row shape per response. Older servers return only identity fields.
    const auto width = roster && !rows.empty() ? rows.front().as_object().size() : 0U;
    if (roster && !rows.empty() && width != 3 && width != 5 && width != 6 && width != 13)
        throw std::invalid_argument{"invalid Background Life roster shape"};
    for (const auto& row : rows) {
        if (roster) {
            const auto actor = text(row, "actor", 64);
            const auto form = text(row, "form", 10);
            const auto name = text(row, "name", 192);
            if (row.as_object().size() != width || !digest(actor) || name.empty() || !form.starts_with("0x") ||
                form.size() != 10 || form == "0x00000000" || form.find_first_not_of("0123456789ABCDEF", 2) != std::string::npos ||
                !forms.insert(form).second || !handles.insert(actor).second)
                throw std::invalid_argument{"invalid Background Life actor"};
            result.actors.push_back(actor);
            json::Value::Object display{{"name", name}, {"form", form}};
            if (width >= 5) {
                const auto& reason = field(row, "enrollmentReason");
                if (text(row, "membership", 8) != "enrolled" ||
                    (!reason.is_null() && reason.as_string() != "manual" &&
                     reason.as_string() != "companion" && reason.as_string() != "met"))
                    throw std::invalid_argument{"invalid Background Life enrollment"};
                display.emplace_back("membership", "enrolled");
                display.emplace_back("enrollmentReason", reason);
            }
            if (width >= 6) {
                const auto& snapshot = field(row, "snapshot");
                if (!snapshot.is_null()) {
                    const auto& combat = field(snapshot, "inCombat");
                    if (snapshot.as_object().size() != 1 || (!combat.is_null() && !combat.is_bool()))
                        throw std::invalid_argument{"invalid Background Life snapshot"};
                }
                display.emplace_back("snapshot", snapshot);
            }
            if (width == 13) {
                // CHIM 4's roster columns. Dates are the server's game time text; empty means unknown.
                const auto state = text(row, "state", 6);
                if (state != "travel" && state != "stay" && state != "own")
                    throw std::invalid_argument{"invalid Background Life state"};
                display.emplace_back("routine", text(row, "routine", 128));
                display.emplace_back("state", state);
                display.emplace_back("doing", text(row, "doing", 192));
                const auto& place = field(row, "place");
                if (!place.is_null()) (void)text(row, "place", 128);
                display.emplace_back("place", place);
                const auto& seen = field(row, "seen");
                if (!seen.is_null() && (seen.as_object().size() != 2 || !field(seen, "near").is_bool()))
                    throw std::invalid_argument{"invalid Background Life sighting"};
                if (!seen.is_null()) (void)text(seen, "date", 32);
                display.emplace_back("seen", seen);
                const auto& run = field(row, "lastRun");
                if (!run.is_null()) {
                    const auto status = text(run, "status", 6);
                    if (run.as_object().size() != 3 || (status != "done" && status != "failed") || !field(run, "manual").is_bool())
                        throw std::invalid_argument{"invalid Background Life run"};
                    (void)text(run, "date", 32);
                }
                display.emplace_back("lastRun", run);
                display.emplace_back("runPending", field(row, "runPending").as_bool());
            }
            result.rows.emplace_back(std::move(display));
        } else {
            const auto kind = text(row, "kind", 64);
            // Known display kinds include thought, diary, letter, deal, move, conversation, meeting, encounter, and inception.
            const bool valid_kind = !kind.empty() &&
                kind.find_first_not_of("abcdefghijklmnopqrstuvwxyz0123456789_-") == std::string::npos;
            if (row.as_object().size() != 4 || !valid_kind)
                throw std::invalid_argument{"invalid Background Life entry"};
            (void)text(row, "date", 32);
            (void)text(row, "title", 512);
            (void)text(row, "text", 2400);
            result.rows.push_back(row);
        }
    }
    return result;
}

// Accept only an echo of this exact map read, then keep only the fields the Map tab draws, each checked. Coordinates are
// whole game units inside the range of any Fallout 4 worldspace; an NPC or place must name one of the answer's maps.
BglMapAnswer BglMapAnswer::decode(std::string_view argBody, const json::Value& argExpected) {
    const auto reply = json::parse(argBody, {262144, 6, 192, 1600, 12});
    const auto field = [](const json::Value& argObj, std::string_view argKey) -> const json::Value& {
        const auto* value = argObj.find(argKey);
        if (!value) throw std::invalid_argument{"missing Background Life map field"};
        return *value;
    };
    const auto text = [&](const json::Value& argObj, std::string_view argKey, std::size_t argLimit) {
        const auto& value = field(argObj, argKey).as_string();
        if (value.empty() || value.size() > argLimit || value.find('\0') != std::string::npos)
            throw std::invalid_argument{"invalid Background Life map text"};
        return value;
    };
    const auto unit = [&](const json::Value& argObj, std::string_view argKey) {
        const auto& value = field(argObj, argKey);
        const auto number = value.is_number() ? value.as_double() : 1e9;
        if (number != std::floor(number) || number < -1'000'000.0 || number > 1'000'000.0)
            throw std::invalid_argument{"invalid Background Life map coordinate"};
        return static_cast<std::int64_t>(number);
    };
    const auto id = [&](const json::Value& argValue) {
        const auto number = argValue.is_number() ? argValue.as_double() : 0.0;
        if (number != std::floor(number) || number < 1 || number > 9007199254740991.0)
            throw std::invalid_argument{"invalid Background Life map place id"};
        return static_cast<std::int64_t>(number);
    };
    const auto& request = field(reply, "request");
    if (reply.as_object().size() != 6 || !field(reply, "ok").as_bool() || field(reply, "type").as_string() != "bgl.map.v1.result" ||
        request.as_object().size() != argExpected.as_object().size())
        throw std::invalid_argument{"invalid Background Life map reply"};
    for (const auto& [key, value] : argExpected.as_object())
        if (field(request, key) != value) throw std::invalid_argument{"wrong Background Life map owner"};

    BglMapAnswer result;
    std::set<std::string> maps;
    const auto& mapRows = field(reply, "maps").as_array();
    if (mapRows.size() > 16) throw std::invalid_argument{"too many Background Life maps"};
    for (const auto& row : mapRows) {
        const auto& key = text(row, "id", 64);
        const auto x0 = unit(row, "x0"), y0 = unit(row, "y0"), x1 = unit(row, "x1"), y1 = unit(row, "y1");
        const auto rowSize = row.as_object().size();
        if (rowSize < 6 || rowSize > 10 || key.find_first_not_of("abcdefghijklmnopqrstuvwxyz0123456789-") != std::string::npos ||
            x1 <= x0 || y1 <= y0 || !maps.insert(key).second)
            throw std::invalid_argument{"invalid Background Life map"};
        json::Value::Object mapObj{{"id", key}, {"name", text(row, "name", 128)},
            {"x0", x0}, {"y0", y0}, {"x1", x1}, {"y1", y1}};
        if (row.find("gridX") && row.find("gridY")) {
            mapObj.emplace_back("gridX", unit(row, "gridX"));
            mapObj.emplace_back("gridY", unit(row, "gridY"));
        }
        if (row.find("playerX") && row.find("playerY")) {
            mapObj.emplace_back("playerX", unit(row, "playerX"));
            mapObj.emplace_back("playerY", unit(row, "playerY"));
        }
        result.maps.emplace_back(std::move(mapObj));
    }
    static const std::set<std::string> kinds{"city", "vault", "workshop", "settlement", "military", "raider", "inn", "shop", "dungeon", "place"};
    std::set<std::int64_t> places;
    const auto& placeRows = field(reply, "places").as_array();
    if (placeRows.size() > 1500) throw std::invalid_argument{"too many Background Life map places"};
    for (const auto& row : placeRows) {
        const auto place = id(field(row, "id"));
        const auto& map = text(row, "map", 64);
        const auto& kind = text(row, "kind", 16);
        const auto& parent = field(row, "parent");
        if (row.as_object().size() != 9 || !maps.contains(map) || !kinds.contains(kind) || !places.insert(place).second)
            throw std::invalid_argument{"invalid Background Life map place"};
        result.places.emplace_back(json::Value::Object{{"id", place}, {"map", map}, {"name", text(row, "name", 128)},
            {"x", unit(row, "x")}, {"y", unit(row, "y")}, {"kind", kind}, {"found", field(row, "found").as_bool()},
            {"parent", parent.is_null() ? json::Value{} : json::Value{id(parent)}}, {"own", field(row, "own").as_bool()}});
    }
    std::set<std::string> forms;
    const auto& npcRows = field(reply, "npcs").as_array();
    if (npcRows.size() > 200) throw std::invalid_argument{"too many Background Life map NPCs"};
    for (const auto& row : npcRows) {
        const auto& form = text(row, "form", 10);
        const auto& map = text(row, "map", 64);
        const auto& place = field(row, "place");
        const auto& placeId = field(row, "placeId");
        const auto rowSize = row.as_object().size();
        if ((rowSize != 8 && rowSize != 9) || !form.starts_with("0x") || form.size() != 10 || form == "0x00000000" ||
            form.find_first_not_of("0123456789ABCDEF", 2) != std::string::npos || !forms.insert(form).second || !maps.contains(map))
            throw std::invalid_argument{"invalid Background Life map NPC"};
        json::Value::Object npcObj{{"form", form}, {"map", map}, {"x", unit(row, "x")}, {"y", unit(row, "y")},
            {"exact", field(row, "exact").as_bool()}, {"place", place.is_null() ? json::Value{} : json::Value{text(row, "place", 128)}},
            {"placeId", placeId.is_null() ? json::Value{} : json::Value{id(placeId)}}, {"dead", field(row, "dead").as_bool()}};
        if (const auto* routeVal = row.find("route"); routeVal && routeVal->is_array()) {
            json::Value::Array cleanRoute;
            const auto& pts = routeVal->as_array();
            const std::size_t limit = pts.size() < 64U ? pts.size() : 64U;
            for (std::size_t i = 0; i < limit; ++i) {
                if (!pts[i].is_array() || pts[i].as_array().size() != 2) continue;
                const auto& rx = pts[i].as_array()[0];
                const auto& ry = pts[i].as_array()[1];
                if (!rx.is_number() || !ry.is_number()) continue;
                const double dx = rx.as_double(), dy = ry.as_double();
                if (dx < -1'000'000.0 || dx > 1'000'000.0 || dy < -1'000'000.0 || dy > 1'000'000.0) continue;
                cleanRoute.emplace_back(json::Value::Array{
                    static_cast<std::int64_t>(std::llround(dx)),
                    static_cast<std::int64_t>(std::llround(dy))});
            }
            if (cleanRoute.size() >= 2U) npcObj.emplace_back("route", std::move(cleanRoute));
        }
        result.npcs.emplace_back(std::move(npcObj));
    }
    return result;
}

// Accept only an echo of this exact write and an outcome its action can have.
std::string BglWrite::decode(std::string_view argBody, const json::Value& argExpected) {
    const auto reply = json::parse(argBody, {4096, 3, 512, 1, 12});
    const auto* request = reply.find("request");
    const auto* outcome = reply.find("outcome");
    const auto* ok = reply.find("ok");
    const auto* type = reply.find("type");
    if (reply.as_object().size() != 4 || !request || !outcome || !ok || !type || !ok->as_bool() ||
        type->as_string() != "bgl.action.v1.result" || request->as_object().size() != argExpected.as_object().size())
        throw std::invalid_argument{"invalid Background Life action reply"};
    // Compare every echoed field regardless of JSON object order.
    for (const auto& [key, value] : argExpected.as_object()) {
        const auto* echoed = request->find(key);
        if (!echoed || *echoed != value) throw std::invalid_argument{"wrong Background Life action owner"};
    }
    const auto& action = argExpected.find("action")->as_string();
    const auto& value = outcome->as_string();
    static const std::set<std::string> run{"queued", "already_pending", "not_on_roster", "life_disabled", "no_game_time"};
    static const std::set<std::string> remove{"removed", "not_on_roster"};
    static const std::set<std::string> enrol{"enrolled", "already_enrolled", "full", "unknown_npc"};
    const auto& allowed = action == "run" ? run : action == "remove" ? remove : enrol;
    if (!allowed.contains(value)) throw std::invalid_argument{"invalid Background Life outcome"};
    return value;
}

}  // namespace synth
