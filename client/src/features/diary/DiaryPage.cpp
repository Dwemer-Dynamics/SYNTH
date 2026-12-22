// The small JSON reads on /api/v1/diary/page are independent of diary generation and admission.
#include "features/diary/DiaryPage.h"
#include "protocol/json.hpp"

#include <algorithm>
#include <stdexcept>

namespace synth {

std::string DiaryRead::encode(std::string_view playthrough, std::string_view session) const {
    if ((role != "player" && role != "narrator") || !ticket || !generation || !sequence ||
        context_request_id.empty() || session.empty() || playthrough.empty() || cursor > INT64_MAX)
        throw std::invalid_argument{"invalid diary request"};
    return json::write(json::Value::Object{
        {"type", "diary.page"}, {"session_id", std::string{session}}, {"playthrough_id", std::string{playthrough}},
        {"context_request_id", context_request_id}, {"generation", generation}, {"context_sequence", sequence},
        {"role", role}, {"cursor", cursor}, {"request_id", ticket}});
}

DiaryPage DiaryPage::decode(std::string_view body, const DiaryRead& expected,
                            std::string_view playthrough, std::string_view session) {
    const auto reply = json::parse(body, {512U * 1024U, 3, 65536, 1, 11});
    const auto member = [](const json::Value& object, std::string_view key) -> const json::Value& {
        const auto* value = object.find(key);
        if (!value) throw std::invalid_argument{"missing diary field"};
        return *value;
    };
    if ((expected.role != "player" && expected.role != "narrator") ||
        reply.as_object().size() != 11 || !member(reply, "ok").as_bool() ||
        member(reply, "type").as_string() != "diary.page.result" ||
        member(reply, "playthrough_id").as_string() != playthrough || member(reply, "session_id").as_string() != session ||
        member(reply, "context_request_id").as_string() != expected.context_request_id ||
        member(reply, "generation").as_uint64() != expected.generation || member(reply, "context_sequence").as_uint64() != expected.sequence ||
        member(reply, "role").as_string() != expected.role || member(reply, "cursor").as_uint64() != expected.cursor ||
        member(reply, "request_id").as_uint64() != expected.ticket)
        throw std::invalid_argument{"wrong diary owner"};

    DiaryPage page;
    page.read = expected;
    const auto& entry = member(reply, "entry");
    if (entry.is_null() && !expected.cursor) return page;
    page.id = member(entry, "id").as_uint64();
    page.older = member(entry, "older").as_uint64();
    page.newer = member(entry, "newer").as_uint64();
    page.topic = member(entry, "topic").as_string();
    page.content = member(entry, "content").as_string();
    page.date = member(entry, "date").as_string();
    page.reason = member(entry, "reason").as_string();
    if (entry.as_object().size() != 7 || !page.id || page.id > INT64_MAX || page.newer > INT64_MAX ||
        (expected.cursor ? page.id != expected.cursor : page.newer != 0) ||
        page.older >= page.id || (page.newer && page.newer <= page.id) ||
        page.topic.empty() || page.topic.size() > 512 || page.content.empty() || page.date.size() > 32 ||
        page.topic.contains('\0') || page.content.contains('\0') || page.date.contains('\0') ||
        (page.reason != "manual" && page.reason != "sleep" && page.reason != "wait"))
        throw std::invalid_argument{"invalid diary entry"};
    return page;
}

std::string DiaryBookRead::encode(std::string_view playthrough, std::string_view session) const {
    const bool npc = role == "npc";
    if (!ticket || !generation || !sequence || context_request_id.empty() || session.empty() || playthrough.empty() ||
        actor > INT64_MAX || offset > 100000 ||
        (kind == Kind::book ? (role != "player" && role != "narrator" && !npc) || npc != (actor != 0) :
         kind == Kind::portrait ? !npc || !actor || offset : !role.empty() || actor || offset))
        throw std::invalid_argument{"invalid diary book request"};
    json::Value::Object fields{
        {"type", kind == Kind::diarists ? "diary.diarists" : kind == Kind::book ? "diary.book" : "diary.portrait"},
        {"session_id", std::string{session}}, {"playthrough_id", std::string{playthrough}},
        {"context_request_id", context_request_id}, {"generation", generation}, {"context_sequence", sequence},
        {"request_id", ticket}};
    if (kind == Kind::book) fields.insert(fields.end(), {{"role", role}, {"actor", actor}, {"offset", offset}});
    if (kind == Kind::portrait) fields.emplace_back("actor", actor);
    return json::write(std::move(fields));
}

DiaryBook DiaryBook::decode(std::string_view body, const DiaryBookRead& expected,
                            std::string_view playthrough, std::string_view session) {
    const auto reply = json::parse(body, {1024U * 1024U, 4, 65536, 100, 16});
    const auto member = [](const json::Value& object, std::string_view key) -> const json::Value& {
        const auto* value = object.find(key);
        if (!value) throw std::invalid_argument{"missing diary field"};
        return *value;
    };
    const auto text = [](const std::string& value, std::size_t limit, bool required) {
        return value.size() <= limit && !value.contains('\0') && (!required || !value.empty());
    };
    using Kind = DiaryBookRead::Kind;
    const auto kind = expected.kind;
    const std::size_t extra = kind == Kind::book ? 5 : kind == Kind::portrait ? 2 : 1;
    if (reply.as_object().size() != 8 + extra || !member(reply, "ok").as_bool() ||
        member(reply, "type").as_string() != (kind == Kind::diarists ? "diary.diarists.result" :
                                              kind == Kind::book ? "diary.book.result" : "diary.portrait.result") ||
        member(reply, "playthrough_id").as_string() != playthrough || member(reply, "session_id").as_string() != session ||
        member(reply, "context_request_id").as_string() != expected.context_request_id ||
        member(reply, "generation").as_uint64() != expected.generation ||
        member(reply, "context_sequence").as_uint64() != expected.sequence ||
        member(reply, "request_id").as_uint64() != expected.ticket ||
        (kind != Kind::diarists && member(reply, "actor").as_uint64() != expected.actor) ||
        (kind == Kind::book && (member(reply, "role").as_string() != expected.role ||
                                member(reply, "offset").as_uint64() != expected.offset)))
        throw std::invalid_argument{"wrong diary owner"};

    DiaryBook book;
    book.read = expected;
    if (kind == Kind::portrait) {
        const auto& image = member(reply, "jpeg_base64");
        if (!image.is_null()) {
            book.jpeg_base64 = image.as_string();
            if (book.jpeg_base64.empty() || book.jpeg_base64.size() > 32768 || book.jpeg_base64.size() % 4 ||
                book.jpeg_base64.find_first_not_of(
                    "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=") != std::string::npos)
                throw std::invalid_argument{"invalid diary portrait"};
        }
        return book;
    }
    if (kind == Kind::diarists) {
        const auto& rows = member(reply, "diarists").as_array();
        if (rows.size() > 100) throw std::invalid_argument{"too many diarists"};
        for (const auto& row : rows) {
            Diarist diarist{member(row, "actor").as_uint64(), member(row, "entries").as_uint64(),
                            member(row, "name").as_string(), member(row, "latest").as_string()};
            if (row.as_object().size() != 4 || !diarist.actor || diarist.actor > INT64_MAX || !diarist.entries ||
                !text(diarist.name, 512, true) || !text(diarist.latest, 10, false) ||
                std::ranges::count(book.diarists, diarist.actor, &Diarist::actor))
                throw std::invalid_argument{"invalid diarist"};
            book.diarists.push_back(std::move(diarist));
        }
        return book;
    }
    book.more = member(reply, "more").as_bool();
    const auto& rows = member(reply, "entries").as_array();
    if (rows.size() > page_size || (book.more && rows.empty())) throw std::invalid_argument{"invalid diary page"};
    for (const auto& row : rows) {
        DiaryEntry entry{member(row, "id").as_uint64(), member(row, "date").as_string(), member(row, "time").as_string(),
                         member(row, "reason").as_string(), member(row, "topic").as_string(), member(row, "content").as_string()};
        if (row.as_object().size() != 6 || !entry.id || entry.id > INT64_MAX ||
            (!book.entries.empty() && entry.id >= book.entries.back().id) ||
            !text(entry.date, 10, false) || !text(entry.time, 5, false) || !text(entry.topic, 512, true) ||
            !text(entry.content, 65536, true) ||
            (entry.reason != "manual" && entry.reason != "sleep" && entry.reason != "wait"))
            throw std::invalid_argument{"invalid diary entry"};
        book.entries.push_back(std::move(entry));
    }
    return book;
}

}  // namespace synth
