// Validate a paired settings response and project only the eight supported switches.
#include "features/settings/NativeGlobals.h"

namespace synth::client {

// Only the view ids cross the DOM boundary. The host supplies all session data.
json::Value::Object NativeGlobals::owner() const {
    return {{"type", "settings.globals.v1"}, {"opening", std::to_string(opening)},
            {"generation", std::to_string(generation)}, {"request", request}};
}

// Save can replace only the snapshot this opening actually received.
bool NativeGlobals::accept(std::string_view argCommand, const NativeGlobals* argPrevious) {
    constexpr std::uint64_t maxRequest = 9007199254740991ULL;
    if (!request || request > maxRequest) return false;
    auto command = owner();
    try {
        const auto parsed = json::parse(argCommand, {512, 2, 64, 1, 6});
        const auto bits = parsed.find("switches");
        // A dropped bridge command can leave a gap. Only a canonical read may skip ahead.
        if (!bits) {
            const auto id = parsed.find("request");
            if (!id) return false;
            const auto next = id->as_uint64();
            if (next < request || next > maxRequest) return false;
            command.back().second = next;
            if (argCommand != json::write(command)) return false;
            request = next;
            return true;
        }
        if (!argPrevious || argPrevious->edit.empty() || opening != argPrevious->opening ||
            generation != argPrevious->generation || request != argPrevious->request + 1) return false;
        if (!bits->is_string() || bits->as_string().size() != 8 ||
            bits->as_string().find_first_not_of("01") != std::string::npos) return false;
        command.emplace_back("base", argPrevious->request);
        command.emplace_back("switches", *bits);
        if (argCommand != json::write(command)) return false;
        switches = bits->as_string();
        expected = argPrevious->edit;
        return true;
    } catch (const std::exception&) {
        return false;
    }
}

// No error text, even on malformed responses.
std::string NativeGlobals::unavailable() const {
    auto message = owner();
    message.emplace_back("ok", false);
    return json::write(message);
}

// Decode a bounded answer and compare every echoed owner field before publishing any switch.
std::string NativeGlobals::decode(std::string_view argBody, const json::Value::Object& argExpected) {
    const auto reply = json::parse(argBody, {2048, 3, 128, 1, 14});
    const auto field = [](const json::Value& argObject, std::string_view argName) -> const json::Value& {
        if (auto value = argObject.find(argName)) return *value;
        throw std::invalid_argument{"missing settings field"};
    };
    const auto grant = reply.find("edit");
    const auto favorites = reply.find("favorites");
    if (reply.as_object().size() != argExpected.size() + (grant ? 4 : 3) + (favorites ? 1 : 0) ||
        !field(reply, "ok").as_bool())
        throw std::invalid_argument{"invalid settings reply"};
    for (const auto& [name, value] : argExpected)
        if (field(reply, name) != value) throw std::invalid_argument{"wrong settings owner"};
    const auto& revision = field(reply, "revision").as_string();
    const auto& values = field(reply, "values");
    if (revision.size() != 64 || revision.find_first_not_of("0123456789abcdef") != std::string::npos ||
        values.as_object().size() != 8) throw std::invalid_argument{"invalid settings snapshot"};
    std::string observed;
    for (auto key : {"BGL_ENABLED", "BGL_AUTO_ENROLL", "BGL_ENCOUNTERS", "BGL_LIFE_ENABLED",
                     "BGL_LIFE_LETTERS", "BGL_CONVERSATIONS", "BGL_DRIVE", "BGL_ECONOMY"}) {
        if (!field(values, key).is_bool()) throw std::invalid_argument{"invalid switch"};
        observed += field(values, key).as_bool() ? '1' : '0';
    }
    if (!switches.empty() && (!grant || observed != switches))
        throw std::invalid_argument{"unconfirmed settings"};
    auto message = owner();
    if (favorites) {
        const auto& positions = favorites->as_string();
        if (!expected.empty() || positions.size() > 8 || positions.find_first_not_of("12345678") != std::string::npos)
            throw std::invalid_argument{"invalid favorites"};
        for (std::size_t i = 0; i < positions.size(); ++i)
            if (positions.find(positions[i]) != i) throw std::invalid_argument{"duplicate favorite"};
        message.emplace_back("favorites", positions);
    }
    if (grant) {
        const auto& stamp = grant->as_string();
        if (stamp.size() != 64 || stamp.find_first_not_of("0123456789abcdef") != std::string::npos)
            throw std::invalid_argument{"invalid settings revision"};
        edit = stamp;
        message.emplace_back("editable", true);
    }
    message.emplace_back("ok", true);
    message.emplace_back("revision", revision);
    message.emplace_back("values", values);
    return json::write(message);
}

}  // namespace synth::client
