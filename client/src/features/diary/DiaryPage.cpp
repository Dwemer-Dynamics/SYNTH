// The small JSON read on /api/v1/diary/page is independent of diary generation and admission.
#include "features/diary/DiaryPage.h"
#include "protocol/json.hpp"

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

}  // namespace synth
