#pragma once

#include <algorithm>
#include <cctype>
#include <cstdint>
#include <mutex>
#include <optional>
#include <span>
#include <string>
#include <string_view>
#include <unordered_set>
#include <utility>
#include <vector>

// Engine-free co-save persistence for flat Object NPCs (record ONPC v1, next to SCTX and RACT).
// Stores each object NPC's original plugin binding plus an optional moved 0xFF runtime FormID
// (created when the player drops a carried item NPC) and cached custom name. Bounded to 32 entries;
// malformed or oversized records are rejected whole and older saves without ONPC load empty.
namespace synth::core {

inline constexpr std::uint32_t object_npc_record_type = 0x4F4E5043; // ONPC
inline constexpr std::uint32_t object_npc_record_version = 1;
inline constexpr std::size_t maximum_object_npc_records = 32;
inline constexpr std::size_t maximum_object_npc_name_bytes = 256;
inline constexpr std::size_t maximum_object_npc_bytes =
    2 + maximum_object_npc_records *
            (1 + 255 + 4 + 1 + 255 + 4 + 1 + 4 + 2 + maximum_object_npc_name_bytes + 2 + maximum_object_npc_name_bytes);

inline constexpr std::uint8_t onpc_flag_has_moved = 0x01;
inline constexpr std::uint8_t onpc_flag_has_previous_name = 0x02;

struct ObjectNpcBinding final {
    std::string ref_plugin;
    std::uint32_t ref_id{};
    std::string base_plugin;
    std::uint32_t base_id{};

    [[nodiscard]] bool operator==(const ObjectNpcBinding&) const = default;
};

struct ObjectNpcRecord final {
    ObjectNpcBinding binding;
    std::optional<std::uint32_t> moved;
    std::string name;
    std::string previous_name{};

    [[nodiscard]] bool operator==(const ObjectNpcRecord&) const = default;
};

namespace detail {

[[nodiscard]] inline std::string onpc_lower(std::string_view value) {
    std::string out;
    out.reserve(value.size());
    for (const unsigned char ch : value) out.push_back(static_cast<char>(std::tolower(ch)));
    return out;
}

[[nodiscard]] inline bool onpc_equal_ci(std::string_view a, std::string_view b) noexcept {
    return std::ranges::equal(a, b, [](unsigned char x, unsigned char y) {
        return std::tolower(x) == std::tolower(y);
    });
}

inline void onpc_put16(std::vector<std::uint8_t>& out, std::uint16_t value) {
    out.push_back(static_cast<std::uint8_t>(value & 0xFFU));
    out.push_back(static_cast<std::uint8_t>((value >> 8) & 0xFFU));
}

inline void onpc_put32(std::vector<std::uint8_t>& out, std::uint32_t value) {
    for (int shift = 0; shift < 32; shift += 8)
        out.push_back(static_cast<std::uint8_t>((value >> shift) & 0xFFU));
}

class OnpcReader final {
public:
    explicit OnpcReader(std::span<const std::uint8_t> bytes) noexcept : bytes_{bytes} {}

    [[nodiscard]] bool take(std::size_t count, std::span<const std::uint8_t>& out) noexcept {
        if (bytes_.size() - offset_ < count) return false;
        out = bytes_.subspan(offset_, count);
        offset_ += count;
        return true;
    }
    [[nodiscard]] bool u8(std::uint8_t& out) noexcept {
        std::span<const std::uint8_t> value;
        if (!take(1, value)) return false;
        out = value[0];
        return true;
    }
    [[nodiscard]] bool u16(std::uint16_t& out) noexcept {
        std::span<const std::uint8_t> value;
        if (!take(2, value)) return false;
        out = static_cast<std::uint16_t>(value[0] | (static_cast<std::uint16_t>(value[1]) << 8));
        return true;
    }
    [[nodiscard]] bool u32(std::uint32_t& out) noexcept {
        std::span<const std::uint8_t> value;
        if (!take(4, value)) return false;
        out = static_cast<std::uint32_t>(value[0]) | (static_cast<std::uint32_t>(value[1]) << 8) |
              (static_cast<std::uint32_t>(value[2]) << 16) | (static_cast<std::uint32_t>(value[3]) << 24);
        return true;
    }
    [[nodiscard]] bool done() const noexcept { return offset_ == bytes_.size(); }

private:
    std::span<const std::uint8_t> bytes_;
    std::size_t offset_{};
};

[[nodiscard]] inline std::string binding_key(const ObjectNpcBinding& value) {
    return onpc_lower(value.ref_plugin) + "|" + std::to_string(value.ref_id) + "|" +
           onpc_lower(value.base_plugin) + "|" + std::to_string(value.base_id);
}

}  // namespace detail

[[nodiscard]] inline bool same_object_npc_binding(const ObjectNpcBinding& left,
                                                  const ObjectNpcBinding& right) noexcept {
    return left.ref_id == right.ref_id && left.base_id == right.base_id &&
           detail::onpc_equal_ci(left.ref_plugin, right.ref_plugin) &&
           detail::onpc_equal_ci(left.base_plugin, right.base_plugin);
}

[[nodiscard]] inline bool valid_object_npc_plugin_name(std::string_view name) noexcept {
    if (name.size() < 5 || name.size() > 255) return false;
    for (const auto ch : name) {
        const auto byte = static_cast<unsigned char>(ch);
        if (byte < 0x20 || byte == 0x7F || ch == '/' || ch == '\\') return false;
    }
    const auto dot = name.substr(name.size() - 4);
    if (dot[0] != '.') return false;
    const auto e = static_cast<char>(std::tolower(static_cast<unsigned char>(dot[1])));
    const auto s = static_cast<char>(std::tolower(static_cast<unsigned char>(dot[2])));
    const auto m = static_cast<char>(std::tolower(static_cast<unsigned char>(dot[3])));
    return e == 'e' && s == 's' && (m == 'm' || m == 'p' || m == 'l');
}

[[nodiscard]] constexpr bool valid_object_npc_local_id(std::uint32_t id) noexcept {
    return id != 0 && id <= 0x00FFFFFFU;
}

[[nodiscard]] constexpr bool valid_object_npc_moved_id(std::uint32_t id) noexcept {
    return (id >> 24) == 0xFFU && id != 0xFF000000U;
}

[[nodiscard]] inline bool valid_object_npc_name(std::string_view name) noexcept {
    if (name.size() > maximum_object_npc_name_bytes) return false;
    for (const auto ch : name) {
        const auto byte = static_cast<unsigned char>(ch);
        if (byte < 0x20 || byte == 0x7F) return false;
    }
    return true;
}

[[nodiscard]] inline bool valid_object_npc_binding(const ObjectNpcBinding& value) noexcept {
    return valid_object_npc_plugin_name(value.ref_plugin) && valid_object_npc_local_id(value.ref_id) &&
           valid_object_npc_plugin_name(value.base_plugin) && valid_object_npc_local_id(value.base_id);
}

[[nodiscard]] inline bool valid_object_npc_record(const ObjectNpcRecord& record) noexcept {
    return valid_object_npc_binding(record.binding) &&
           (!record.moved || valid_object_npc_moved_id(*record.moved)) &&
           valid_object_npc_name(record.name) &&
           valid_object_npc_name(record.previous_name);
}

// ONPC v1, little endian: u16 count, then per record:
// u8 ref_plugin_len + ref_plugin, u32 ref_id, u8 base_plugin_len + base_plugin, u32 base_id,
// u8 flags (bit 0 = has_moved), optional u32 moved (0xFF), u16 name_len + name.
[[nodiscard]] inline std::optional<std::vector<std::uint8_t>> encode_object_npc_records(
    std::span<const ObjectNpcRecord> records) {
    if (records.size() > maximum_object_npc_records) return std::nullopt;
    std::unordered_set<std::string> seen;
    std::vector<std::uint8_t> out;
    detail::onpc_put16(out, static_cast<std::uint16_t>(records.size()));
    for (const auto& record : records) {
        if (!valid_object_npc_record(record)) return std::nullopt;
        if (!seen.insert(detail::binding_key(record.binding)).second) return std::nullopt;
        out.push_back(static_cast<std::uint8_t>(record.binding.ref_plugin.size()));
        out.insert(out.end(), record.binding.ref_plugin.begin(), record.binding.ref_plugin.end());
        detail::onpc_put32(out, record.binding.ref_id);
        out.push_back(static_cast<std::uint8_t>(record.binding.base_plugin.size()));
        out.insert(out.end(), record.binding.base_plugin.begin(), record.binding.base_plugin.end());
        detail::onpc_put32(out, record.binding.base_id);
        const std::uint8_t flags = static_cast<std::uint8_t>(
            (record.moved ? onpc_flag_has_moved : 0) |
            (!record.previous_name.empty() ? onpc_flag_has_previous_name : 0));
        out.push_back(flags);
        if (record.moved) detail::onpc_put32(out, *record.moved);
        detail::onpc_put16(out, static_cast<std::uint16_t>(record.name.size()));
        out.insert(out.end(), record.name.begin(), record.name.end());
        if (!record.previous_name.empty()) {
            detail::onpc_put16(out, static_cast<std::uint16_t>(record.previous_name.size()));
            out.insert(out.end(), record.previous_name.begin(), record.previous_name.end());
        }
    }
    if (out.size() > maximum_object_npc_bytes) return std::nullopt;
    return out;
}

[[nodiscard]] inline std::optional<std::vector<ObjectNpcRecord>> decode_object_npc_records(
    std::span<const std::uint8_t> bytes) {
    if (bytes.size() > maximum_object_npc_bytes) return std::nullopt;
    detail::OnpcReader reader{bytes};
    std::uint16_t count{};
    if (!reader.u16(count) || count > maximum_object_npc_records) return std::nullopt;
    std::vector<ObjectNpcRecord> records;
    records.reserve(count);
    std::unordered_set<std::string> seen;
    for (std::uint16_t index = 0; index < count; ++index) {
        ObjectNpcRecord record;
        std::uint8_t ref_len{}, base_len{}, flags{};
        std::span<const std::uint8_t> ref_bytes, base_bytes, name_bytes;
        if (!reader.u8(ref_len) || !reader.take(ref_len, ref_bytes) || !reader.u32(record.binding.ref_id) ||
            !reader.u8(base_len) || !reader.take(base_len, base_bytes) || !reader.u32(record.binding.base_id) ||
            !reader.u8(flags))
            return std::nullopt;
        if ((flags & ~(onpc_flag_has_moved | onpc_flag_has_previous_name)) != 0) return std::nullopt;
        record.binding.ref_plugin.assign(ref_bytes.begin(), ref_bytes.end());
        record.binding.base_plugin.assign(base_bytes.begin(), base_bytes.end());
        if ((flags & onpc_flag_has_moved) != 0) {
            std::uint32_t moved{};
            if (!reader.u32(moved)) return std::nullopt;
            record.moved = moved;
        }
        std::uint16_t name_len{};
        if (!reader.u16(name_len) || name_len > maximum_object_npc_name_bytes || !reader.take(name_len, name_bytes))
            return std::nullopt;
        record.name.assign(name_bytes.begin(), name_bytes.end());
        if ((flags & onpc_flag_has_previous_name) != 0) {
            std::uint16_t prev_len{};
            std::span<const std::uint8_t> prev_bytes;
            if (!reader.u16(prev_len) || prev_len == 0 || prev_len > maximum_object_npc_name_bytes ||
                !reader.take(prev_len, prev_bytes))
                return std::nullopt;
            record.previous_name.assign(prev_bytes.begin(), prev_bytes.end());
        }
        if (!valid_object_npc_record(record)) return std::nullopt;
        if (!seen.insert(detail::binding_key(record.binding)).second) return std::nullopt;
        records.push_back(std::move(record));
    }
    if (!reader.done()) return std::nullopt;
    return records;
}

class ObjectNpcStore final {
public:
    [[nodiscard]] std::vector<ObjectNpcRecord> records() const {
        std::scoped_lock lock{mutex_};
        return records_;
    }

    [[nodiscard]] std::size_t size() const {
        std::scoped_lock lock{mutex_};
        return records_.size();
    }

    [[nodiscard]] std::optional<std::uint32_t> moved_for(const ObjectNpcBinding& binding) const {
        std::scoped_lock lock{mutex_};
        for (const auto& record : records_)
            if (same_object_npc_binding(record.binding, binding)) return record.moved;
        return std::nullopt;
    }

    [[nodiscard]] std::optional<std::string> previous_name_for(const ObjectNpcBinding& binding) const {
        std::scoped_lock lock{mutex_};
        for (const auto& record : records_)
            if (same_object_npc_binding(record.binding, binding) && !record.previous_name.empty())
                return record.previous_name;
        return std::nullopt;
    }

    bool set_previous_name(const ObjectNpcBinding& binding, std::string_view previous_name) {
        if (!valid_object_npc_binding(binding) || !valid_object_npc_name(previous_name)) return false;
        std::scoped_lock lock{mutex_};
        for (auto& existing : records_) {
            if (same_object_npc_binding(existing.binding, binding)) {
                existing.previous_name = std::string{previous_name};
                return true;
            }
        }
        return false;
    }

    bool remove(const ObjectNpcBinding& binding) {
        std::scoped_lock lock{mutex_};
        return std::erase_if(records_, [&](const auto& record) {
            return same_object_npc_binding(record.binding, binding);
        }) != 0;
    }

    bool upsert(ObjectNpcRecord record) {
        if (!valid_object_npc_record(record)) return false;
        std::scoped_lock lock{mutex_};
        for (auto& existing : records_) {
            if (same_object_npc_binding(existing.binding, record.binding)) {
                existing.moved = record.moved;
                if (!record.name.empty()) existing.name = std::move(record.name);
                if (!record.previous_name.empty()) existing.previous_name = std::move(record.previous_name);
                return true;
            }
        }
        if (records_.size() >= maximum_object_npc_records) return false;
        records_.push_back(std::move(record));
        return true;
    }

    bool set_moved(const ObjectNpcBinding& binding, std::optional<std::uint32_t> moved, std::string_view name = {}) {
        if (!valid_object_npc_binding(binding) || (moved && !valid_object_npc_moved_id(*moved)) ||
            !valid_object_npc_name(name))
            return false;
        std::scoped_lock lock{mutex_};
        for (auto& existing : records_) {
            if (same_object_npc_binding(existing.binding, binding)) {
                existing.moved = moved;
                if (!name.empty()) existing.name = std::string{name};
                return true;
            }
        }
        if (!moved) return true;
        if (records_.size() >= maximum_object_npc_records) return false;
        records_.push_back(ObjectNpcRecord{binding, moved, std::string{name}});
        return true;
    }

    void restore(std::vector<ObjectNpcRecord> records) {
        std::scoped_lock lock{mutex_};
        records_.clear();
        for (auto& record : records) {
            if (records_.size() >= maximum_object_npc_records || !valid_object_npc_record(record)) continue;
            if (std::ranges::any_of(records_, [&](const auto& seen) {
                    return same_object_npc_binding(seen.binding, record.binding);
                }))
                continue;
            records_.push_back(std::move(record));
        }
    }

    void clear() {
        std::scoped_lock lock{mutex_};
        records_.clear();
    }

private:
    mutable std::mutex mutex_;
    std::vector<ObjectNpcRecord> records_;
};

inline ObjectNpcStore& object_npc_store() {
    static ObjectNpcStore store;
    return store;
}

template <class Serialization>
bool write_object_npcs(const Serialization& serialization, const ObjectNpcStore& store) {
    const auto records = store.records();
    if (records.empty()) return true;
    const auto bytes = encode_object_npc_records(records);
    return bytes && serialization.WriteRecord(object_npc_record_type, object_npc_record_version, bytes->data(),
                                              static_cast<std::uint32_t>(bytes->size()));
}

template <class Serialization>
bool read_object_npcs(const Serialization& serialization, std::uint32_t version, std::uint32_t length,
                      ObjectNpcStore& store) {
    if (version != object_npc_record_version || length > maximum_object_npc_bytes) return false;
    std::vector<std::uint8_t> bytes(length);
    if (length != 0 && serialization.ReadRecordData(bytes.data(), length) != length) return false;
    auto records = decode_object_npc_records(bytes);
    if (!records) return false;
    store.restore(std::move(*records));
    return true;
}

}  // namespace synth::core
