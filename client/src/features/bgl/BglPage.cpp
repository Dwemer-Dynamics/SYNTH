// Validate echoed request identity and bound the roster or history data before display.
#include "features/bgl/BglPage.h"

#include <set>
#include <stdexcept>

namespace synth {

// Compare every echoed field regardless of JSON object order, then project only display fields.
BglPage BglPage::decode(std::string_view argBody, const json::Value& argExpected) {
    const auto field = [](const json::Value& argObj, std::string_view argKey) -> const json::Value& {
        const auto* value = argObj.find(argKey);
        if (!value) throw std::invalid_argument{"missing Background Life field"};
        return *value;
    };
    const auto text = [&](const json::Value& argRow, std::string_view argKey, std::size_t argLimit) {
        const auto& value = field(argRow, argKey).as_string();
        if (value.size() > argLimit || value.find('\0') != std::string::npos) throw std::invalid_argument{"invalid Background Life text"};
        return value;
    };
    const auto digest = [](const std::string& argValue) {
        return argValue.size() == 64 && argValue.find_first_not_of("0123456789abcdef") == std::string::npos;
    };
    // Only roster replies can nest a combat flag one level below a row field.
    const bool roster = field(argExpected, "actor").as_string().empty();
    const auto reply = json::parse(argBody, {131072, roster ? 5U : 4U, 2400, 200, 11});
    const auto& request = field(reply, "request");
    if (reply.as_object().size() != 6 || !field(reply, "ok").as_bool() ||
        field(reply, "type").as_string() != "bgl.page.v1.result" || request.as_object().size() != 11)
        throw std::invalid_argument{"invalid Background Life reply"};
    for (const auto& [key, value] : argExpected.as_object())
        if (field(request, key) != value) throw std::invalid_argument{"wrong Background Life owner"};

    BglPage result;
    const auto& rows = field(reply, "rows").as_array();
    const auto page = field(request, "page").as_uint64();
    result.more = field(reply, "more").as_bool();
    result.revision = text(reply, "revision", 64);
    if (roster ? result.more || !result.revision.empty() || page :
        !digest(result.revision) || rows.size() > 10 || page > 9 ||
        (page && rows.empty()) || (!field(request, "revision").as_string().empty() &&
            field(request, "revision").as_string() != result.revision) ||
        (result.more && (rows.size() != 10 || page == 9)))
        throw std::invalid_argument{"invalid Background Life window"};
    std::set<std::string> forms, handles;
    // Enforce one row shape per response. Older servers return only identity fields.
    const auto width = roster && !rows.empty() ? rows.front().as_object().size() : 0U;
    if (roster && !rows.empty() && width != 3 && width != 5 && width != 6)
        throw std::invalid_argument{"invalid Background Life roster shape"};
    for (const auto& row : rows) {
        if (roster) {
            const auto actor = text(row, "actor", 64);
            const auto form = text(row, "form", 10);
            const auto name = text(row, "name", 192);
            if (row.as_object().size() != width || !digest(actor) || name.empty() || !form.starts_with("0x") ||
                form.size() != 10 || form == "0x00000000" || form.find_first_not_of("0123456789ABCDEF", 2) != std::string::npos ||
                !forms.insert(form).second || !handles.insert(actor).second)
                throw std::invalid_argument{"invalid Background Life actor"};
            result.actors.push_back(actor);
            json::Value::Object display{{"name", name}, {"form", form}};
            if (width >= 5) {
                const auto& reason = field(row, "enrollmentReason");
                if (text(row, "membership", 8) != "enrolled" ||
                    (!reason.is_null() && reason.as_string() != "manual" &&
                     reason.as_string() != "companion" && reason.as_string() != "met"))
                    throw std::invalid_argument{"invalid Background Life enrollment"};
                display.emplace_back("membership", "enrolled");
                display.emplace_back("enrollmentReason", reason);
            }
            if (width == 6) {
                const auto& snapshot = field(row, "snapshot");
                if (!snapshot.is_null()) {
                    const auto& combat = field(snapshot, "inCombat");
                    if (snapshot.as_object().size() != 1 || (!combat.is_null() && !combat.is_bool()))
                        throw std::invalid_argument{"invalid Background Life snapshot"};
                }
                display.emplace_back("snapshot", snapshot);
            }
            result.rows.emplace_back(std::move(display));
        } else {
            if (row.as_object().size() != 4 || text(row, "kind", 64).empty())
                throw std::invalid_argument{"invalid Background Life entry"};
            (void)text(row, "date", 32);
            (void)text(row, "title", 512);
            (void)text(row, "text", 2400);
            result.rows.push_back(row);
        }
    }
    return result;
}

}  // namespace synth
