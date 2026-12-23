// Validate flat NPC editor commands and replies. Only the shown NPC's projection crosses into the view.
#include <algorithm>
#include <array>
#include <optional>
#include <set>
#include "features/settings/NativeNpcEditor.h"

namespace synth::client {

namespace {
constexpr std::array columnNames{"core", "npc_static_bio", "appearance", "personality", "occupation", "speechstyle",
                                 "voiceid", "tags", "worldknowledge_tags", "emote_moods"};
constexpr std::size_t textLimit = 8000;
constexpr std::uint64_t maxRecord = 2147483647;

const json::Value& required(const json::Value& argObject, std::string_view argKey) {
    if (auto value = argObject.find(argKey)) return *value;
    throw std::invalid_argument{"missing npc editor field"};
}

// Code points of valid UTF-8 text. The parser already rejected malformed sequences.
std::size_t characters(std::string_view argText) {
    return static_cast<std::size_t>(std::ranges::count_if(argText, [](char argByte) {
        return (static_cast<unsigned char>(argByte) & 0xC0U) != 0x80U;
    }));
}

bool controlFree(std::string_view argText) {
    return std::ranges::none_of(argText, [](char argByte) { return static_cast<unsigned char>(argByte) < 0x20U || argByte == 0x7F; });
}

// Text one column may hold here: at most 8000 bytes without NUL; the voice type is one line of 256 characters.
bool columnText(std::string_view argColumn, const json::Value& argValue) {
    if (!argValue.is_string()) return false;
    const auto& text = argValue.as_string();
    if (text.size() > textLimit || text.find('\0') != std::string::npos) return false;
    return argColumn != "voiceid" || (characters(text) <= 256 && controlFree(text));
}

bool hexHash(const json::Value& argValue) {
    return argValue.is_string() && argValue.as_string().size() == 64 &&
        argValue.as_string().find_first_not_of("0123456789abcdef") == std::string::npos;
}

bool shownText(const json::Value& argValue, std::size_t argLimit) {
    return argValue.is_string() && argValue.as_string().size() <= argLimit;
}

// A JSON integer of either sign, or nothing.
std::optional<std::int64_t> integer(const json::Value& argValue) {
    if (const auto* value = std::get_if<std::int64_t>(&argValue.storage())) return *value;
    if (const auto* value = std::get_if<std::uint64_t>(&argValue.storage()); value && *value <= 9007199254740991ULL)
        return static_cast<std::int64_t>(*value);
    return std::nullopt;
}

bool record(const json::Value& argValue) {
    const auto value = integer(argValue);
    return value && *value >= 1 && static_cast<std::uint64_t>(*value) <= maxRecord;
}

// One listed character: an id and a name.
bool character(const json::Value& argValue) {
    return argValue.as_object().size() == 2 && record(required(argValue, "id")) && shownText(required(argValue, "name"), 512);
}
}  // namespace

json::Value::Object NativeNpcEditor::owner() const {
    return {{"type", "settings.npc.v1"}, {"opening", std::to_string(opening)},
            {"generation", std::to_string(generation)}, {"request", request}};
}

std::string_view NativeNpcEditor::wireType() const {
    if (editor == "save") return "settings.npc.save.v1";
    if (editor == "relations") return "settings.npc.relations.v1";
    if (editor == "relation") return "settings.npc.relation.v1";
    if (editor == "relationSave") return "settings.npc.relation.save.v1";
    if (editor == "schedules") return "settings.npc.schedules.v1";
    if (editor == "history") return "settings.npc.history.v1";
    if (editor == "historyAdd") return "settings.npc.history.add.v1";
    return "settings.npc.v1";
}

json::Value::Object NativeNpcEditor::fields() const {
    json::Value::Object fields{{"actor", actor}, {"plugin", plugin}};
    if (editor == "save") {
        fields.emplace_back("npc", shown);
        fields.emplace_back("expected", expected);
        fields.emplace_back("columns", columns);
    }
    fields.insert(fields.end(), tabFields.begin(), tabFields.end());
    return fields;
}

bool NativeNpcEditor::accept(std::string_view argCommand, const NativeNpcEditor* argPrevious) {
    constexpr std::uint64_t maxRequest = 9007199254740991ULL;
    if (!request || request > maxRequest) return false;
    try {
        // Depth counts the command, its members, then the column texts.
        const auto command = json::parse(argCommand, {32768, 3, 16384, 1, 16});
        const auto& members = command.as_object();
        const auto& op = required(command, "editor").as_string();
        const auto next = required(command, "request").as_uint64();
        if (required(command, "type").as_string() != "settings.npc.v1" ||
            required(command, "opening").as_string() != std::to_string(opening) ||
            required(command, "generation").as_string() != std::to_string(generation) ||
            next < request || next > maxRequest) return false;
        if (op == "read") {
            const auto& name = required(command, "target").as_string();
            if (members.size() != 6 || name.empty() || name.size() > 64) return false;
            target = name;
            // A refresh of the same listed NPC keeps the shown pair; decode drops it if the NPC changed.
            if (argPrevious && argPrevious->target == name) {
                shown = argPrevious->shown;
                pairOther = argPrevious->pairOther;
                pairReversed = argPrevious->pairReversed;
                pairRevision = argPrevious->pairRevision;
            }
            editor = op;
            request = next;
            return true;
        }
        // Every other operation follows the last answered one and keeps its NPC, placement and shown pair.
        if (!argPrevious || argPrevious->editor.empty() || argPrevious->revision.empty() || !argPrevious->shown ||
            opening != argPrevious->opening || generation != argPrevious->generation || next != request ||
            next != argPrevious->request + 1 || required(command, "base").as_uint64() != argPrevious->request) return false;
        std::size_t used = 6;
        if (op == "save") {
            const auto& changes = required(command, "columns").as_object();
            if (changes.empty() || changes.size() > columnNames.size()) return false;
            std::set<std::string> seen;
            for (const auto& [name, value] : changes)
                if (std::ranges::find(columnNames, name) == columnNames.end() || !seen.insert(name).second ||
                    !columnText(name, value)) return false;
            columns = changes;
            used = 7;
        } else if (op == "relations") {
            const auto& query = required(command, "query").as_string();
            const auto offset = required(command, "offset").as_uint64();
            if (query.size() > 64 || !controlFree(query) || offset > 100000 || offset % 8) return false;
            tabFields = {{"query", query}, {"offset", offset}};
            used = 8;
        } else if (op == "relation" || op == "relationSave") {
            const auto other = required(command, "other").as_uint64();
            const auto reversed = required(command, "reversed").as_bool();
            if (!other || other > maxRecord) return false;
            tabFields = {{"other", other}, {"reversed", reversed}};
            used = 8;
            if (op == "relationSave") {
                // Only the pair the last answer showed, at its revision. The server validates the values themselves.
                const auto affinity = integer(required(command, "affinity"));
                const auto& type = required(command, "relationType").as_string();
                const auto& detail = required(command, "relationDetail").as_string();
                const auto& info = required(command, "customInfo").as_string();
                if (argPrevious->pairRevision < 0 || other != argPrevious->pairOther || reversed != argPrevious->pairReversed ||
                    !affinity || *affinity < -100 || *affinity > 100 || type.size() > 64 || !controlFree(type) ||
                    detail.size() > 2048 || info.size() > 16384 || detail.find('\0') != std::string::npos ||
                    info.find('\0') != std::string::npos) return false;
                tabFields.emplace_back("expected", static_cast<std::uint64_t>(argPrevious->pairRevision));
                tabFields.emplace_back("relation_type", type);
                tabFields.emplace_back("affinity", *affinity);
                tabFields.emplace_back("relation_detail", detail);
                tabFields.emplace_back("custom_info", info);
                tabFields.emplace_back("locked", required(command, "locked").as_bool());
                used = 13;
            }
        } else if (op == "history") {
            const auto offset = required(command, "offset").as_uint64();
            if (offset > 100000 || offset % 25) return false;
            tabFields = {{"offset", offset}};
            used = 7;
        } else if (op == "historyAdd") {
            // At most 4000 characters without NUL. The server's NpcEditorEvent checks the note itself.
            const auto& note = required(command, "text").as_string();
            if (note.empty() || characters(note) > 4000 || note.find('\0') != std::string::npos) return false;
            tabFields = {{"text", note}};
            used = 7;
        } else if (op == "move") {
            const auto& action = required(command, "op").as_string();
            if (action != "visit" && action != "teleport" && action != "return") return false;
            move = action;
            used = 7;
        } else if (op != "schedules") {
            return false;
        }
        if (members.size() != used) return false;
        actor = argPrevious->actor;
        plugin = argPrevious->plugin;
        shown = argPrevious->shown;
        revision = argPrevious->revision;
        expected = argPrevious->revision;
        target = argPrevious->target;
        pairOther = argPrevious->pairOther;
        pairReversed = argPrevious->pairReversed;
        pairRevision = argPrevious->pairRevision;
        editor = op;
        request = next;
        return true;
    } catch (const std::exception&) {
        return false;
    }
}

std::string NativeNpcEditor::unavailable() const {
    auto message = owner();
    message.emplace_back("editor", editor);
    message.emplace_back("ok", false);
    return json::write(message);
}

// Check a Relationships or Schedules answer and keep the pair a relationship save binds to.
void NativeNpcEditor::decodeTab(const json::Value& argValues, std::string_view argOutcome) {
    const auto check = [](bool argValid) {
        if (!argValid) throw std::invalid_argument{"invalid npc tab reply"};
    };
    const auto& values = argValues.as_object();
    if (editor == "relations") {
        const auto& self = required(argValues, "self");
        const auto& npcs = required(argValues, "npcs").as_array();
        check(argOutcome == "read" && values.size() == 4 && (self.is_null() || record(self)) && npcs.size() <= 8 &&
            required(argValues, "total").as_uint64() <= 100000 + 8 &&
            required(argValues, "offset") == required(json::Value{tabFields}, "offset"));
        for (const auto& npc : npcs) check(character(npc));
        return;
    }
    if (editor == "schedules") {
        const auto& entries = required(argValues, "entries").as_array();
        check(argOutcome == "read" && values.size() == 3 && required(argValues, "available").is_bool() &&
            required(argValues, "meetings").is_bool() && entries.size() <= 32);
        for (const auto& entry : entries) {
            const auto& activity = required(entry, "activity").as_string();
            const auto& place = required(entry, "place");
            check(entry.as_object().size() == 5 && (activity == "sleep" || activity == "work" || activity == "meet") &&
                required(entry, "from").as_uint64() <= 23 && required(entry, "to").as_uint64() <= 23 &&
                (place.is_null() || shownText(place, 512)) && required(entry, "once").is_bool());
        }
        return;
    }
    if (editor == "history" || editor == "historyAdd") {
        const auto& events = required(argValues, "events").as_array();
        const auto offset = editor == "history" ? required(json::Value{tabFields}, "offset").as_uint64() : 0;
        check((editor == "history" ? argOutcome == "read" : argOutcome == "saved" || argOutcome == "refused") &&
            values.size() == 4 && required(argValues, "available").is_bool() && events.size() <= 25 &&
            required(argValues, "total").as_uint64() <= 100000000 && required(argValues, "offset").as_uint64() == offset);
        for (const auto& event : events) {
            const auto& type = required(event, "type").as_string();
            const auto& time = required(event, "time");
            const auto& recipients = required(event, "recipients");
            check(event.as_object().size() == 5 && record(required(event, "id")) &&
                (type == "dialogue" || type == "player.action" || type == "npc.action" || type == "time.skip" ||
                 type == "editor.event" || type == "other") && (time.is_null() || shownText(time, 32)) &&
                shownText(required(event, "text"), 16000) &&
                (recipients.is_null() || (recipients.as_uint64() >= 1 && recipients.as_uint64() <= 12)));
        }
        return;
    }
    const auto& pair = required(argValues, "pair");
    check(values.size() == 1 && (editor == "relation" ? argOutcome == "read" || argOutcome == "refused" :
        argOutcome == "saved" || argOutcome == "conflict" || argOutcome == "refused"));
    if (pair.is_null()) {
        check(argOutcome == "refused");
        pairRevision = -1;
        return;
    }
    const auto other = required(json::Value{tabFields}, "other").as_uint64();
    const bool reversed = required(json::Value{tabFields}, "reversed").as_bool();
    const auto& source = required(pair, "source");
    const auto& target = required(pair, "target");
    const auto affinity = integer(required(pair, "affinity"));
    const auto stored = required(pair, "revision").as_uint64();
    check(pair.as_object().size() == 9 && character(source) && character(target) &&
        required(reversed ? source : target, "id").as_uint64() == other && required(pair, "stored").is_bool() &&
        stored <= maxRecord && shownText(required(pair, "type"), 256) && affinity && *affinity >= -100 && *affinity <= 100 &&
        shownText(required(pair, "relation_detail"), 2048) && shownText(required(pair, "custom_info"), 16384) &&
        required(pair, "locked").is_bool());
    // A saved pair always moves past the revision the save named.
    if (argOutcome == "saved")
        check(static_cast<std::int64_t>(stored) != integer(required(json::Value{tabFields}, "expected")).value_or(-1));
    pairOther = other;
    pairReversed = reversed;
    pairRevision = static_cast<std::int64_t>(stored);
}

std::string NativeNpcEditor::decode(std::string_view argBody, const json::Value::Object& argExpected) {
    // reply > values > npc > texts > text, or reply > values > npcs > npc > name, is five levels.
    const auto reply = json::parse(argBody, {524288, 5, 16384, 32, 16});
    const auto check = [](bool argValid) {
        if (!argValid) throw std::invalid_argument{"invalid npc editor reply"};
    };
    const auto& outcome = required(reply, "outcome").as_string();
    const auto note = reply.find("message");
    const bool refusal = outcome == "conflict" || outcome == "refused";
    check(required(reply, "ok").as_bool() && reply.as_object().size() == argExpected.size() + (note ? 4 : 3) &&
        (note != nullptr) == refusal && (!note || (!note->as_string().empty() && note->as_string().size() <= 800)));
    for (const auto& [name, value] : argExpected)
        check(required(reply, name) == value);
    const auto& values = required(reply, "values");
    if (editor != "read" && editor != "save") {
        decodeTab(values, outcome);
    } else {
        check(editor == "read" ? outcome == "read" : outcome == "saved" || refusal);
        const auto& npc = required(values, "npc");
        const auto id = required(npc, "id").as_uint64();
        const auto& profile = required(npc, "profile");
        const auto& goals = required(npc, "goals");
        check(values.as_object().size() == 1 && npc.as_object().size() == 10 && id && id <= maxRecord &&
            hexHash(required(npc, "revision")) && shownText(required(npc, "name"), 512) &&
            shownText(required(npc, "gender"), 256) && shownText(required(npc, "race"), 512) &&
            shownText(required(npc, "base"), 256) && shownText(required(npc, "refid"), 64) &&
            (profile.is_null() || (shownText(profile, 512) && !profile.as_string().empty())) &&
            (goals.is_null() || shownText(goals, textLimit)));
        const auto& texts = required(npc, "texts");
        check(texts.as_object().size() == columnNames.size());
        for (const auto name : columnNames) {
            const auto& text = required(texts, name);
            check(text.is_null() || columnText(name, text));
        }
        // A read binds later saves to this NPC. A save answer must show the same NPC, at a new revision when saved.
        if (editor == "save") check(id == shown);
        if (outcome == "saved") check(required(npc, "revision").as_string() != expected);
        // Another NPC's pair revision never carries over.
        if (editor == "read" && id != shown) pairRevision = -1;
        revision = required(npc, "revision").as_string();
        shown = id;
    }
    auto message = owner();
    message.emplace_back("editor", editor);
    message.emplace_back("ok", true);
    message.emplace_back("outcome", outcome);
    if (note) message.emplace_back("message", *note);
    message.emplace_back("values", values);
    return json::write(message);
}

}  // namespace synth::client
