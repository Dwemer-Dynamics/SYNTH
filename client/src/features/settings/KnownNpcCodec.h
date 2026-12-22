// Paired read-only placement messages. The caller retains the original request through completion.
#pragma once

#include "protocol/json.hpp"

namespace synth::client {

class KnownNpcCodec final {
public:
    struct Request {
        std::string sessionId, playthroughId;
        std::uint64_t generation{};
        std::string contextRequestId;
        std::uint64_t contextSequence{}, opening{}, requestId{};
        std::string query;
        std::uint64_t offset{}, pageRequestId{};
        std::string pick; // Empty only for a page.
        bool filteredVersion{};
        std::uint32_t profile{}; // Zero selects All.
        bool cards{}; // v3: sixteen card rows. Requires filteredVersion.
    };

    struct Item {
        std::string pick, name, plugin, local;
        // v3 page rows only. Profile zero is Global Settings; portrait is base64 JPEG or empty.
        std::string role;
        std::uint32_t profile{};
        bool favourite{}, locked{};
        std::string portrait;
    };

    struct Choice {
        std::uint32_t id;
        std::string label;
    };

    struct Page {
        std::uint64_t total;
        std::vector<Item> items;
        std::vector<Choice> choices{};
        bool overflow{};
    };

    using Result = std::variant<Page, Item>;

    static std::string encode(const Request& argRequest);

    // Throw on unavailable or malformed replies. Never return a partial page.
    static Result decode(std::string_view argBody, const Request& argExpected);

private:
    static constexpr std::uint32_t MAX_PROFILE = 2147483647;
    static constexpr std::uint64_t MAX_SAFE = 9007199254740991ULL;
    static constexpr std::string_view HEX_DIGITS = "0123456789abcdef";

    static void require(bool argValid);

    static const json::Value& field(const json::Value& argObject, std::string_view argKey);

    // The JSON reader and writer check UTF-8. Exclude both C0 and C1 controls.
    static void checkText(std::string_view argText, std::size_t argLimit);

    static void checkPick(std::string_view argPick);

    static json::Value::Object envelope(const Request& argRequest);

    static Item readItem(const json::Value& argRow);

    static Item readCard(const json::Value& argRow);
};

} // namespace synth::client
