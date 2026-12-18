// Paired read-only placement messages. The caller retains the original request through completion.
#pragma once

#include "protocol/json.hpp"
#include <algorithm>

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
    };

    struct Item {
        std::string pick, name, plugin, local;
    };

    struct Page {
        std::uint64_t total;
        std::vector<Item> items;
    };

    using Result = std::variant<Page, Item>;

    static std::string encode(const Request& argRequest) {
        return json::write(envelope(argRequest), {1024, 2, 128, 1, 12});
    }

    // Throw on unavailable or malformed replies. Never return a partial page.
    static Result decode(std::string_view argBody, const Request& argExpected) {
        auto expected = envelope(argExpected);
        constexpr json::Limits limits{32768, 5, 255, 6, 13};
        const auto reply = json::parse(argBody, limits);
        if (!argExpected.pick.empty()) {
            expected.pop_back(); // The selected pick is echoed only inside item.
            auto item = readItem(field(reply, "item"));
            require(item.pick == argExpected.pick);
            expected.emplace_back("item", field(reply, "item"));
            require(json::write(expected, limits) == argBody);
            return item;
        }

        const auto total = field(reply, "total").as_uint64();
        const auto& items = field(reply, "items").as_array();
        require(total <= maxSafe && items.size() == std::min<std::uint64_t>(
            6, total > argExpected.offset ? total - argExpected.offset : 0));
        Page page{total, {}};
        for (const auto& row : items) {
            auto item = readItem(row);
            for (const auto& prior : page.items) require(prior.pick != item.pick);
            page.items.push_back(std::move(item));
        }
        expected.emplace_back("total", total);
        expected.emplace_back("items", items);
        require(json::write(expected, limits) == argBody);
        return page;
    }

private:
    static constexpr std::uint64_t maxSafe = 9007199254740991ULL;
    static constexpr std::string_view hexDigits = "0123456789abcdef";

    static void require(bool argValid) {
        if (!argValid) throw std::invalid_argument{"invalid known NPC message"};
    }

    static const json::Value& field(const json::Value& argObject, std::string_view argKey) {
        if (const auto* value = argObject.find(argKey)) return *value;
        throw std::invalid_argument{"missing known NPC field"};
    }

    // The JSON reader and writer check UTF-8. Exclude both C0 and C1 controls.
    static void checkText(std::string_view argText, std::size_t argLimit) {
        require(argText.size() <= argLimit);
        for (std::size_t i = 0; i < argText.size(); ++i) {
            const auto byte = static_cast<unsigned char>(argText[i]);
            require(byte >= 32 && byte != 127 &&
                    !(i && argText[i - 1] == '\xC2' && byte >= 128 && byte <= 159));
        }
    }

    static void checkPick(std::string_view argPick) {
        require(argPick.size() == 64 && argPick.find_first_not_of(hexDigits) == std::string_view::npos);
    }

    static json::Value::Object envelope(const Request& arg) {
        for (const auto* id : {&arg.sessionId, &arg.playthroughId, &arg.contextRequestId}) {
            require(!id->empty() && id->size() <= 128 && std::string_view("._:-").find(id->front()) ==
                std::string_view::npos && id->find_first_not_of(
                    "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._:-") == std::string::npos);
        }
        for (auto n : {arg.generation, arg.contextSequence, arg.opening, arg.requestId, arg.pageRequestId})
            require(n && n <= maxSafe);
        checkText(arg.query, 64);
        const bool detail = !arg.pick.empty();
        require(arg.offset <= 100000 && (detail ? arg.pageRequestId < arg.requestId : arg.pageRequestId == arg.requestId));
        json::Value::Object data{
            {"type", detail ? "settings.known.detail.v1" : "settings.known.page.v1"},
            {"session_id", arg.sessionId}, {"playthrough_id", arg.playthroughId}, {"generation", arg.generation},
            {"context_request_id", arg.contextRequestId}, {"context_sequence", arg.contextSequence},
            {"opening", arg.opening}, {"request_id", arg.requestId}, {"query", arg.query},
            {"offset", arg.offset}, {"page_request_id", arg.pageRequestId}};
        if (detail) {
            checkPick(arg.pick);
            data.emplace_back("pick", arg.pick);
        }
        return data;
    }

    static Item readItem(const json::Value& argRow) {
        const auto& fields = argRow.as_object();
        require(fields.size() == 4 && fields[0].first == "pick" && fields[1].first == "name" &&
                fields[2].first == "plugin" && fields[3].first == "local");
        Item item{fields[0].second.as_string(), fields[1].second.as_string(),
                  fields[2].second.as_string(), fields[3].second.as_string()};
        checkPick(item.pick);
        checkText(item.name, 128);
        checkText(item.plugin, 255);
        require(!item.name.empty() && item.name.front() != ' ' && item.name.back() != ' ' &&
                item.plugin.size() >= 5 && item.plugin.front() != ' ' && item.plugin.back() != ' ' &&
                item.local.size() == 6 && item.local != "000000" &&
                item.local.find_first_not_of(hexDigits) == std::string::npos);
        return item;
    }
};

} // namespace synth::client
