// Thread-safe cache of installed server extension status and non-secret settings (PLG-B).
// Engine-free and shared by both Flat (SYNTH.dll) and VR (SYNTHVR.dll): zero PrismaUI or game headers.
// Reads are safe from any thread (Papyrus tasklets, external C++ plugins via SynthExternalAPIV5, or game thread).
// Settings-change notifications are queued when snapshots are applied and drained on the game thread.

#pragma once

#include "integration/synth_external_api.h"
#include "protocol/json.hpp"

#include <cstddef>
#include <cstdint>
#include <map>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace synth {

class PluginSync final {
public:
    static constexpr std::size_t kMaxSettingsChangedBytes = 4096;
    static constexpr std::size_t kMaxPendingNotifications = 256;
    static constexpr std::size_t kMaxListeners = 64;
    static constexpr std::string_view kSettingsChangedSuffix = "SettingsChanged";

    struct PluginStatus final {
        bool enabled{false};
        std::string state;
        std::string version;
    };

    struct SettingsChangedNotification final {
        std::string plugin_id;
        std::string snake_id;
        std::string event_name;   // "SYNTH_Plugin_<snake>_SettingsChanged"
        std::string changed_csv;  // comma-joined changed non-secret keys, cut at key boundary <= 4 KiB
        std::uint32_t changed_count{0};
    };

    // Returns the process-wide cache shared by SynthExternalAPIV5, Papyrus SYNTHNative, and PluginSession.
    static PluginSync& get();

    // Returns the current cache invalidation epoch; incremented on every clear_cache() / reset_for_test().
    [[nodiscard]] std::uint64_t cache_epoch() const noexcept;

    // Merges GET /api/v1/extensions?fields=sync response JSON into the cache.
    // On the first valid snapshot, establishes the baseline without firing spurious change notifications.
    // On subsequent snapshots, computes per-enabled-plugin changed non-secret keys, enqueues notifications
    // for game-thread dispatch, and returns them.
    // When expected_epoch is provided and does not match the current cache_epoch(), the stale snapshot is ignored.
    std::vector<SettingsChangedNotification> apply_sync_snapshot(
        const json::Value& snapshot,
        std::optional<std::uint64_t> expected_epoch = std::nullopt);

    // Drains queued settings-changed notifications (called on the game thread).
    std::vector<SettingsChangedNotification> take_pending_notifications();

    // Invokes registered C++ settings-changed listeners matching notification.plugin_id (game thread).
    void dispatch_listeners(const SettingsChangedNotification& notification) const;

    // Any thread: register a C++ listener for one plugin_id (or empty for all plugins).
    // Returns SYNTH_EXTERNAL_ACCEPTED, SYNTH_EXTERNAL_INVALID, or SYNTH_EXTERNAL_BUSY.
    std::uint32_t register_listener(
        std::string_view plugin_id,
        SynthPluginSettingsChangedCallbackV5 callback,
        void* context);

    // Any thread: remove a previously registered (callback, context) pair.
    // Returns SYNTH_EXTERNAL_ACCEPTED or SYNTH_EXTERNAL_INVALID.
    std::uint32_t unregister_listener(
        SynthPluginSettingsChangedCallbackV5 callback,
        void* context);

    // Any thread: typed readers. Plugin IDs and setting keys are ASCII-lowercased before lookup.
    [[nodiscard]] std::string plugin_version(std::string_view id) const;
    [[nodiscard]] bool is_plugin_enabled(std::string_view id, std::string_view min_version = {}) const;
    [[nodiscard]] std::optional<json::Value> raw_setting(std::string_view id, std::string_view key) const;
    [[nodiscard]] std::string plugin_setting(std::string_view id, std::string_view key) const;
    [[nodiscard]] std::int32_t plugin_setting_int(
        std::string_view id, std::string_view key, std::int32_t fallback) const;
    [[nodiscard]] float plugin_setting_float(
        std::string_view id, std::string_view key, float fallback) const;
    [[nodiscard]] bool plugin_setting_bool(
        std::string_view id, std::string_view key, bool fallback) const;

    // True once at least one valid sync snapshot has been applied.
    [[nodiscard]] bool has_snapshot() const noexcept;

    // Compares dotted numeric version strings (e.g. "1.2.0" >= "1.1.5").
    [[nodiscard]] static bool version_at_least(std::string_view version, std::string_view minimum);

    // Resets cached status, settings, pending notifications, and listeners (tests and session reset).
    void reset_for_test();

    // Clears cached snapshot state without dropping registered native listeners (session teardown).
    void clear_cache();

private:
    struct Listener final {
        std::string plugin_id;  // empty = wildcard (all plugins)
        SynthPluginSettingsChangedCallbackV5 callback{nullptr};
        void* context{nullptr};
    };

    mutable std::mutex mutex_;
    std::uint64_t cache_epoch_{0};
    bool has_snapshot_{false};
    std::map<std::string, PluginStatus> status_;
    std::map<std::string, std::map<std::string, json::Value>> settings_;
    std::vector<SettingsChangedNotification> pending_notifications_;
    std::vector<Listener> listeners_;
};

}  // namespace synth
