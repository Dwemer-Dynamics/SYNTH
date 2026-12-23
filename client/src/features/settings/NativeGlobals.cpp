// Validate a paired settings response and project only the eight switches and the fixed Chat and Context settings.
#include "features/settings/NativeGlobals.h"

#include <algorithm>
#include <charconv>
#include <optional>
#include <unordered_set>

namespace synth::client {
namespace {
// The setting tokens after the eight switch digits, or nothing when any token is malformed or out of range.
std::optional<std::array<std::uint64_t, globalSettings.size()>> tokens(std::string_view argCode) {
    if (argCode.size() < globalSwitches.size() ||
        argCode.substr(0, globalSwitches.size()).find_first_not_of("01") != std::string_view::npos) return {};
    std::array<std::uint64_t, globalSettings.size()> numbers{};
    auto rest = argCode.substr(globalSwitches.size());
    for (std::size_t i = 0; i < globalSettings.size(); ++i) {
        if (rest.empty() || rest.front() != ':') return {};
        rest.remove_prefix(1);
        const auto token = rest.substr(0, std::min(rest.find(':'), rest.size()));
        if (token.empty() || token.size() > 3 || (token.size() > 1 && token.front() == '0') ||
            token.find_first_not_of("0123456789") != std::string_view::npos) return {};
        std::from_chars(token.data(), token.data() + token.size(), numbers[i]);
        if (numbers[i] < globalSettings[i].minimum || numbers[i] > globalSettings[i].maximum) return {};
        rest.remove_prefix(token.size());
    }
    if (!rest.empty()) return {};
    return numbers;
}
}  // namespace

bool NativeGlobals::validCode(std::string_view argCode) {
    return tokens(argCode).has_value();
}

bool NativeGlobals::validFavoriteKey(std::string_view argKey) {
    if (argKey.empty() || argKey.size() > 64) return false;
    bool segmentStart = true;
    for (const char ch : argKey) {
        if (segmentStart) {
            if (ch < 'A' || ch > 'Z') return false;
            segmentStart = false;
        } else if (ch == '@') {
            segmentStart = true;
        } else if (!((ch >= 'A' && ch <= 'Z') || (ch >= '0' && ch <= '9') || ch == '_')) {
            return false;
        }
    }
    return !segmentStart;
}

std::string NativeGlobals::encode(const json::Value& argValues) {
    const auto value = [&](std::string_view argKey) -> const json::Value& {
        if (auto found = argValues.find(argKey)) return *found;
        throw std::invalid_argument{"missing setting"};
    };
    if (argValues.as_object().size() != globalSwitches.size() + globalSettings.size())
        throw std::invalid_argument{"invalid settings snapshot"};
    std::string code;
    for (auto key : globalSwitches) code += value(key).as_bool() ? '1' : '0';
    for (const auto& setting : globalSettings) {
        const auto& item = value(setting.key);
        std::uint64_t number{};
        if (setting.flag) {
            number = item.as_bool() ? 1 : 0;
        } else if (!setting.options.front().empty()) {
            const auto found = std::find(setting.options.begin(), setting.options.end(), item.as_string());
            if (found == setting.options.end() || found->empty()) throw std::invalid_argument{"invalid choice"};
            number = static_cast<std::uint64_t>(found - setting.options.begin());
        } else {
            number = item.as_uint64();
        }
        if (number < setting.minimum || number > setting.maximum) throw std::invalid_argument{"setting out of range"};
        code += ':' + std::to_string(number);
    }
    return code;
}

json::Value::Object NativeGlobals::project(std::string_view argCode) {
    const auto numbers = tokens(argCode);
    if (!numbers) throw std::invalid_argument{"invalid draft code"};
    json::Value::Object values;
    for (std::size_t i = 0; i < globalSwitches.size(); ++i)
        values.emplace_back(std::string{globalSwitches[i]}, argCode[i] == '1');
    for (std::size_t i = 0; i < globalSettings.size(); ++i) {
        const auto& setting = globalSettings[i];
        const auto number = (*numbers)[i];
        values.emplace_back(std::string{setting.key}, setting.flag ? json::Value{number == 1}
            : !setting.options.front().empty() ? json::Value{std::string{setting.options[number]}} : json::Value{number});
    }
    return values;
}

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
        const auto parsed = json::parse(argCommand, {1024, 2, 256, 1, 6});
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
        if (!bits->is_string() || !validCode(bits->as_string())) return false;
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
    const auto reply = json::parse(argBody, {12288, 3, 128, 60, 80});
    const auto field = [](const json::Value& argObject, std::string_view argName) -> const json::Value& {
        if (auto value = argObject.find(argName)) return *value;
        throw std::invalid_argument{"missing settings field"};
    };
    const auto grant = reply.find("edit");
    const auto favorites = reply.find("favorites");
    const auto favoritesKeys = reply.find("favorites_keys");
    if (favorites && favoritesKeys) throw std::invalid_argument{"ambiguous favorites"};
    if (reply.as_object().size() != argExpected.size() + (grant ? 4 : 3) + ((favorites || favoritesKeys) ? 1 : 0) ||
        !field(reply, "ok").as_bool())
        throw std::invalid_argument{"invalid settings reply"};
    for (const auto& [name, value] : argExpected)
        if (field(reply, name) != value) throw std::invalid_argument{"wrong settings owner"};
    const auto& revision = field(reply, "revision").as_string();
    const auto& values = field(reply, "values");
    if (revision.size() != 64 || revision.find_first_not_of("0123456789abcdef") != std::string::npos)
        throw std::invalid_argument{"invalid settings snapshot"};
    const auto observed = encode(values);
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
    } else if (favoritesKeys) {
        if (!expected.empty() || !favoritesKeys->is_array())
            throw std::invalid_argument{"invalid favorites_keys"};
        const auto& items = favoritesKeys->as_array();
        if (items.size() > 60) throw std::invalid_argument{"too many favorites_keys"};
        std::unordered_set<std::string_view> seen;
        seen.reserve(items.size());
        json::Value::Array validated;
        validated.reserve(items.size());
        for (const auto& item : items) {
            if (!item.is_string() || !validFavoriteKey(item.as_string()) || !seen.insert(item.as_string()).second)
                throw std::invalid_argument{"invalid favorite key"};
            validated.emplace_back(item.as_string());
        }
        message.emplace_back("favorites_keys", std::move(validated));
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
