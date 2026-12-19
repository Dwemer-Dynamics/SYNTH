// Validate one Common membership operation against the displayed order.
#include "NativeStars.h"

namespace synth::client {
namespace {
constexpr std::uint64_t maxId = 9007199254740991ULL;

bool validReceipt(std::string_view argValue) {
    return argValue.size() == 64 && argValue.find_first_not_of("0123456789abcdef") == std::string_view::npos;
}

bool validName(std::string_view argValue) {
    constexpr std::string_view first = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789";
    return !argValue.empty() && argValue.size() <= 128 && first.find(argValue.front()) != first.npos &&
        argValue.find_first_not_of("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._:-") == first.npos;
}
}  // namespace

bool NativeStars::acknowledge(const Owner& argCurrent, Id argSerial) {
    if (pending || argSerial <= serial || argSerial > maxId) return false;
    retire();
    serial = argSerial;
    if (!argCurrent.paired || !argCurrent.publication || !validReceipt(argCurrent.edit) ||
        argCurrent.edit == owner.edit || !validName(argCurrent.session) || !validName(argCurrent.context) ||
        !validName(argCurrent.playthrough)) return false;
    for (auto id : {argCurrent.generation, argCurrent.sequence, argCurrent.opening})
        if (!id || id > maxId) return false;
    owner = argCurrent;
    uncertain = false;
    return true;
}

std::optional<std::string> NativeStars::begin(const Owner& argCurrent, Id argSerial,
    Clock::time_point argDeadline, std::optional<Change> argChange) {
    if (pending || uncertain || !owner.publication || argSerial <= serial || argSerial > maxId ||
        argDeadline <= Clock::now()) return {};
    if (owner != argCurrent) {
        retire();
        return {};
    }
    auto next = positions;
    if (argChange) {
        if (receipt.empty() || argChange->position < 1 || argChange->position > 8) return {};
        const auto digit = static_cast<char>('0' + argChange->position);
        const auto index = next.find(digit);
        if ((index != next.npos) == argChange->favorite) return {};
        if (argChange->favorite) next += digit;
        else next.erase(index, 1);
    }
    expected = {{"type", argChange ? "settings.star.save.v1" : "settings.star.v1"},
        {"opening", owner.opening}, {"request_id", argSerial}, {"generation", owner.generation},
        {"context_sequence", owner.sequence}, {"session_id", owner.session},
        {"playthrough_id", owner.playthrough}, {"context_request_id", owner.context}};
    auto payload = expected;
    payload.emplace_back("expected", argChange ? receipt : owner.edit);
    if (argChange) {
        payload.emplace_back("position", static_cast<Id>(argChange->position));
        payload.emplace_back("favorite", argChange->favorite);
    }
    auto body = json::write(payload);
    if (body.size() > 1024) return {};
    receipt.clear();
    positions = std::move(next);
    serial = argSerial;
    deadline = argDeadline;
    pending = true;
    writing = argChange.has_value();
    return body;
}

void NativeStars::cancel(Id argSerial) {
    if (!pending || argSerial != serial) return;
    uncertain = writing;
    pending = false;
}

void NativeStars::retire() {
    cancel(serial);
    receipt.clear();
    // Keep the previous edit to prevent an old Globals snapshot reopening an ambiguous save.
    owner.publication.reset();
}

std::optional<std::string> NativeStars::finish(const Owner& argCurrent, Id argSerial,
    int argStatus, std::string_view argBody) {
    if (!pending || argSerial != serial) return {};
    // Consume once. A lost or invalid save acknowledgement might already have committed.
    cancel(argSerial);
    if (owner != argCurrent) {
        retire();
        return {};
    }
    if (argStatus != 200 || Clock::now() >= deadline) return {};
    try {
        const auto reply = json::parse(argBody, {2048, 2, 128, 1, 11});
        const auto ok = reply.find("ok");
        const auto order = reply.find("positions");
        if (!ok || !ok->as_bool() || !order || reply.as_object().size() != (writing ? 10 : 11)) return {};
        for (const auto& [key, value] : expected) {
            const auto echoed = reply.find(key);
            if (!echoed || *echoed != value) return {};
        }
        const auto& digits = order->as_string();
        if (digits.size() > 8 || digits.find_first_not_of("12345678") != digits.npos) return {};
        for (std::size_t i = 0; i < digits.size(); ++i)
            if (digits.find(digits[i]) != i) return {};
        if (writing) {
            if (digits != positions) return {};
        } else {
            const auto star = reply.find("star");
            if (!star || !validReceipt(star->as_string()) || star->as_string() == owner.edit) return {};
            positions = digits;
            receipt = star->as_string();
        }
        uncertain = false;
        return digits;
    } catch (const std::exception&) {
        return {};
    }
}

}  // namespace synth::client
