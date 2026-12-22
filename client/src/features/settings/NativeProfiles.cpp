// Validate a paired settings response and project only the supported profiles.
#include <algorithm>
#include <charconv>
#include <set>
#include "features/settings/NativeProfiles.h"
#include "net/http.hpp"

namespace synth::client {

// Only the view ids cross the DOM boundary. The host supplies all session data.
json::Value::Object NativeProfiles::owner() const {
    return {{"type", "settings.profiles.v1"}, {"opening", std::to_string(opening)},
            {"generation", std::to_string(generation)}, {"request", request}};
}

namespace {
// Only the group and field names published by the paired server can be selected.
const json::Value& required(const json::Value& argObject, std::string_view argKey) {
    if (auto value = argObject.find(argKey)) return *value;
    throw std::invalid_argument{"missing model field"};
}

// Reject additional members at every level before a projection crosses into the view.
void validateModels(const json::Value& argValues) {
    const auto check = [](bool argValid) {
        if (!argValid) throw std::invalid_argument{"invalid model choices"};
    };
    check(argValues.as_object().size() == 6);
    std::set<std::string> modes;
    for (const auto kind : {"llm", "tts", "stt", "itt", "modes"}) {
        const bool mode = std::string_view{kind} == "modes";
        const auto& items = required(argValues, kind).as_array();
        check(items.size() <= (mode ? 8U : 200U));
        std::set<std::uint64_t> ids;
        for (const auto& item : items) {
            const auto& parts = item.as_array();
            check(parts.size() == (mode ? 3U : 2U) && parts[1].as_string().size() <= 320);
            const auto id = parts[0].as_uint64();
            check(id && id <= 2147483647 && ids.insert(id).second);
            if (mode) {
                check(parts[2].is_bool());
                modes.insert("mode" + std::to_string(id));
            }
        }
    }
    const auto& groups = required(argValues, "groups").as_array();
    check(!groups.empty() && groups.size() <= 257);
    std::set<std::uint64_t> ids, slots;
    for (const auto& group : groups) {
        const auto id = required(group, "id").as_uint64();
        check(((id == 0) == ids.empty()) && id <= 2147483647 && ids.insert(id).second &&
            group.as_object().size() == 4 && required(group, "label").as_string().size() <= 320 &&
            required(group, "enabled").is_bool());
        const auto& fields = required(group, "fields").as_object();
        check(fields.size() == modes.size() + (id ? 10U : 4U));
        for (const auto& [key, value] : fields) {
            check(value.as_uint64() <= 2147483647 && (modes.contains(key) || key == "vision" ||
                (id ? key == "slot" || key == "voice" || key == "primary" || key == "secondary" ||
                      key == "tertiary" || key == "fourth" || key == "fallback" || key == "second" || key == "third"
                    : key == "speech" || key == "player" || key == "life")));
            if (key == "slot" && value.as_uint64()) check(slots.insert(value.as_uint64()).second);
        }
    }
}

// A removed or foreign connector cannot be submitted, even if the page changes its option list.
bool selectable(const json::Value& argValues, std::uint64_t argProfile, const std::string& argKey, std::uint64_t argChoice) {
    bool found{};
    for (const auto& group : required(argValues, "groups").as_array()) {
        const auto& fields = required(group, "fields");
        if (required(group, "id").as_uint64() == argProfile)
            found = required(fields, argKey).as_uint64() != argChoice;
        if (argKey == "slot" && argChoice && fields.find("slot") && required(fields, "slot").as_uint64() == argChoice)
            return false;
    }
    if (!found || !argChoice) return found && argKey != "primary";
    if (argKey == "slot") return argChoice <= 4;
    const auto kind = argKey == "voice" || argKey == "player" ? "tts" : argKey == "vision" ? "itt" :
        argKey == "speech" ? "stt" : "llm";
    for (const auto& item : required(argValues, kind).as_array())
        if (item.as_array()[0].as_uint64() == argChoice) return true;
    return false;
}

// Code points of valid UTF-8 text. The parser already rejected malformed sequences.
std::size_t characters(std::string_view argText) {
    return static_cast<std::size_t>(std::ranges::count_if(argText, [](char argByte) {
        return (static_cast<unsigned char>(argByte) & 0xC0U) != 0x80U;
    }));
}

// A declared setting key, as the server catalog names it.
bool settingKey(std::string_view argKey) {
    return !argKey.empty() && argKey.size() <= 96 && argKey.find_first_not_of(
        "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_@.-") == std::string_view::npos;
}

bool hexHash(const json::Value& argValue) {
    return argValue.is_string() && argValue.as_string().size() == 64 &&
        argValue.as_string().find_first_not_of("0123456789abcdef") == std::string::npos;
}

// Name text the editor may store: 1–128 characters without control characters.
bool profileLabel(const json::Value& argValue) {
    if (!argValue.is_string()) return false;
    const auto& text = argValue.as_string();
    const auto first = text.find_first_not_of(" \t");
    return first != std::string::npos && characters(text) <= 128 &&
        std::ranges::none_of(text, [](char argByte) { return static_cast<unsigned char>(argByte) < 0x20U || argByte == 0x7F; });
}

// A scalar setting value the reply may carry, or null.
bool settingScalar(const json::Value& argValue) {
    return argValue.is_null() || argValue.is_bool() || argValue.is_number() ||
        (argValue.is_string() && argValue.as_string().size() <= 1024);
}
}  // namespace

std::string_view NativeProfiles::wireType() const {
    if (!editor.empty())
        return editor == "read" ? "settings.profile.v1" : editor == "save" ? "settings.profile.save.v1" :
            editor == "create" ? "settings.profile.create.v1" : "settings.profile.delete.v1";
    if (models) return expected.empty() ? "settings.models.v1" : "settings.models.save.v1";
    return expected.empty() ? "settings.profiles.v1" : "settings.profiles.save.v1";
}

// Admit one editor operation. Writes follow the last editor read and name only the profile it showed.
bool NativeProfiles::acceptEditor(const json::Value& argCommand, const NativeProfiles* argPrevious) {
    constexpr std::uint64_t maxRequest = 9007199254740991ULL;
    const auto& members = argCommand.as_object();
    const auto& op = required(argCommand, "editor").as_string();
    const auto next = required(argCommand, "request").as_uint64();
    if (required(argCommand, "type").as_string() != "settings.profiles.v1" ||
        required(argCommand, "opening").as_string() != std::to_string(opening) ||
        required(argCommand, "generation").as_string() != std::to_string(generation) ||
        next < request || next > maxRequest) return false;
    json::Value::Object fields;
    if (op == "read") {
        if (members.size() != 6) return false;
        const auto id = required(argCommand, "profile").as_uint64();
        if (id > 2147483647) return false;
        fields.emplace_back("profile", id);
    } else {
        if ((op != "save" && op != "create" && op != "delete") || !argPrevious || argPrevious->editor.empty() ||
            argPrevious->revision.empty() || opening != argPrevious->opening || generation != argPrevious->generation ||
            next != request || next != argPrevious->request + 1 ||
            required(argCommand, "base").as_uint64() != argPrevious->request) return false;
        std::size_t used = 6;
        if (op != "create") {
            if (required(argCommand, "profile").as_uint64() != argPrevious->shown) return false;
            fields.emplace_back("profile", argPrevious->shown);
            fields.emplace_back("expected", argPrevious->revision);
            ++used;
        }
        if (op == "create") {
            if (!profileLabel(required(argCommand, "label"))) return false;
            fields.emplace_back("label", required(argCommand, "label"));
            ++used;
        }
        if (op == "save") {
            std::size_t changes{};
            if (const auto label = argCommand.find("label")) {
                if (!profileLabel(*label)) return false;
                fields.emplace_back("label", *label);
                ++changes;
            }
            if (const auto slot = argCommand.find("slot")) {
                if (slot->as_uint64() > 4) return false;
                fields.emplace_back("slot", slot->as_uint64());
                ++changes;
            }
            if (const auto prompt = argCommand.find("prompt")) {
                if (characters(prompt->as_string()) > 2000 || prompt->as_string().find('\0') != std::string::npos) return false;
                fields.emplace_back("prompt", *prompt);
                ++changes;
            }
            std::set<std::string> keys;
            if (const auto set = argCommand.find("set")) {
                const auto& values = set->as_object();
                if (values.empty() || values.size() > 200) return false;
                for (const auto& [key, value] : values)
                    if (!settingKey(key) || !keys.insert(key).second || !(value.is_bool() || value.is_number() ||
                        (value.is_string() && value.as_string().size() <= 512))) return false;
                fields.emplace_back("set", *set);
                ++changes;
            }
            if (const auto clear = argCommand.find("clear")) {
                const auto& names = clear->as_array();
                if (names.empty() || names.size() > 200) return false;
                for (const auto& name : names)
                    if (!settingKey(name.as_string()) || !keys.insert(name.as_string()).second) return false;
                fields.emplace_back("clear", *clear);
                ++changes;
            }
            if (!changes || keys.size() > 200) return false;
            used += changes;
        }
        if (members.size() != used) return false;
        expected = argPrevious->revision;
        shown = argPrevious->shown;
        editorIds = argPrevious->editorIds;
    }
    editor = op;
    editorFields = std::move(fields);
    request = next;
    return true;
}

// Compare the complete command to the last view and its acknowledged catalog.
bool NativeProfiles::accept(std::string_view argCommand, const NativeProfiles* argPrevious) {
    constexpr std::uint64_t maxRequest = 9007199254740991ULL;
    if (!request || request > maxRequest) return false;
    auto command = owner();
    if (argCommand.find(R"(,"editor":")") != std::string_view::npos) {
        try {
            // Depth counts every value: the command, its members, then set values and clear names.
            return acceptEditor(json::parse(argCommand, {4096, 3, 4096, 200, 210}), argPrevious);
        } catch (const std::exception&) {
            return false;
        }
    }
    if (argCommand.find(R"(,"models":true)") != std::string_view::npos) {
        try {
            const auto parsed = json::parse(argCommand, {512, 2, 64, 1, 9});
            const auto next = required(parsed, "request").as_uint64();
            if (next < request || next > maxRequest) return false;
            command.back().second = next;
            command.emplace_back("models", true);
            if (parsed.find("base")) {
                if (!argPrevious || !argPrevious->models || argPrevious->edit.empty() || opening != argPrevious->opening ||
                    generation != argPrevious->generation || next != request || next != argPrevious->request + 1) return false;
                profile = required(parsed, "profile").as_uint64();
                selection = required(parsed, "field").as_string();
                choice = required(parsed, "choice").as_uint64();
                if (!selectable(argPrevious->catalog, profile, selection, choice)) return false;
                command.emplace_back("base", argPrevious->request);
                command.emplace_back("profile", profile);
                command.emplace_back("field", selection);
                command.emplace_back("choice", choice);
                expected = argPrevious->edit;
            }
            if (argCommand != json::write(command)) return false;
            models = true;
            request = next;
            return true;
        } catch (const std::exception&) {
            return false;
        }
    }
    // A dropped bridge command can leave a gap. Only a canonical read may skip ahead.
    const auto separator = argCommand.rfind(':');
    if (separator != std::string_view::npos && argCommand.back() == '}') {
        const auto end = argCommand.data() + argCommand.size() - 1;
        std::uint64_t next{};
        const auto parsed = std::from_chars(argCommand.data() + separator + 1, end, next);
        if (parsed.ec == std::errc{} && parsed.ptr == end) {
            if (next < request || next > maxRequest) return false;
            command.back().second = next;
            if (argCommand != json::write(command)) return false;
            request = next;
            return true;
        }
    }
    if (!profileEditNegotiated || !argPrevious || argPrevious->models || argPrevious->edit.empty() || opening != argPrevious->opening ||
        generation != argPrevious->generation || request != argPrevious->request + 1) return false;
    command.emplace_back("base", argPrevious->request);
    command.emplace_back("memory", !argPrevious->memory);
    if (argCommand != json::write(command)) return false;
    expected = argPrevious->edit;
    profile = argPrevious->profile;
    memory = !argPrevious->memory;
    return true;
}

// No error text, even on malformed responses.
std::string NativeProfiles::unavailable() const {
    auto message = owner();
    message.emplace_back("ok", false);
    return json::write(message);
}

// Decode a bounded answer and compare every echoed owner field before publishing a profile.
std::string NativeProfiles::decode(std::string_view argBody, const json::Value::Object& argExpected) {
    if (!editor.empty()) return decodeEditor(argBody, argExpected);
    const auto reply = json::parse(argBody, {524288, 6, 512, 257, models ? 18U : 12U});
    const auto field = [](const json::Value& argObject, std::string_view argName) -> const json::Value& {
        if (auto value = argObject.find(argName)) return *value;
        throw std::invalid_argument{"missing settings field"};
    };
    const auto stamp = reply.find("edit");
    if (models) {
        if (!stamp || reply.as_object().size() != argExpected.size() + 3 || !field(reply, "ok").as_bool() ||
            stamp->as_string().size() != 64 || stamp->as_string().find_first_not_of("0123456789abcdef") != std::string::npos ||
            stamp->as_string() == expected) throw std::invalid_argument{"invalid model receipt"};
        for (const auto& [name, value] : argExpected)
            if (field(reply, name) != value) throw std::invalid_argument{"wrong model owner"};
        const auto& values = field(reply, "values");
        validateModels(values);
        if (!expected.empty()) {
            bool confirmed{};
            for (const auto& group : field(values, "groups").as_array())
                if (field(group, "id").as_uint64() == profile)
                    confirmed = field(field(group, "fields"), selection).as_uint64() == choice;
            if (!confirmed) throw std::invalid_argument{"unconfirmed model change"};
        }
        auto message = owner();
        message.emplace_back("ok", true);
        message.emplace_back("models", values);
        catalog = values;
        edit = stamp->as_string();
        return json::write(message);
    }
    if (stamp && !profileEditNegotiated) throw std::invalid_argument{"unexpected profile edit"};
    if (reply.as_object().size() != argExpected.size() + (stamp ? 4 : 3) || !field(reply, "ok").as_bool())
        throw std::invalid_argument{"invalid settings reply"};
    for (const auto& [name, value] : argExpected)
        if (field(reply, name) != value) throw std::invalid_argument{"wrong settings owner"};
    const auto& revision = field(reply, "revision").as_string();
    const auto& values = field(reply, "values");
    if (revision.size() != 64 || revision.find_first_not_of("0123456789abcdef") != std::string::npos ||
        values.as_object().size() != 4 || !field(values, "assigned").is_bool())
        throw std::invalid_argument{"invalid profile snapshot"};
    const auto slot = field(values, "slot").as_uint64();
    const auto& mode = field(values, "mode").as_string();
    if (slot < 1 || slot > 4 || (mode != "slots" && mode != "rotate" && mode != "named"))
        throw std::invalid_argument{"invalid profile control"};
    std::set<std::uint64_t> ids;
    std::uint64_t assigned{};
    bool enabled{};
    unsigned current{}, defaults{}, slotted{};
    for (const auto& row : field(values, "profiles").as_array()) {
        const auto id = field(row, "id").as_uint64();
        const auto position = field(row, "slot").as_uint64();
        const auto& models = field(row, "models").as_array();
        const bool selected = field(row, "current").as_bool();
        const bool fallback = field(row, "default").as_bool();
        if (row.as_object().size() != 9 || !id || id > 2147483647 || !ids.insert(id).second ||
            position > 2147483647 || (!position && !selected) || models.size() != 4 ||
            !field(row, "label").is_string() || !field(row, "memory").is_bool() ||
            !field(row, "rotation").is_bool() || field(row, "backups").as_uint64() > 3 ||
            (selected && !field(values, "assigned").as_bool() && !fallback))
            throw std::invalid_argument{"invalid profile"};
        for (const auto& model : models)
            if (!model.is_bool()) throw std::invalid_argument{"invalid model slot"};
        if (selected && position && field(values, "assigned").as_bool()) {
            assigned = id;
            enabled = field(row, "memory").as_bool();
        }
        current += selected;
        defaults += fallback;
        slotted += position != 0;
    }
    if (current != 1 || defaults > 1 || slotted > 256)
        throw std::invalid_argument{"ambiguous profile"};
    auto message = owner();
    if (stamp && (!assigned || stamp->as_string().size() != 64 ||
        stamp->as_string().find_first_not_of("0123456789abcdef") != std::string::npos))
        throw std::invalid_argument{"invalid profile revision"};
    if (!expected.empty() && (!stamp || stamp->as_string() == expected || profile != assigned || memory != enabled))
        throw std::invalid_argument{"unconfirmed profile change"};
    edit = stamp ? stamp->as_string() : "";
    editorIds.assign(ids.begin(), ids.end());
    profile = assigned;
    memory = enabled;
    message.emplace_back("editable", stamp != nullptr);
    message.emplace_back("ok", true);
    message.emplace_back("revision", revision);
    message.emplace_back("values", values);
    return json::write(message);
}

// Check the whole editor snapshot. Only an outcome that fits the operation reaches the view.
std::string NativeProfiles::decodeEditor(std::string_view argBody, const json::Value::Object& argExpected) {
    // reply > values > profile > settings > setting > options > option is seven levels.
    const auto reply = json::parse(argBody, {524288, 7, 8192, 400, 16});
    const auto field = [](const json::Value& argObject, std::string_view argName) -> const json::Value& {
        if (auto value = argObject.find(argName)) return *value;
        throw std::invalid_argument{"missing editor field"};
    };
    const auto check = [](bool argValid) {
        if (!argValid) throw std::invalid_argument{"invalid profile editor reply"};
    };
    const auto& outcome = field(reply, "outcome").as_string();
    const auto note = reply.find("message");
    const bool refusal = outcome == "conflict" || outcome == "refused";
    check(field(reply, "ok").as_bool() && reply.as_object().size() == argExpected.size() + (note ? 4 : 3) &&
        (note != nullptr) == refusal && (!note || (!note->as_string().empty() && note->as_string().size() <= 800)));
    for (const auto& [name, value] : argExpected)
        check(field(reply, name) == value);
    check(editor == "read" ? outcome == "read" : editor == "save" ? outcome == "saved" || refusal :
        editor == "create" ? outcome == "created" || outcome == "refused" : outcome == "deleted" || refusal);
    const auto& values = field(reply, "values");
    const auto& rows = field(values, "profiles").as_array();
    check(values.as_object().size() == 2 && !rows.empty() && rows.size() <= 256);
    std::set<std::uint64_t> ids;
    for (const auto& row : rows) {
        const auto id = field(row, "id").as_uint64();
        check(row.as_object().size() == 5 && id && id <= 2147483647 && ids.insert(id).second &&
            field(row, "label").as_string().size() <= 512 && field(row, "slot").as_uint64() <= 2147483647 &&
            field(row, "npc").is_bool() && field(row, "narrator").is_bool());
    }
    const auto& profile = field(values, "profile");
    const auto id = field(profile, "id").as_uint64();
    const auto& label = field(profile, "label");
    const auto& prompt = field(profile, "prompt");
    check(profile.as_object().size() == 8 && ids.contains(id) && hexHash(field(profile, "revision")) &&
        (label.is_null() || label.as_string().size() <= 512) && field(profile, "slot").as_uint64() <= 2147483647 &&
        (prompt.is_null() || characters(prompt.as_string()) <= 2000) &&
        field(profile, "npc").is_bool() && field(profile, "narrator").is_bool());
    const auto& settings = field(profile, "settings").as_array();
    check(settings.size() <= 400);
    std::set<std::string> keys;
    for (const auto& setting : settings) {
        const auto& type = field(setting, "type").as_string();
        const auto options = setting.find("options");
        std::size_t size = 6 + (options ? 1 : 0);
        for (const auto limit : {"min", "max"})
            if (const auto bound = setting.find(limit)) {
                check(bound->is_number());
                ++size;
            }
        check(setting.as_object().size() == size && settingKey(field(setting, "key").as_string()) &&
            keys.insert(field(setting, "key").as_string()).second && field(setting, "label").as_string().size() <= 512 &&
            (type == "boolean" || type == "integer" || type == "number" || type == "select") &&
            (options != nullptr) == (type == "select") && field(setting, "present").is_bool() &&
            settingScalar(field(setting, "value")) && settingScalar(field(setting, "global")));
        if (options) {
            check(!options->as_array().empty() && options->as_array().size() <= 64);
            for (const auto& option : options->as_array()) check(option.as_string().size() <= 512);
        }
    }
    // A saved write must show the written profile at a new revision. A deleted one must be gone.
    if (outcome == "saved") check(id == shown && field(profile, "revision").as_string() != expected);
    if (outcome == "deleted") check(!ids.contains(shown));
    if (outcome == "created") check(!std::ranges::binary_search(editorIds, id));
    revision = field(profile, "revision").as_string();
    shown = id;
    editorIds.assign(ids.begin(), ids.end());
    auto message = owner();
    message.emplace_back("editor", editor);
    message.emplace_back("ok", true);
    message.emplace_back("outcome", outcome);
    if (note) message.emplace_back("message", *note);
    message.emplace_back("values", values);
    return json::write(message);
}

}  // namespace synth::client
