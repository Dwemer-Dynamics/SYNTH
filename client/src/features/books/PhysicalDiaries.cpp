// Physical NPC diaries engine-free core. See PhysicalDiaries.h.

#include "features/books/PhysicalDiaries.h"

#include <algorithm>
#include <cstring>
#include <set>

namespace synth {

    namespace {
        [[nodiscard]] bool plugin_equals(std::string_view left, std::string_view right) noexcept {
            if (left.size() != right.size()) return false;
            return std::ranges::equal(left, right, [](char a, char b) {
                const auto lower = [](char c) { return c >= 'A' && c <= 'Z' ? static_cast<char>(c - 'A' + 'a') : c; };
                return lower(a) == lower(b);
            });
        }
    }  // namespace

    PhysicalDiaries& PhysicalDiaries::get() noexcept {
        static PhysicalDiaries instance;
        return instance;
    }

    void PhysicalDiaries::set_enabled(bool enabled) noexcept {
        std::scoped_lock lock{mutex_};
        enabled_ = enabled;
    }

    bool PhysicalDiaries::enabled() const noexcept {
        std::scoped_lock lock{mutex_};
        return enabled_;
    }

    bool PhysicalDiaries::invalid_save() const noexcept {
        std::scoped_lock lock{mutex_};
        return invalid_save_;
    }

    bool PhysicalDiaries::owns_local_form(std::uint32_t local_form_id, std::string_view origin_plugin) noexcept {
        const auto masked = local_form_id & 0x00FFFFFFU;
        return masked == TEMPLATE_LOCAL_ID && plugin_equals(origin_plugin, "SYNTH.esp");
    }

    bool PhysicalDiaries::upsert_pages(std::uint32_t author_id, Entry entry) {
        if (author_id == 0 || entry.title.empty() || entry.title.size() > MAX_TITLE_BYTES ||
            entry.body.empty() || entry.body.size() > MAX_BODY_BYTES) {
            return false;
        }
        std::scoped_lock lock{mutex_};
        if (invalid_save_) return false;
        pages_.insert_or_assign(author_id, std::move(entry));
        return true;
    }

    std::optional<std::size_t> PhysicalDiaries::assign_slot(std::uint32_t author_id) {
        if (author_id == 0) return std::nullopt;
        std::scoped_lock lock{mutex_};
        if (invalid_save_) return std::nullopt;
        if (const auto existing = std::ranges::find(authors_, author_id); existing != authors_.end()) {
            return static_cast<std::size_t>(existing - authors_.begin());
        }
        const auto free_slot = std::ranges::find(authors_, 0U);
        if (free_slot == authors_.end()) return std::nullopt;
        *free_slot = author_id;
        return static_cast<std::size_t>(free_slot - authors_.begin());
    }

    std::optional<std::size_t> PhysicalDiaries::slot_for(std::uint32_t author_id) const {
        if (author_id == 0) return std::nullopt;
        std::scoped_lock lock{mutex_};
        const auto existing = std::ranges::find(authors_, author_id);
        if (existing == authors_.end()) return std::nullopt;
        return static_cast<std::size_t>(existing - authors_.begin());
    }

    std::uint32_t PhysicalDiaries::author_for_slot(std::size_t slot) const {
        if (slot >= CAPACITY) return 0U;
        std::scoped_lock lock{mutex_};
        return authors_[slot];
    }

    std::optional<PhysicalDiaries::Entry> PhysicalDiaries::open_slot(std::size_t slot) const {
        if (slot >= CAPACITY) return std::nullopt;
        std::scoped_lock lock{mutex_};
        if (!enabled_ || invalid_save_) return std::nullopt;
        const auto author_id = authors_[slot];
        if (author_id == 0) return std::nullopt;
        const auto found = pages_.find(author_id);
        if (found == pages_.end()) return std::nullopt;
        return found->second;
    }

    std::optional<PhysicalDiaries::Entry> PhysicalDiaries::open_book(std::uint32_t owner_form_id,
                                                                     std::string_view display_name) const {
        std::scoped_lock lock{mutex_};
        if (!enabled_ || invalid_save_) return std::nullopt;
        if (owner_form_id != 0U) {
            for (const auto author_id : authors_) {
                if (author_id == 0U) continue;
                const auto found = pages_.find(author_id);
                if (found != pages_.end() &&
                    (author_id == owner_form_id || found->second.actor_form_id == owner_form_id)) {
                    return found->second;
                }
            }
        }
        if (!display_name.empty()) {
            for (const auto author_id : authors_) {
                if (author_id == 0U) continue;
                const auto found = pages_.find(author_id);
                if (found != pages_.end() && found->second.title == display_name) {
                    return found->second;
                }
            }
        }
        return std::nullopt;
    }

    std::string PhysicalDiaries::format_pages(std::string_view title, std::string_view body) {
        auto escape = [](std::string_view text) {
            std::string out;
            out.reserve(text.size());
            for (const char ch : text) {
                if (ch == '&') out += "&amp;";
                else if (ch == '<') out += "&lt;";
                else if (ch == '>') out += "&gt;";
                else out.push_back(ch);
            }
            return out;
        };
        return escape(title) + "\n\n" + escape(body);
    }

    std::pair<std::uint32_t, std::vector<std::uint8_t>> PhysicalDiaries::serialize() const {
        std::scoped_lock lock{mutex_};
        if (invalid_save_) return {0U, {}};
        const bool any_assigned = std::ranges::any_of(authors_, [](std::uint32_t id) { return id != 0U; });
        if (!any_assigned) return {RECORD_VERSION, {}};
        std::vector<std::uint8_t> bytes(CAPACITY * sizeof(std::uint32_t));
        std::memcpy(bytes.data(), authors_.data(), bytes.size());
        return {RECORD_VERSION, std::move(bytes)};
    }

    bool PhysicalDiaries::deserialize(std::uint32_t version, std::span<const std::uint8_t> bytes) {
        std::scoped_lock lock{mutex_};
        if (version != RECORD_VERSION || bytes.size() != CAPACITY * sizeof(std::uint32_t)) {
            authors_.fill(0U);
            invalid_save_ = true;
            return false;
        }
        std::array<std::uint32_t, CAPACITY> loaded{};
        std::memcpy(loaded.data(), bytes.data(), bytes.size());
        std::set<std::uint32_t> seen;
        for (const auto id : loaded) {
            if (id != 0U && !seen.insert(id).second) {
                authors_.fill(0U);
                invalid_save_ = true;
                return false;
            }
        }
        authors_ = loaded;
        invalid_save_ = false;
        return true;
    }

    void PhysicalDiaries::reset() {
        std::scoped_lock lock{mutex_};
        authors_.fill(0U);
        pages_.clear();
        invalid_save_ = false;
    }

}  // namespace synth
