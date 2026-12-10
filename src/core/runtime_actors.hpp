#pragma once

#include "core/save_context.hpp"

#include <algorithm>
#include <array>
#include <cctype>
#include <cstdint>
#include <cstdio>
#include <deque>
#include <mutex>
#include <optional>
#include <span>
#include <string>
#include <string_view>
#include <unordered_map>
#include <unordered_set>
#include <utility>
#include <vector>

// Runtime (0xFF) actors (identity.runtime_actors, protocol/v2/README.md "Runtime actors"). The engine reuses 0xFF form ids,
// so SYNTH names each runtime actor it cares about with its own random UUID v4, kept in the co-save record RACT next to SCTX.
// Engine-free: the adapter supplies form ids and the details it read on the game thread; the client sends what this queues.
namespace synth::core {

inline constexpr std::uint32_t runtime_actors_record_type = 0x52414354; // RACT
inline constexpr std::uint32_t runtime_actors_record_version = 1;
inline constexpr std::size_t maximum_runtime_actors = 2048;
inline constexpr std::size_t maximum_pending_runtime_actors = 256;
inline constexpr std::size_t maximum_runtime_actor_plugins = 255;
inline constexpr std::size_t maximum_runtime_actor_batch = 32;
// Header, a full plugin table and 2048 entries of the largest shape: the reader never accepts more.
inline constexpr std::size_t maximum_runtime_actor_bytes =
    4 + maximum_runtime_actor_plugins * 256 + maximum_runtime_actors * (16 + 4 + 1 + 32 + 2 + 4);

[[nodiscard]] constexpr bool runtime_form_id(std::uint32_t form_id) noexcept { return (form_id >> 24) == 0xFF; }

// A plugin plus its plugin-local id (6 hex digits on the wire; a light plugin's 3-digit id is zero-padded).
struct PluginLocal final {
    std::string plugin;
    std::uint32_t local_id{};
    bool operator==(const PluginLocal&) const = default;
};

[[nodiscard]] inline bool valid_plugin_name(std::string_view name) noexcept {
    if (name.size() < 5 || name.size() > 255) return false;
    for (const auto character : name) {
        const auto value = static_cast<unsigned char>(character);
        if (value < 0x20 || value == 0x7F || character == '/' || character == '\\') return false;
    }
    const auto dot = name.substr(name.size() - 4);
    if (dot[0] != '.') return false;
    const auto e = static_cast<char>(std::tolower(static_cast<unsigned char>(dot[1])));
    const auto s = static_cast<char>(std::tolower(static_cast<unsigned char>(dot[2])));
    const auto m = static_cast<char>(std::tolower(static_cast<unsigned char>(dot[3])));
    return e == 'e' && s == 's' && (m == 'm' || m == 'p' || m == 'l');
}

[[nodiscard]] inline bool valid_plugin_local(const PluginLocal& value) noexcept {
    return valid_plugin_name(value.plugin) && value.local_id <= 0xFFFFFF;
}

// One runtime actor SYNTH named. The form id is only the last place it was seen (a hint); the id is the identity.
struct RuntimeActorRecord final {
    PlaythroughUuid id{};
    std::uint32_t form_id{};
    bool acknowledged{}; // the server answered registered, existing or re_adopted
    std::optional<std::array<std::uint8_t, 32>> fingerprint;
    std::optional<PluginLocal> template_root;
    bool operator==(const RuntimeActorRecord&) const = default;
};

[[nodiscard]] inline std::string runtime_actor_id_text(const PlaythroughUuid& id) { return uuid_text(id); }

[[nodiscard]] inline std::optional<PlaythroughUuid> parse_runtime_actor_id(std::string_view text) noexcept {
    if (text.size() != 36) return std::nullopt;
    PlaythroughUuid id{};
    std::size_t out{};
    for (std::size_t index = 0; index < text.size(); ++index) {
        if (index == 8 || index == 13 || index == 18 || index == 23) {
            if (text[index] != '-') return std::nullopt;
            continue;
        }
        const auto digit = [](char value) -> int {
            if (value >= '0' && value <= '9') return value - '0';
            if (value >= 'a' && value <= 'f') return value - 'a' + 10;
            return -1;
        };
        const auto high = digit(text[index]);
        const auto low = index + 1 < text.size() ? digit(text[index + 1]) : -1;
        if (high < 0 || low < 0 || out >= id.size()) return std::nullopt;
        id[out++] = static_cast<std::uint8_t>((high << 4) | low);
        ++index;
    }
    if (out != id.size() || !valid_uuid_v4(id)) return std::nullopt;
    return id;
}

[[nodiscard]] inline std::string runtime_form_text(std::uint32_t form_id) {
    char text[11]{};
    std::snprintf(text, sizeof(text), "0x%08X", form_id);
    return text;
}

[[nodiscard]] inline std::string local_id_text(std::uint32_t local_id) {
    char text[7]{};
    std::snprintf(text, sizeof(text), "%06X", local_id & 0xFFFFFF);
    return text;
}

namespace detail {

inline void put16(std::vector<std::uint8_t>& out, std::uint16_t value) {
    out.push_back(static_cast<std::uint8_t>(value));
    out.push_back(static_cast<std::uint8_t>(value >> 8));
}

inline void put32(std::vector<std::uint8_t>& out, std::uint32_t value) {
    for (int shift = 0; shift < 32; shift += 8) out.push_back(static_cast<std::uint8_t>(value >> shift));
}

class RactReader final {
public:
    explicit RactReader(std::span<const std::uint8_t> bytes) noexcept : bytes_{bytes} {}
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
        out = static_cast<std::uint16_t>(value[0] | (value[1] << 8));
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

[[nodiscard]] inline std::string lower(std::string_view value) {
    std::string result{value};
    std::ranges::transform(result, result.begin(), [](unsigned char c) { return static_cast<char>(std::tolower(c)); });
    return result;
}

} // namespace detail

inline constexpr std::uint8_t ract_acknowledged = 0x01;
inline constexpr std::uint8_t ract_fingerprint = 0x02;
inline constexpr std::uint8_t ract_template = 0x04;

// RACT v1, little endian: u16 plugin count, then each plugin as u8 length and its name; u16 entry count, then each entry as
// a 16-byte UUID v4, u32 0xFF form id, u8 flags, an optional 32-byte fingerprint, and an optional template root as u16 plugin
// index and u32 local id. Records that break any limit are refused whole; nothing is partially restored.
[[nodiscard]] inline std::optional<std::vector<std::uint8_t>> encode_runtime_actors(std::span<const RuntimeActorRecord> records) {
    if (records.size() > maximum_runtime_actors) return std::nullopt;
    std::vector<std::string> plugins;
    std::unordered_map<std::string, std::uint16_t> plugin_index;
    for (const auto& record : records) {
        if (!record.template_root) continue;
        if (!valid_plugin_local(*record.template_root)) return std::nullopt;
        const auto key = detail::lower(record.template_root->plugin);
        if (plugin_index.contains(key)) continue;
        if (plugins.size() >= maximum_runtime_actor_plugins) return std::nullopt;
        plugin_index.emplace(key, static_cast<std::uint16_t>(plugins.size()));
        plugins.push_back(record.template_root->plugin);
    }
    std::vector<std::uint8_t> out;
    detail::put16(out, static_cast<std::uint16_t>(plugins.size()));
    for (const auto& plugin : plugins) {
        out.push_back(static_cast<std::uint8_t>(plugin.size()));
        out.insert(out.end(), plugin.begin(), plugin.end());
    }
    detail::put16(out, static_cast<std::uint16_t>(records.size()));
    for (const auto& record : records) {
        if (!valid_uuid_v4(record.id) || !runtime_form_id(record.form_id)) return std::nullopt;
        out.insert(out.end(), record.id.begin(), record.id.end());
        detail::put32(out, record.form_id);
        std::uint8_t flags = record.acknowledged ? ract_acknowledged : 0;
        if (record.fingerprint) flags |= ract_fingerprint;
        if (record.template_root) flags |= ract_template;
        out.push_back(flags);
        if (record.fingerprint) out.insert(out.end(), record.fingerprint->begin(), record.fingerprint->end());
        if (record.template_root) {
            detail::put16(out, plugin_index.at(detail::lower(record.template_root->plugin)));
            detail::put32(out, record.template_root->local_id);
        }
    }
    return out;
}

[[nodiscard]] inline std::optional<std::vector<RuntimeActorRecord>> decode_runtime_actors(std::span<const std::uint8_t> bytes) {
    if (bytes.size() > maximum_runtime_actor_bytes) return std::nullopt;
    detail::RactReader reader{bytes};
    std::uint16_t plugin_count{};
    if (!reader.u16(plugin_count) || plugin_count > maximum_runtime_actor_plugins) return std::nullopt;
    std::vector<std::string> plugins;
    std::unordered_set<std::string> plugin_keys;
    for (std::uint16_t index = 0; index < plugin_count; ++index) {
        std::uint8_t length{};
        std::span<const std::uint8_t> name;
        if (!reader.u8(length) || !reader.take(length, name)) return std::nullopt;
        std::string plugin(name.begin(), name.end());
        if (!valid_plugin_name(plugin) || !plugin_keys.insert(detail::lower(plugin)).second) return std::nullopt;
        plugins.push_back(std::move(plugin));
    }
    std::uint16_t count{};
    if (!reader.u16(count) || count > maximum_runtime_actors) return std::nullopt;
    std::vector<RuntimeActorRecord> records;
    records.reserve(count);
    std::unordered_set<std::string> ids;
    std::unordered_set<std::uint32_t> forms;
    for (std::uint16_t index = 0; index < count; ++index) {
        RuntimeActorRecord record;
        std::span<const std::uint8_t> id;
        std::uint8_t flags{};
        if (!reader.take(record.id.size(), id) || !reader.u32(record.form_id) || !reader.u8(flags)) return std::nullopt;
        std::ranges::copy(id, record.id.begin());
        if (!valid_uuid_v4(record.id) || !runtime_form_id(record.form_id) ||
            (flags & ~(ract_acknowledged | ract_fingerprint | ract_template)) != 0) return std::nullopt;
        if (!ids.insert(uuid_text(record.id)).second || !forms.insert(record.form_id).second) return std::nullopt;
        record.acknowledged = (flags & ract_acknowledged) != 0;
        if ((flags & ract_fingerprint) != 0) {
            std::span<const std::uint8_t> print;
            if (!reader.take(32, print)) return std::nullopt;
            std::array<std::uint8_t, 32> value{};
            std::ranges::copy(print, value.begin());
            record.fingerprint = value;
        }
        if ((flags & ract_template) != 0) {
            std::uint16_t plugin{};
            std::uint32_t local{};
            if (!reader.u16(plugin) || !reader.u32(local) || plugin >= plugins.size() || local > 0xFFFFFF) return std::nullopt;
            record.template_root = PluginLocal{plugins[plugin], local};
        }
        records.push_back(std::move(record));
    }
    if (!reader.done()) return std::nullopt;
    return records;
}

// What the adapter read on the game thread for one runtime actor it wants named.
struct RuntimeActorDetails final {
    std::uint32_t form_id{};
    std::string name;
    std::string sex{"unknown"};
    std::optional<PluginLocal> race, base, template_root;
    std::optional<std::array<std::uint8_t, 32>> fingerprint;
    std::string spawn_kind{"unknown"};
    std::optional<PluginLocal> cell, worldspace, location;
    std::uint64_t gamets{};
};

// The stable inputs a fingerprint hashes: never the name, the form id or anything a save changes.
[[nodiscard]] inline std::string runtime_actor_fingerprint_source(const RuntimeActorDetails& details) {
    const auto part = [](const std::optional<PluginLocal>& value) {
        return value ? detail::lower(value->plugin) + ":" + local_id_text(value->local_id) : std::string{"-"};
    };
    return "fo4|" + part(details.template_root) + "|" + part(details.base) + "|" + part(details.race) + "|" + details.sex;
}

struct RuntimeActorRegistration final {
    PlaythroughUuid id{};
    RuntimeActorDetails details;
    std::optional<std::uint32_t> claim_hint;
};

struct RuntimeActorRetirement final {
    PlaythroughUuid id{};
    std::string reason; // deleted or id_reused
};

// Process-wide store, guarded by one mutex. The game thread mints and validates; a network worker takes queued work.
class RuntimeActorStore final {
public:
    // Asks for a name for this actor (talk target, audience, follower, settler): the game thread fills its details later.
    bool want(std::uint32_t form_id) {
        std::scoped_lock lock{mutex_};
        if (!runtime_form_id(form_id) || by_form_.contains(form_id) || wanted_.size() >= maximum_pending_runtime_actors) return false;
        return wanted_.insert(form_id).second;
    }

    [[nodiscard]] std::vector<std::uint32_t> take_wanted() {
        std::scoped_lock lock{mutex_};
        std::vector<std::uint32_t> result(wanted_.begin(), wanted_.end());
        wanted_.clear();
        return result;
    }

    [[nodiscard]] bool known(std::uint32_t form_id) const {
        std::scoped_lock lock{mutex_};
        return by_form_.contains(form_id);
    }

    // The id SYNTH named the actor at this form id with, as wire text; empty when it has none.
    [[nodiscard]] std::string id_for(std::uint32_t form_id) const {
        std::scoped_lock lock{mutex_};
        const auto found = by_form_.find(form_id);
        return found == by_form_.end() ? std::string{} : uuid_text(records_[found->second].id);
    }

    // Names a new runtime actor with a fresh random UUID and queues its registration. False when the actor is already
    // named, the details are invalid, or a bound (2048 named, 256 pending) is reached: nothing changes then.
    bool mint(RuntimeActorDetails details, PlaythroughUuid random) {
        std::scoped_lock lock{mutex_};
        if (!runtime_form_id(details.form_id) || details.name.empty() || details.name.size() > 255 ||
            by_form_.contains(details.form_id) || records_.size() >= maximum_runtime_actors ||
            pending_.size() >= maximum_pending_runtime_actors) return false;
        RuntimeActorRecord record{uuid_v4(random), details.form_id, false, details.fingerprint, details.template_root};
        for (const auto& existing : records_) if (existing.id == record.id) return false;
        by_form_.emplace(record.form_id, records_.size());
        records_.push_back(record);
        pending_.push_back(RuntimeActorRegistration{record.id, std::move(details), std::nullopt});
        return true;
    }

    // Up to 32 queued registrations, oldest first; requeue_registrations puts back the ones a failed send did not deliver.
    [[nodiscard]] std::vector<RuntimeActorRegistration> take_registrations(std::size_t limit = maximum_runtime_actor_batch) {
        std::scoped_lock lock{mutex_};
        std::vector<RuntimeActorRegistration> result;
        while (!pending_.empty() && result.size() < std::min(limit, maximum_runtime_actor_batch)) {
            result.push_back(std::move(pending_.front()));
            pending_.pop_front();
        }
        return result;
    }

    void requeue_registrations(std::vector<RuntimeActorRegistration> registrations) {
        std::scoped_lock lock{mutex_};
        for (auto it = registrations.rbegin(); it != registrations.rend(); ++it) {
            if (pending_.size() >= maximum_pending_runtime_actors) break;
            if (index_of(it->id)) pending_.push_front(std::move(*it));
        }
    }

    // The server's answer for one id: accepted results mark the record acknowledged; rebind_required and invalid_identity
    // forget it (a later want() mints a new id); every other refusal keeps it unacknowledged for the next load's sync.
    void answered(std::string_view id_text, std::string_view status, std::string_view reason) {
        const auto id = parse_runtime_actor_id(id_text);
        if (!id) return;
        std::scoped_lock lock{mutex_};
        const auto index = index_of(*id);
        if (!index) return;
        if (status == "registered" || status == "existing" || status == "re_adopted") {
            records_[*index].acknowledged = true;
        } else if (status == "rejected" && (reason == "rebind_required" || reason == "invalid_identity")) {
            erase_locked(*index);
        }
    }

    // Forgets an actor the engine deleted or gave its form id to another actor, and queues the retirement.
    bool retire(std::uint32_t form_id, std::string reason) {
        std::scoped_lock lock{mutex_};
        const auto found = by_form_.find(form_id);
        if (found == by_form_.end() || (reason != "deleted" && reason != "id_reused")) return false;
        const auto record = records_[found->second];
        erase_locked(found->second);
        if (record.acknowledged && retirements_.size() < maximum_pending_runtime_actors)
            retirements_.push_back(RuntimeActorRetirement{record.id, std::move(reason)});
        return true;
    }

    [[nodiscard]] std::optional<RuntimeActorRetirement> take_retirement() {
        std::scoped_lock lock{mutex_};
        if (retirements_.empty()) return std::nullopt;
        auto result = std::move(retirements_.front());
        retirements_.pop_front();
        return result;
    }

    // Co-save: the records to write, and the records a load restored (replacing everything; queues are cleared and a
    // post-load sync becomes due once the adapter validated them).
    [[nodiscard]] std::vector<RuntimeActorRecord> records() const {
        std::scoped_lock lock{mutex_};
        return records_;
    }

    void restore(std::vector<RuntimeActorRecord> records) {
        std::scoped_lock lock{mutex_};
        clear_locked();
        for (auto& record : records) {
            if (records_.size() >= maximum_runtime_actors || by_form_.contains(record.form_id)) continue;
            by_form_.emplace(record.form_id, records_.size());
            records_.push_back(std::move(record));
        }
        validation_due_ = true;
    }

    void clear() {
        std::scoped_lock lock{mutex_};
        clear_locked();
    }

    // After a load, once: the restored records for the game thread to check against the engine.
    [[nodiscard]] std::optional<std::vector<RuntimeActorRecord>> take_validation() {
        std::scoped_lock lock{mutex_};
        if (!std::exchange(validation_due_, false)) return std::nullopt;
        return records_;
    }

    // The validated set: an unacknowledged record is registered again (claim hint = its form id); a sync is due.
    void validated(const std::vector<RuntimeActorDetails>& unacknowledged) {
        std::scoped_lock lock{mutex_};
        for (const auto& details : unacknowledged) {
            const auto found = by_form_.find(details.form_id);
            if (found == by_form_.end() || pending_.size() >= maximum_pending_runtime_actors) continue;
            const auto& record = records_[found->second];
            pending_.push_back(RuntimeActorRegistration{record.id, details, std::nullopt});
        }
        sync_due_ = true;
    }

    // The post-load sync: every acknowledged id with the form id it holds now. Taken once per validated load.
    [[nodiscard]] std::optional<std::vector<std::pair<PlaythroughUuid, std::uint32_t>>> take_sync() {
        std::scoped_lock lock{mutex_};
        if (!std::exchange(sync_due_, false)) return std::nullopt;
        std::vector<std::pair<PlaythroughUuid, std::uint32_t>> result;
        for (const auto& record : records_) if (record.acknowledged) result.emplace_back(record.id, record.form_id);
        return result;
    }

    void sync_failed() {
        std::scoped_lock lock{mutex_};
        sync_due_ = true;
    }

    // Whether a network worker has anything to send: registrations, retirements or a due sync.
    [[nodiscard]] bool has_work() const {
        std::scoped_lock lock{mutex_};
        return !pending_.empty() || !retirements_.empty() || sync_due_;
    }

    [[nodiscard]] std::size_t size() const {
        std::scoped_lock lock{mutex_};
        return records_.size();
    }

    [[nodiscard]] std::size_t pending() const {
        std::scoped_lock lock{mutex_};
        return pending_.size();
    }

private:
    [[nodiscard]] std::optional<std::size_t> index_of(const PlaythroughUuid& id) const {
        for (std::size_t index = 0; index < records_.size(); ++index) if (records_[index].id == id) return index;
        return std::nullopt;
    }

    void erase_locked(std::size_t index) {
        const auto id = records_[index].id;
        records_.erase(records_.begin() + static_cast<std::ptrdiff_t>(index));
        by_form_.clear();
        for (std::size_t i = 0; i < records_.size(); ++i) by_form_.emplace(records_[i].form_id, i);
        std::erase_if(pending_, [&](const RuntimeActorRegistration& item) { return item.id == id; });
    }

    void clear_locked() {
        records_.clear();
        by_form_.clear();
        wanted_.clear();
        pending_.clear();
        retirements_.clear();
        validation_due_ = false;
        sync_due_ = false;
    }

    mutable std::mutex mutex_;
    std::vector<RuntimeActorRecord> records_;
    std::unordered_map<std::uint32_t, std::size_t> by_form_;
    std::unordered_set<std::uint32_t> wanted_;
    std::deque<RuntimeActorRegistration> pending_;
    std::deque<RuntimeActorRetirement> retirements_;
    bool validation_due_{};
    bool sync_due_{};
};

inline RuntimeActorStore& runtime_actor_store() {
    static RuntimeActorStore store;
    return store;
}

// Co-save helpers shaped like the SCTX ones, so hostile and truncated records are testable without Fallout.
template <class Serialization>
bool write_runtime_actors(const Serialization& serialization, const RuntimeActorStore& store) {
    const auto records = store.records();
    if (records.empty()) return true;
    const auto bytes = encode_runtime_actors(records);
    return bytes && serialization.WriteRecord(runtime_actors_record_type, runtime_actors_record_version, bytes->data(),
                                              static_cast<std::uint32_t>(bytes->size()));
}

// Reads one RACT record body of the given length; any failure (wrong version, too long, short read, malformed) restores
// nothing, so the load continues with no runtime actor names.
template <class Serialization>
bool read_runtime_actors(const Serialization& serialization, std::uint32_t version, std::uint32_t length, RuntimeActorStore& store) {
    if (version != runtime_actors_record_version || length > maximum_runtime_actor_bytes) return false;
    std::vector<std::uint8_t> bytes(length);
    if (length != 0 && serialization.ReadRecordData(bytes.data(), length) != length) return false;
    auto records = decode_runtime_actors(bytes);
    if (!records) return false;
    store.restore(std::move(*records));
    return true;
}

} // namespace synth::core
