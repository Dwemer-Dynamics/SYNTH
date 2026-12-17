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

// Compare the complete command with the only allowed transition. Never take an id from script.
bool NativeProfiles::accept(std::string_view argCommand, const NativeProfiles* argPrevious) {
    constexpr std::uint64_t maxRequest = 9007199254740991ULL;
    if (!request || request > maxRequest) return false;
    auto command = owner();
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
    if (!profileEditNegotiated || !argPrevious || argPrevious->edit.empty() || opening != argPrevious->opening ||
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
    const auto reply = json::parse(argBody, {524288, 6, 512, 257, 12});
    const auto field = [](const json::Value& argObject, std::string_view argName) -> const json::Value& {
        if (auto value = argObject.find(argName)) return *value;
        throw std::invalid_argument{"missing settings field"};
    };
    const auto stamp = reply.find("edit");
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
    profile = assigned;
    memory = enabled;
    message.emplace_back("editable", stamp != nullptr);
    message.emplace_back("ok", true);
    message.emplace_back("revision", revision);
    message.emplace_back("values", values);
    return json::write(message);
}

}  // namespace synth::client
