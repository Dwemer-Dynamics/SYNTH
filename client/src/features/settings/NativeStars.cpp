// Validate one Common membership operation against the displayed order.
#include "NativeStars.h"
#include "features/settings/NativeGlobals.h"

#include <algorithm>
#include <unordered_set>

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

bool NativeStars::acknowledge(const Owner& argCurrent, Id argSerial, Mode argMode) {
    if (pending || argSerial <= serial || argSerial > maxId) return false;
    retire();
    serial = argSerial;
    if (!argCurrent.paired || !argCurrent.publication || !validReceipt(argCurrent.edit) ||
        argCurrent.edit == owner.edit || !validName(argCurrent.session) || !validName(argCurrent.context) ||
        !validName(argCurrent.playthrough)) return false;
    for (auto id : {argCurrent.generation, argCurrent.sequence, argCurrent.opening})
        if (!id || id > maxId) return false;
    owner = argCurrent;
    activeMode = argMode;
    positions.clear();
    keys.clear();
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
    const bool v2 = activeMode == Mode::keys_v2;
    auto nextPositions = positions;
    auto nextKeys = keys;
    if (argChange) {
        if (receipt.empty()) return {};
        if (v2) {
            if (!NativeGlobals::validFavoriteKey(argChange->key)) return {};
            const auto found = std::find(nextKeys.begin(), nextKeys.end(), argChange->key);
            if ((found != nextKeys.end()) == argChange->favorite) return {};
            if (argChange->favorite) nextKeys.push_back(argChange->key);
            else nextKeys.erase(found);
        } else {
            if (argChange->position < 1 || argChange->position > 8) return {};
            const auto digit = static_cast<char>('0' + argChange->position);
            const auto index = nextPositions.find(digit);
            if ((index != nextPositions.npos) == argChange->favorite) return {};
            if (argChange->favorite) nextPositions += digit;
            else nextPositions.erase(index, 1);
        }
    }
    expected = {{"type", v2 ? (argChange ? "settings.star.save.v2" : "settings.star.v2")
                            : (argChange ? "settings.star.save.v1" : "settings.star.v1")},
        {"opening", owner.opening}, {"request_id", argSerial}, {"generation", owner.generation},
        {"context_sequence", owner.sequence}, {"session_id", owner.session},
        {"playthrough_id", owner.playthrough}, {"context_request_id", owner.context}};
    auto payload = expected;
    payload.emplace_back("expected", argChange ? receipt : owner.edit);
    if (argChange) {
        if (v2) payload.emplace_back("key", argChange->key);
        else payload.emplace_back("position", static_cast<Id>(argChange->position));
        payload.emplace_back("favorite", argChange->favorite);
    }
    auto body = json::write(payload);
    if (body.size() > 1024) return {};
    receipt.clear();
    positions = std::move(nextPositions);
    keys = std::move(nextKeys);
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

std::optional<NativeStars::Result> NativeStars::finish(const Owner& argCurrent, Id argSerial,
    int argStatus, std::string_view argBody) {
    if (!pending || argSerial != serial) return {};
    // Consume once. A lost or invalid save acknowledgement might already have committed.
    cancel(argSerial);
    if (owner != argCurrent) {
        retire();
        return {};
    }
    if (argStatus != 200 || Clock::now() >= deadline) return {};
    const bool v2 = activeMode == Mode::keys_v2;
    try {
        const auto reply = v2 ? json::parse(argBody, {8192, 3, 128, 60, 12})
                              : json::parse(argBody, {2048, 2, 128, 1, 11});
        const auto ok = reply.find("ok");
        if (!ok || !ok->as_bool() || reply.as_object().size() != (writing ? 10 : 11)) return {};
        for (const auto& [key, value] : expected) {
            const auto echoed = reply.find(key);
            if (!echoed || *echoed != value) return {};
        }
        if (v2) {
            const auto order = reply.find("keys");
            if (!order || !order->is_array()) return {};
            const auto& items = order->as_array();
            if (items.size() > 60) return {};
            std::vector<std::string> received;
            received.reserve(items.size());
            std::unordered_set<std::string_view> seen;
            seen.reserve(items.size());
            for (const auto& item : items) {
                if (!item.is_string() || !NativeGlobals::validFavoriteKey(item.as_string()) ||
                    !seen.insert(item.as_string()).second) return {};
                received.push_back(item.as_string());
            }
            if (writing) {
                if (received != keys) return {};
            } else {
                const auto star = reply.find("star");
                if (!star || !validReceipt(star->as_string()) || star->as_string() == owner.edit) return {};
                keys = received;
                receipt = star->as_string();
            }
            uncertain = false;
            return Result{Mode::keys_v2, {}, std::move(received)};
        }
        const auto order = reply.find("positions");
        if (!order) return {};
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
        return Result{Mode::positions_v1, digits, {}};
    } catch (const std::exception&) {
        return {};
    }
}

}  // namespace synth::client
