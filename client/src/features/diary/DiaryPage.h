// One read-only Control menu page. A request names a book and a visible cursor, never an actor.
#pragma once

#include <cstdint>
#include <memory>
#include <string>
#include <string_view>

namespace synth {

// The menu compares receipt identity only. It never reads client state or retains an actor.
struct DiaryOpening final {
    std::shared_ptr<const void> receipt;
    bool player{}, narrator{};
};

struct DiaryRead final {
    std::uint64_t generation{};
    std::uint64_t ticket{};
    std::string role;
    std::uint64_t cursor{};
    std::uint64_t sequence{};
    std::string context_request_id{};

    [[nodiscard]] std::string encode(std::string_view playthrough, std::string_view session) const;
};

struct DiaryPage final {
    DiaryRead read;
    std::uint64_t id{}, older{}, newer{};
    std::string date, reason, topic, content;

    // Throws on malformed or mismatched replies. Only an explicit null entry represents an empty book.
    [[nodiscard]] static DiaryPage decode(std::string_view body, const DiaryRead& expected,
                                          std::string_view playthrough, std::string_view session);
};

}  // namespace synth
