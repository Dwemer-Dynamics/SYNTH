// Validate a paired settings response and project only the supported profiles.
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
}  // namespace

// Compare the complete command to the last view and its acknowledged catalog.
bool NativeProfiles::accept(std::string_view argCommand, const NativeProfiles* argPrevious) {
    constexpr std::uint64_t maxRequest = 9007199254740991ULL;
    if (!request || request > maxRequest) return false;
    auto command = owner();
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

}  // namespace synth::client
