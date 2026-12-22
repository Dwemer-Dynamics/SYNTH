// One read-only Control menu page. A request names a book and a visible cursor, never an actor.
#pragma once

#include <cstdint>
#include <memory>
#include <string>
#include <string_view>
#include <vector>

namespace synth {

// The menu compares receipt identity only. It never reads client state or retains an actor.
struct DiaryOpening final {
    std::shared_ptr<const void> receipt;
    bool player{}, narrator{}, npc{};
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

// One Diaries book read: the NPC diarists, a page of a book, or one diarist's portrait. Only native code names an actor.
struct DiaryBookRead final {
    enum class Kind { diarists, book, portrait };
    Kind kind{};
    std::uint64_t generation{};
    std::uint64_t ticket{};
    std::string role;  // player, narrator or npc for a book page; npc for a portrait
    std::uint64_t actor{}, offset{};
    std::uint64_t sequence{};
    std::string context_request_id{};

    [[nodiscard]] std::string encode(std::string_view playthrough, std::string_view session) const;
};

struct DiaryEntry final {
    std::uint64_t id{};
    std::string date, time, reason, topic, content;
};

struct Diarist final {
    std::uint64_t actor{}, entries{};
    std::string name, latest;
};

struct DiaryBook final {
    static constexpr std::size_t page_size = 10;
    DiaryBookRead read;
    std::vector<DiaryEntry> entries;
    bool more{};
    std::vector<Diarist> diarists;
    std::string jpeg_base64;  // Empty when the diarist has no readable portrait.

    // Throws on malformed or mismatched replies.
    [[nodiscard]] static DiaryBook decode(std::string_view body, const DiaryBookRead& expected,
                                          std::string_view playthrough, std::string_view session);
};

}  // namespace synth
