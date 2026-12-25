// Thread-safe plugin status and non-secret settings cache; see PluginSync.h.

#include "features/plugins/PluginSync.h"

#include "features/plugins/PluginSettingsClient.h"

#include <algorithm>
#include <charconv>
#include <cmath>
#include <limits>
#include <set>
#include <utility>

namespace synth {

namespace {

std::vector<long long> version_parts(std::string_view version) {
    std::vector<long long> parts;
    std::size_t start = 0;
    while (start <= version.size()) {
        const auto dot = version.find('.', start);
        const auto piece = version.substr(start, dot == std::string_view::npos ? std::string_view::npos : dot - start);
        long long value = 0;
        std::from_chars(piece.data(), piece.data() + piece.size(), value);
        parts.push_back(value);
        if (dot == std::string_view::npos) break;
        start = dot + 1;
    }
    return parts;
}

std::string join_changed_keys_bounded(const std::vector<std::string>& keys, std::size_t max_bytes) {
    std::string out;
    for (const auto& key : keys) {
        const std::size_t needed = (out.empty() ? 0 : 1) + key.size();
        if (out.size() + needed > max_bytes) break;
        if (!out.empty()) out.push_back(',');
        out.append(key);
    }
    return out;
}

}  // namespace

PluginSync& PluginSync::get() {
    static PluginSync instance;
    return instance;
}

bool PluginSync::version_at_least(std::string_view version, std::string_view minimum) {
    if (minimum.empty()) return true;
    auto have = version_parts(version);
    auto need = version_parts(minimum);
    const auto size = std::max(have.size(), need.size());
    have.resize(size, 0);
    need.resize(size, 0);
    return have >= need;
}

std::uint64_t PluginSync::cache_epoch() const noexcept {
    std::scoped_lock lock{mutex_};
    return cache_epoch_;
}

std::vector<PluginSync::SettingsChangedNotification> PluginSync::apply_sync_snapshot(
    const json::Value& snapshot,
    std::optional<std::uint64_t> expected_epoch) {
    std::vector<SettingsChangedNotification> notifications;
    if (!snapshot.is_object()) return notifications;

    const auto* status_val = snapshot.find("status");
    const auto* settings_val = snapshot.find("settings");
    if (!status_val || !status_val->is_object()) return notifications;

    std::map<std::string, PluginStatus> next_status;
    for (const auto& [id, entry] : status_val->as_object()) {
        if (!PluginSettingsClient::is_valid_plugin_id(id) || !entry.is_object()) continue;
        PluginStatus st;
        if (const auto* en = entry.find("enabled"); en && en->is_bool()) st.enabled = en->as_bool();
        if (const auto* s = entry.find("state"); s && s->is_string()) st.state = s->as_string();
        if (const auto* v = entry.find("version"); v && v->is_string()) st.version = v->as_string();
        next_status.emplace(id, std::move(st));
    }

    std::map<std::string, std::map<std::string, json::Value>> next_settings;
    if (settings_val && settings_val->is_object()) {
        for (const auto& [id, values] : settings_val->as_object()) {
            if (!PluginSettingsClient::is_valid_plugin_id(id) || !values.is_object()) continue;
            std::map<std::string, json::Value> map_values;
            for (const auto& [key, val] : values.as_object()) {
                if (!PluginSettingsClient::is_valid_setting_key(key)) continue;
                map_values.emplace(key, val);
            }
            next_settings.emplace(id, std::move(map_values));
        }
    }

    std::scoped_lock lock{mutex_};
    if (expected_epoch && *expected_epoch != cache_epoch_) return notifications;
    const bool had_snapshot = has_snapshot_;

    if (had_snapshot) {
        for (const auto& [id, st] : next_status) {
            if (!st.enabled) continue;
            const auto old_it = settings_.find(id);
            const auto new_it = next_settings.find(id);
            static const std::map<std::string, json::Value> kEmptyMap;
            const auto& old_map = (old_it != settings_.end()) ? old_it->second : kEmptyMap;
            const auto& new_map = (new_it != next_settings.end()) ? new_it->second : kEmptyMap;

            std::set<std::string> all_keys;
            for (const auto& [k, _] : old_map) all_keys.insert(k);
            for (const auto& [k, _] : new_map) all_keys.insert(k);

            std::vector<std::string> changed;
            for (const auto& key : all_keys) {
                const auto o = old_map.find(key);
                const auto n = new_map.find(key);
                const bool in_old = o != old_map.end();
                const bool in_new = n != new_map.end();
                if (in_old != in_new || (in_old && in_new && !(o->second == n->second))) {
                    changed.push_back(key);
                }
            }
            if (!changed.empty()) {
                SettingsChangedNotification note;
                note.plugin_id = id;
                note.snake_id = PluginSettingsClient::plugin_id_to_snake(id);
                note.event_name = "SYNTH_Plugin_" + note.snake_id + "_" + std::string{kSettingsChangedSuffix};
                note.changed_csv = join_changed_keys_bounded(changed, kMaxSettingsChangedBytes);
                note.changed_count = static_cast<std::uint32_t>(changed.size());
                if (pending_notifications_.size() >= kMaxPendingNotifications) {
                    pending_notifications_.erase(pending_notifications_.begin());
                }
                pending_notifications_.push_back(note);
                notifications.push_back(std::move(note));
            }
        }
    }

    status_ = std::move(next_status);
    settings_ = std::move(next_settings);
    has_snapshot_ = true;
    return notifications;
}

std::vector<PluginSync::SettingsChangedNotification> PluginSync::take_pending_notifications() {
    std::scoped_lock lock{mutex_};
    std::vector<SettingsChangedNotification> out;
    out.swap(pending_notifications_);
    return out;
}

void PluginSync::dispatch_listeners(const SettingsChangedNotification& notification) const {
    std::vector<Listener> snapshot;
    {
        std::scoped_lock lock{mutex_};
        snapshot.reserve(listeners_.size());
        for (const auto& listener : listeners_) {
            if (listener.plugin_id.empty() || listener.plugin_id == notification.plugin_id) {
                snapshot.push_back(listener);
            }
        }
    }
    if (snapshot.empty()) return;
    SynthPluginSettingsChangedV5 event{};
    event.size = sizeof(SynthPluginSettingsChangedV5);
    event.changed_count = notification.changed_count;
    event.plugin_id = notification.plugin_id.c_str();
    event.event_name = notification.event_name.c_str();
    event.changed_csv = notification.changed_csv.c_str();
    for (const auto& listener : snapshot) {
        if (listener.callback) {
            try {
                listener.callback(&event, listener.context);
            } catch (...) {
                // Isolate third-party native listeners from crashing the game pump.
            }
        }
    }
}

std::uint32_t PluginSync::register_listener(
    std::string_view plugin_id,
    SynthPluginSettingsChangedCallbackV5 callback,
    void* context) {
    if (!callback) return SYNTH_EXTERNAL_INVALID;
    std::string folded;
    if (!plugin_id.empty()) {
        folded = PluginSettingsClient::ascii_lower(plugin_id);
        if (!PluginSettingsClient::is_valid_plugin_id(folded)) {
            return SYNTH_EXTERNAL_INVALID;
        }
    }
    std::scoped_lock lock{mutex_};
    for (const auto& existing : listeners_) {
        if (existing.callback == callback && existing.context == context && existing.plugin_id == folded) {
            return SYNTH_EXTERNAL_INVALID;
        }
    }
    if (listeners_.size() >= kMaxListeners) return SYNTH_EXTERNAL_BUSY;
    listeners_.push_back(Listener{std::move(folded), callback, context});
    return SYNTH_EXTERNAL_ACCEPTED;
}

std::uint32_t PluginSync::unregister_listener(
    SynthPluginSettingsChangedCallbackV5 callback,
    void* context) {
    if (!callback) return SYNTH_EXTERNAL_INVALID;
    std::scoped_lock lock{mutex_};
    const auto before = listeners_.size();
    std::erase_if(listeners_, [&](const Listener& item) {
        return item.callback == callback && item.context == context;
    });
    return listeners_.size() < before ? SYNTH_EXTERNAL_ACCEPTED : SYNTH_EXTERNAL_INVALID;
}

std::string PluginSync::plugin_version(std::string_view id) const {
    const auto folded = PluginSettingsClient::ascii_lower(id);
    std::scoped_lock lock{mutex_};
    const auto it = status_.find(folded);
    return it != status_.end() ? it->second.version : std::string{};
}

bool PluginSync::is_plugin_enabled(std::string_view id, std::string_view min_version) const {
    const auto folded = PluginSettingsClient::ascii_lower(id);
    std::scoped_lock lock{mutex_};
    const auto it = status_.find(folded);
    if (it == status_.end() || !it->second.enabled) return false;
    return version_at_least(it->second.version, min_version);
}

std::optional<json::Value> PluginSync::raw_setting(std::string_view id, std::string_view key) const {
    const auto folded_id = PluginSettingsClient::ascii_lower(id);
    const auto folded_key = PluginSettingsClient::ascii_lower(key);
    std::scoped_lock lock{mutex_};
    const auto pit = settings_.find(folded_id);
    if (pit == settings_.end()) return std::nullopt;
    const auto kit = pit->second.find(folded_key);
    if (kit == pit->second.end()) return std::nullopt;
    return kit->second;
}

std::string PluginSync::plugin_setting(std::string_view id, std::string_view key) const {
    const auto value = raw_setting(id, key);
    if (!value || value->is_null()) return {};
    if (value->is_string()) return value->as_string();
    try {
        return json::write(*value);
    } catch (...) {
        return {};
    }
}

std::int32_t PluginSync::plugin_setting_int(
    std::string_view id, std::string_view key, std::int32_t fallback) const {
    const auto value = raw_setting(id, key);
    if (!value || !value->is_number()) return fallback;
    constexpr double kLowest = static_cast<double>(std::numeric_limits<std::int32_t>::min());
    constexpr double kHighest = static_cast<double>(std::numeric_limits<std::int32_t>::max());
    if (const auto* s = std::get_if<std::int64_t>(&value->storage())) {
        return (*s >= std::numeric_limits<std::int32_t>::min() &&
                *s <= std::numeric_limits<std::int32_t>::max())
                   ? static_cast<std::int32_t>(*s)
                   : fallback;
    }
    if (const auto* u = std::get_if<std::uint64_t>(&value->storage())) {
        return (*u <= static_cast<std::uint64_t>(std::numeric_limits<std::int32_t>::max()))
                   ? static_cast<std::int32_t>(*u)
                   : fallback;
    }
    const double number = value->as_double();
    if (std::isfinite(number) && number == std::floor(number) && number >= kLowest && number <= kHighest) {
        return static_cast<std::int32_t>(number);
    }
    return fallback;
}

float PluginSync::plugin_setting_float(
    std::string_view id, std::string_view key, float fallback) const {
    const auto value = raw_setting(id, key);
    if (!value || !value->is_number()) return fallback;
    const float number = static_cast<float>(value->as_double());
    return std::isfinite(number) ? number : fallback;
}

bool PluginSync::plugin_setting_bool(
    std::string_view id, std::string_view key, bool fallback) const {
    const auto value = raw_setting(id, key);
    return (value && value->is_bool()) ? value->as_bool() : fallback;
}

bool PluginSync::has_snapshot() const noexcept {
    std::scoped_lock lock{mutex_};
    return has_snapshot_;
}

void PluginSync::clear_cache() {
    std::scoped_lock lock{mutex_};
    ++cache_epoch_;
    has_snapshot_ = false;
    status_.clear();
    settings_.clear();
    pending_notifications_.clear();
}

void PluginSync::reset_for_test() {
    std::scoped_lock lock{mutex_};
    ++cache_epoch_;
    has_snapshot_ = false;
    status_.clear();
    settings_.clear();
    pending_notifications_.clear();
    listeners_.clear();
}

}  // namespace synth
