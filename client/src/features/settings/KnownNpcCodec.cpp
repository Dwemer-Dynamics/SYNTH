// Encode and validate the read-only Known NPC messages exchanged with the local server.
#include "features/settings/KnownNpcCodec.h"
#include <algorithm>

namespace synth::client {

// Serialize a validated page or detail request in canonical field order.
std::string KnownNpcCodec::encode(const Request& argRequest) {
    return json::write(envelope(argRequest), {1024, 2, 128, 1, 13});
}

// Reject partial pages and require the reply to echo the original request.
KnownNpcCodec::Result KnownNpcCodec::decode(std::string_view argBody, const Request& argExpected) {
    auto expected = envelope(argExpected);
    const bool cardPage = argExpected.cards && argExpected.pick.empty();
    const auto limits = cardPage ? json::Limits{655360, 5, 32768, 64, 16}
        : argExpected.filteredVersion ? json::Limits{32768, 5, 512, 64, 16}
                                      : json::Limits{32768, 5, 255, 6, 13};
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
    require(total <= MAX_SAFE && items.size() == std::min<std::uint64_t>(
        cardPage ? 16 : 6, total > argExpected.offset ? total - argExpected.offset : 0));
    Page page{total, {}};
    for (const auto& row : items) {
        auto item = cardPage ? readCard(row) : readItem(row);
        for (const auto& prior : page.items) require(prior.pick != item.pick);
        page.items.push_back(std::move(item));
    }
    expected.emplace_back("total", total);
    expected.emplace_back("items", items);
    if (argExpected.filteredVersion) {
        const auto& choices = field(reply, "choices").as_array();
        page.overflow = field(reply, "overflow").as_bool();
        require(!page.overflow || choices.empty());
        require(json::write(choices, limits).size() <= 16384);
        bool available = argExpected.profile == 0;
        for (const auto& choice : choices) {
            const auto& fields = choice.as_object();
            require(fields.size() == 2 && fields[0].first == "id" && fields[1].first == "label");
            const auto id = fields[0].second.as_uint64();
            require(id && id <= MAX_PROFILE && (page.choices.empty() || page.choices.back().id < id));
            const auto& label = fields[1].second;
            auto& entry = page.choices.emplace_back(static_cast<std::uint32_t>(id), std::string{});
            if (!label.is_null()) {
                entry.label = label.as_string();
                // The parser already validated UTF-8. Count one leading byte per code point.
                require(std::count_if(entry.label.begin(), entry.label.end(),
                    [](unsigned char argByte) { return (argByte & 0xC0) != 0x80; }) <= 128);
            }
            if (id == argExpected.profile) available = true;
        }
        require(available);
        expected.emplace_back("choices", choices);
        expected.emplace_back("overflow", page.overflow);
    }
    require(json::write(expected, limits) == argBody);
    return page;
}

// Stop decoding on any mismatch.
void KnownNpcCodec::require(bool argValid) {
    if (!argValid) throw std::invalid_argument{"invalid known NPC message"};
}

// Require each named reply field.
const json::Value& KnownNpcCodec::field(const json::Value& argObject, std::string_view argKey) {
    if (const auto* value = argObject.find(argKey)) return *value;
    throw std::invalid_argument{"missing known NPC field"};
}

// Check the byte limit and reject C0 and C1 controls.
void KnownNpcCodec::checkText(std::string_view argText, std::size_t argLimit) {
    require(argText.size() <= argLimit);
    for (std::size_t i = 0; i < argText.size(); ++i) {
        const auto byte = static_cast<unsigned char>(argText[i]);
        require(byte >= 32 && byte != 127 &&
                !(i && argText[i - 1] == '\xC2' && byte >= 128 && byte <= 159));
    }
}

// Validate the lowercase digest returned for a placement.
void KnownNpcCodec::checkPick(std::string_view argPick) {
    require(argPick.size() == 64 && argPick.find_first_not_of(HEX_DIGITS) == std::string_view::npos);
}

// Check the bound context and construct the shared request fields.
json::Value::Object KnownNpcCodec::envelope(const Request& argRequest) {
    for (const auto* id : {&argRequest.sessionId, &argRequest.playthroughId, &argRequest.contextRequestId}) {
        require(!id->empty() && id->size() <= 128 && std::string_view("._:-").find(id->front()) ==
            std::string_view::npos && id->find_first_not_of(
                "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._:-") == std::string::npos);
    }
    for (auto n : {argRequest.generation, argRequest.contextSequence, argRequest.opening,
                   argRequest.requestId, argRequest.pageRequestId})
        require(n && n <= MAX_SAFE);
    checkText(argRequest.query, 64);
    const bool detail = !argRequest.pick.empty();
    require(argRequest.offset <= 100000 && (detail ? argRequest.pageRequestId < argRequest.requestId
                                                  : argRequest.pageRequestId == argRequest.requestId));
    require(argRequest.profile <= MAX_PROFILE && (argRequest.filteredVersion || !argRequest.profile) &&
            (argRequest.filteredVersion || !argRequest.cards));
    const auto type = argRequest.cards ? (detail ? "settings.known.detail.v3" : "settings.known.page.v3")
        : argRequest.filteredVersion ? (detail ? "settings.known.detail.v2" : "settings.known.page.v2")
        : (detail ? "settings.known.detail.v1" : "settings.known.page.v1");
    json::Value::Object data{
        {"type", type},
        {"session_id", argRequest.sessionId}, {"playthrough_id", argRequest.playthroughId}, {"generation", argRequest.generation},
        {"context_request_id", argRequest.contextRequestId}, {"context_sequence", argRequest.contextSequence},
        {"opening", argRequest.opening}, {"request_id", argRequest.requestId}, {"query", argRequest.query},
        {"offset", argRequest.offset}, {"page_request_id", argRequest.pageRequestId}};
    if (argRequest.filteredVersion) {
        data.emplace_back("profile", argRequest.profile
            ? json::Value{static_cast<std::uint64_t>(argRequest.profile)} : json::Value{nullptr});
    }
    if (detail) {
        checkPick(argRequest.pick);
        data.emplace_back("pick", argRequest.pick);
    }
    return data;
}

// Decode one placement in its canonical field order.
KnownNpcCodec::Item KnownNpcCodec::readItem(const json::Value& argRow) {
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
            item.local.find_first_not_of(HEX_DIGITS) == std::string::npos);
    return item;
}

// Decode one v3 card: the placement fields, then role, assignment, flags and an optional base64 JPEG.
KnownNpcCodec::Item KnownNpcCodec::readCard(const json::Value& argRow) {
    const auto& fields = argRow.as_object();
    require(fields.size() == 9 && fields[4].first == "role" && fields[5].first == "profile" &&
            fields[6].first == "favourite" && fields[7].first == "locked" && fields[8].first == "portrait");
    json::Value::Object base(fields.begin(), fields.begin() + 4);
    auto item = readItem(json::Value{std::move(base)});
    item.role = fields[4].second.as_string();
    checkText(item.role, 128);
    require(item.role.empty() || (item.role.front() != ' ' && item.role.back() != ' '));
    if (!fields[5].second.is_null()) {
        const auto profile = fields[5].second.as_uint64();
        require(profile && profile <= MAX_PROFILE);
        item.profile = static_cast<std::uint32_t>(profile);
    }
    item.favourite = fields[6].second.as_bool();
    item.locked = fields[7].second.as_bool();
    if (!fields[8].second.is_null()) {
        item.portrait = fields[8].second.as_string();
        const auto size = item.portrait.size();
        const auto pad = item.portrait.find('=');
        require(size >= 4 && size <= 32768 && size % 4 == 0 &&
                item.portrait.find_first_not_of(
                    "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=") == std::string::npos &&
                (pad == std::string::npos || pad >= size - 2) &&
                item.portrait.find_first_not_of('=', pad == std::string::npos ? size : pad) == std::string::npos);
    }
    return item;
}

} // namespace synth::client
