#pragma once
#include "integration/external_requests.hpp"
#include "features/plugins/ModEvents.h"
#include "features/plugins/PluginActions.h"
#include "features/plugins/PluginSettingsClient.h"
#include "features/plugins/PluginSync.h"
#include "client/actor_locks.hpp"
#include "client/mouth_busy.hpp"
#include <cstring>

namespace synth::integration {
inline ExternalRequests external_requests;
}

// Stable C export; callable by native mods only while this module remains loaded. Version 1 keeps its original table;
// version 2 extends it with mod context events and plugin actions; version 3 adds mouth busy marks; version 4 adds
// animation-busy and speech-lock controls for third-party mod scenes; version 5 adds cached server plugin status/settings
// readers and settings-changed listener registration.
#if defined(_WIN32)
#define SYNTH_EXTERNAL_API_EXPORT __declspec(dllexport)
#else
#define SYNTH_EXTERNAL_API_EXPORT
#endif
extern "C" SYNTH_EXTERNAL_API_EXPORT const SynthExternalAPIV1* SYNTH_GetExternalAPI(std::uint32_t version) noexcept {
    static constexpr auto get_epoch = []() -> std::uint64_t { return synth::integration::external_requests.get_epoch(); };
    static constexpr auto submit = [](const SynthExternalRequestV1* request) -> std::uint32_t {
        return synth::integration::external_requests.submit(request);
    };
    static const SynthExternalAPIV1 api{sizeof(SynthExternalAPIV1),SYNTH_EXTERNAL_API_VERSION_1,get_epoch,submit};
    static const SynthExternalAPIV2 api_v2{
        sizeof(SynthExternalAPIV2),SYNTH_EXTERNAL_API_VERSION_2,get_epoch,submit,
        [](const SynthContextEventV2* event) noexcept -> std::uint32_t {
            // Read each caller string only up to one byte past its limit, so an unterminated buffer is refused.
            const auto bounded = [](const char* text, std::size_t limit) -> std::optional<std::string_view> {
                const auto* end = text ? static_cast<const char*>(std::memchr(text, 0, limit + 1)) : nullptr;
                if (!end) return std::nullopt;
                return std::string_view{text, static_cast<std::size_t>(end - text)};
            };
            if (!event || event->size != sizeof(SynthContextEventV2) || event->reserved != 0) return SYNTH_EXTERNAL_INVALID;
            const auto source = bounded(event->source, synth::core::mod_event_id_limit);
            const auto name = bounded(event->name, synth::core::mod_event_id_limit);
            const auto text = bounded(event->text, synth::core::mod_event_text_limit);
            if (!source || !name || !text) return SYNTH_EXTERNAL_INVALID;
            try { return synth::ModEvents::get().submit(*source, *name, *text); }
            catch (...) { return SYNTH_EXTERNAL_BUSY; }
        },
        [](const SynthPluginActionV2* action) noexcept -> std::uint32_t {
            try { return synth::PluginActions::get().registerAction(action); }
            catch (...) { return SYNTH_EXTERNAL_BUSY; }
        },
        [](const char* request_id, std::uint32_t outcome, const char* detail) noexcept -> std::uint32_t {
            try { return synth::PluginActions::get().complete(request_id, outcome, detail); }
            catch (...) { return SYNTH_EXTERNAL_INVALID; }
        }};
    static const SynthExternalAPIV3 api_v3{
        sizeof(SynthExternalAPIV3),SYNTH_EXTERNAL_API_VERSION_3,get_epoch,submit,
        api_v2.send_context_event,api_v2.register_action,api_v2.complete_action,
        [](std::uint32_t actor_form_id, std::uint32_t busy) noexcept -> std::uint32_t {
            try { return synth::client::MouthBusy::get().set(actor_form_id, busy != 0); }
            catch (...) { return SYNTH_EXTERNAL_BUSY; }
        },
        [](std::uint32_t actor_form_id) noexcept -> std::uint32_t {
            try { return synth::client::MouthBusy::get().is_busy(actor_form_id) ? 1u : 0u; }
            catch (...) { return 0u; }
        }};
    static const SynthExternalAPIV4 api_v4{
        sizeof(SynthExternalAPIV4),SYNTH_EXTERNAL_API_VERSION_4,get_epoch,submit,
        api_v2.send_context_event,api_v2.register_action,api_v2.complete_action,
        api_v3.set_mouth_busy,api_v3.is_mouth_busy,
        [](std::uint32_t actor_form_id, std::uint32_t busy) noexcept -> std::uint32_t {
            try { return synth::client::ActorLocks::get().set_animation_busy(actor_form_id, busy != 0); }
            catch (...) { return SYNTH_EXTERNAL_BUSY; }
        },
        [](std::uint32_t actor_form_id) noexcept -> std::uint32_t {
            try { return synth::client::ActorLocks::get().is_animation_busy(actor_form_id) ? 1u : 0u; }
            catch (...) { return 0u; }
        },
        [](std::uint32_t actor_form_id, std::uint32_t locked) noexcept -> std::uint32_t {
            try { return synth::client::ActorLocks::get().set_speech_locked(actor_form_id, locked != 0); }
            catch (...) { return SYNTH_EXTERNAL_BUSY; }
        },
        [](std::uint32_t actor_form_id) noexcept -> std::uint32_t {
            try { return synth::client::ActorLocks::get().is_speech_locked(actor_form_id) ? 1u : 0u; }
            catch (...) { return 0u; }
        }};
    static const SynthExternalAPIV5 api_v5{
        sizeof(SynthExternalAPIV5),SYNTH_EXTERNAL_API_VERSION_5,get_epoch,submit,
        api_v2.send_context_event,api_v2.register_action,api_v2.complete_action,
        api_v3.set_mouth_busy,api_v3.is_mouth_busy,
        api_v4.set_animation_busy,api_v4.is_animation_busy,
        api_v4.set_locked,api_v4.is_locked,
        [](const char* plugin_id, char* out_buffer, std::uint32_t out_capacity) noexcept -> std::uint32_t {
            if (!plugin_id || !out_buffer || out_capacity == 0) return 0u;
            const auto* end = static_cast<const char*>(std::memchr(plugin_id, 0, synth::PluginSettingsClient::kMaxPluginIdBytes + 1));
            if (!end) { out_buffer[0] = '\0'; return 0u; }
            try {
                const auto value = synth::PluginSync::get().plugin_version(
                    std::string_view{plugin_id, static_cast<std::size_t>(end - plugin_id)});
                if (value.empty() || value.size() >= out_capacity) { out_buffer[0] = '\0'; return 0u; }
                std::memcpy(out_buffer, value.data(), value.size());
                out_buffer[value.size()] = '\0';
                return static_cast<std::uint32_t>(value.size());
            } catch (...) {
                out_buffer[0] = '\0';
                return 0u;
            }
        },
        [](const char* plugin_id, const char* min_version) noexcept -> std::uint32_t {
            if (!plugin_id) return 0u;
            const auto* id_end = static_cast<const char*>(std::memchr(plugin_id, 0, synth::PluginSettingsClient::kMaxPluginIdBytes + 1));
            if (!id_end) return 0u;
            std::string_view min_sv;
            if (min_version) {
                const auto* min_end = static_cast<const char*>(std::memchr(min_version, 0, 65));
                if (!min_end) return 0u;
                min_sv = std::string_view{min_version, static_cast<std::size_t>(min_end - min_version)};
            }
            try {
                return synth::PluginSync::get().is_plugin_enabled(
                    std::string_view{plugin_id, static_cast<std::size_t>(id_end - plugin_id)}, min_sv) ? 1u : 0u;
            } catch (...) { return 0u; }
        },
        [](const char* plugin_id, const char* key, char* out_buffer, std::uint32_t out_capacity) noexcept -> std::uint32_t {
            if (!plugin_id || !key || !out_buffer || out_capacity == 0) return 0u;
            const auto* id_end = static_cast<const char*>(std::memchr(plugin_id, 0, synth::PluginSettingsClient::kMaxPluginIdBytes + 1));
            const auto* key_end = static_cast<const char*>(std::memchr(key, 0, synth::PluginSettingsClient::kMaxSettingKeyBytes + 1));
            if (!id_end || !key_end) { out_buffer[0] = '\0'; return 0u; }
            try {
                const auto value = synth::PluginSync::get().plugin_setting(
                    std::string_view{plugin_id, static_cast<std::size_t>(id_end - plugin_id)},
                    std::string_view{key, static_cast<std::size_t>(key_end - key)});
                if (value.empty() || value.size() >= out_capacity) { out_buffer[0] = '\0'; return 0u; }
                std::memcpy(out_buffer, value.data(), value.size());
                out_buffer[value.size()] = '\0';
                return static_cast<std::uint32_t>(value.size());
            } catch (...) {
                out_buffer[0] = '\0';
                return 0u;
            }
        },
        [](const char* plugin_id, const char* key, std::int32_t default_value) noexcept -> std::int32_t {
            if (!plugin_id || !key) return default_value;
            const auto* id_end = static_cast<const char*>(std::memchr(plugin_id, 0, synth::PluginSettingsClient::kMaxPluginIdBytes + 1));
            const auto* key_end = static_cast<const char*>(std::memchr(key, 0, synth::PluginSettingsClient::kMaxSettingKeyBytes + 1));
            if (!id_end || !key_end) return default_value;
            try {
                return synth::PluginSync::get().plugin_setting_int(
                    std::string_view{plugin_id, static_cast<std::size_t>(id_end - plugin_id)},
                    std::string_view{key, static_cast<std::size_t>(key_end - key)}, default_value);
            } catch (...) { return default_value; }
        },
        [](const char* plugin_id, const char* key, float default_value) noexcept -> float {
            if (!plugin_id || !key) return default_value;
            const auto* id_end = static_cast<const char*>(std::memchr(plugin_id, 0, synth::PluginSettingsClient::kMaxPluginIdBytes + 1));
            const auto* key_end = static_cast<const char*>(std::memchr(key, 0, synth::PluginSettingsClient::kMaxSettingKeyBytes + 1));
            if (!id_end || !key_end) return default_value;
            try {
                return synth::PluginSync::get().plugin_setting_float(
                    std::string_view{plugin_id, static_cast<std::size_t>(id_end - plugin_id)},
                    std::string_view{key, static_cast<std::size_t>(key_end - key)}, default_value);
            } catch (...) { return default_value; }
        },
        [](const char* plugin_id, const char* key, std::uint32_t default_value) noexcept -> std::uint32_t {
            if (!plugin_id || !key) return default_value != 0 ? 1u : 0u;
            const auto* id_end = static_cast<const char*>(std::memchr(plugin_id, 0, synth::PluginSettingsClient::kMaxPluginIdBytes + 1));
            const auto* key_end = static_cast<const char*>(std::memchr(key, 0, synth::PluginSettingsClient::kMaxSettingKeyBytes + 1));
            if (!id_end || !key_end) return default_value != 0 ? 1u : 0u;
            try {
                return synth::PluginSync::get().plugin_setting_bool(
                    std::string_view{plugin_id, static_cast<std::size_t>(id_end - plugin_id)},
                    std::string_view{key, static_cast<std::size_t>(key_end - key)}, default_value != 0) ? 1u : 0u;
            } catch (...) { return default_value != 0 ? 1u : 0u; }
        },
        [](const char* plugin_id, SynthPluginSettingsChangedCallbackV5 callback, void* context) noexcept -> std::uint32_t {
            std::string_view id_sv;
            if (plugin_id) {
                const auto* id_end = static_cast<const char*>(std::memchr(plugin_id, 0, synth::PluginSettingsClient::kMaxPluginIdBytes + 1));
                if (!id_end) return SYNTH_EXTERNAL_INVALID;
                id_sv = std::string_view{plugin_id, static_cast<std::size_t>(id_end - plugin_id)};
            }
            try { return synth::PluginSync::get().register_listener(id_sv, callback, context); }
            catch (...) { return SYNTH_EXTERNAL_BUSY; }
        },
        [](SynthPluginSettingsChangedCallbackV5 callback, void* context) noexcept -> std::uint32_t {
            try { return synth::PluginSync::get().unregister_listener(callback, context); }
            catch (...) { return SYNTH_EXTERNAL_INVALID; }
        }};
    if (version==SYNTH_EXTERNAL_API_VERSION_1) return &api;
    if (version==SYNTH_EXTERNAL_API_VERSION_2) return reinterpret_cast<const SynthExternalAPIV1*>(&api_v2);
    if (version==SYNTH_EXTERNAL_API_VERSION_3) return reinterpret_cast<const SynthExternalAPIV1*>(&api_v3);
    if (version==SYNTH_EXTERNAL_API_VERSION_4) return reinterpret_cast<const SynthExternalAPIV1*>(&api_v4);
    return version==SYNTH_EXTERNAL_API_VERSION_5 ? reinterpret_cast<const SynthExternalAPIV1*>(&api_v5) : nullptr;
}
