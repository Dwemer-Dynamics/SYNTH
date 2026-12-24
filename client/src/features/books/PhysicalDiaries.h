// Physical NPC diaries (flat runtime feature): keeps the per-save author-to-slot assignment
// (co-save record 'DIAR', up to 256 authors) and the live session's diary markup/titles in
// engine-free C++ so unit tests and Flat F4SE hooks share one single source of truth.
// Only the author-to-slot assignment belongs in a save, never the diary text.
#pragma once

#include <array>
#include <cstddef>
#include <cstdint>
#include <map>
#include <mutex>
#include <optional>
#include <span>
#include <string>
#include <string_view>
#include <vector>

namespace synth {

    class PhysicalDiaries final {
    public:
        static constexpr std::uint32_t RECORD_TYPE = 0x44494152U; // 'DIAR'
        static constexpr std::uint32_t RECORD_VERSION = 1U;
        static constexpr std::uint32_t TEMPLATE_LOCAL_ID = 0x000F00U;
        static constexpr std::size_t CAPACITY = 256U;
        static constexpr std::size_t MAX_TITLE_BYTES = 512U;
        static constexpr std::size_t MAX_BODY_BYTES = 164000U;

        struct Entry final {
            std::string title;
            std::string body;
            std::string plugin;
            std::uint32_t actor_form_id{};
        };

        [[nodiscard]] static PhysicalDiaries& get() noexcept;

        // Enable physical diary issuance only when the flat BookMenu hook is installed.
        void set_enabled(bool enabled) noexcept;
        [[nodiscard]] bool enabled() const noexcept;
        [[nodiscard]] bool invalid_save() const noexcept;

        // Returns true when local_form_id + origin_plugin names SYNTH.esp's physical diary template.
        // Used to keep physical diary forms out of ordinary readable-note capture.
        [[nodiscard]] static bool owns_local_form(std::uint32_t local_form_id, std::string_view origin_plugin) noexcept;

        // Registers or refreshes an author's diary pages for the current session.
        [[nodiscard]] bool upsert_pages(std::uint32_t author_id, Entry entry);

        // Returns the stable 0..CAPACITY-1 slot assigned to author_id, assigning the first free slot
        // when needed. Returns std::nullopt when invalid_save(), author_id == 0, or capacity is full.
        [[nodiscard]] std::optional<std::size_t> assign_slot(std::uint32_t author_id);

        // Looks up an existing slot assignment without allocating a new one.
        [[nodiscard]] std::optional<std::size_t> slot_for(std::uint32_t author_id) const;

        // Returns the author ID stored in slot (0 if unissued or out of bounds).
        [[nodiscard]] std::uint32_t author_for_slot(std::size_t slot) const;

        // Returns the live session's diary text for a given slot, or std::nullopt when unissued/missing.
        [[nodiscard]] std::optional<Entry> open_slot(std::size_t slot) const;

        // Resolves a physical diary book open on the game thread by owner FormID or custom title.
        [[nodiscard]] std::optional<Entry> open_book(std::uint32_t owner_form_id, std::string_view display_name) const;

        // Formats diary text into bounded BookMenu-safe plain text (escaping markup tags).
        [[nodiscard]] static std::string format_pages(std::string_view title, std::string_view body);

        // Co-save serialization ('DIAR'): writes the 256 uint32 author slots in little-endian bytes
        // only when at least one slot is assigned and the save is valid; returns empty bytes otherwise.
        [[nodiscard]] std::pair<std::uint32_t, std::vector<std::uint8_t>> serialize() const;

        // Co-save deserialization ('DIAR'): restores exact slot order, rejecting wrong version,
        // wrong length, or duplicate non-zero author IDs (sets invalid_save() = true).
        [[nodiscard]] bool deserialize(std::uint32_t version, std::span<const std::uint8_t> bytes);

        // Clears session pages and slot assignments on load/revert/new game.
        void reset();

    private:
        mutable std::mutex mutex_;
        std::array<std::uint32_t, CAPACITY> authors_{};
        std::map<std::uint32_t, Entry> pages_;
        bool enabled_{};
        bool invalid_save_{};
    };

}  // namespace synth
