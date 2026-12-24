#pragma once
#include "integration/external_requests.hpp"
#include "features/plugins/ModEvents.h"
#include "features/plugins/PluginActions.h"
#include "client/actor_locks.hpp"
#include "client/mouth_busy.hpp"

namespace synth::integration {
inline ExternalRequests external_requests;
}

// Stable C export; callable by native mods only while this module remains loaded. Version 1 keeps its original table;
// version 2 extends it with mod context events and plugin actions; version 3 adds mouth busy marks; version 4 adds
// animation-busy and speech-lock controls for third-party mod scenes.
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
    if (version==SYNTH_EXTERNAL_API_VERSION_1) return &api;
    if (version==SYNTH_EXTERNAL_API_VERSION_2) return reinterpret_cast<const SynthExternalAPIV1*>(&api_v2);
    if (version==SYNTH_EXTERNAL_API_VERSION_3) return reinterpret_cast<const SynthExternalAPIV1*>(&api_v3);
    return version==SYNTH_EXTERNAL_API_VERSION_4 ? reinterpret_cast<const SynthExternalAPIV1*>(&api_v4) : nullptr;
}
