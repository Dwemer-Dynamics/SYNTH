#pragma once
#include "integration/external_requests.hpp"
#include "features/plugins/ModEvents.h"
#include "features/plugins/PluginActions.h"

namespace synth::integration {
inline ExternalRequests external_requests;
}

// Stable C export; callable by native mods only while this module remains loaded. Version 1 keeps its original table;
// version 2 extends it with mod context events and plugin actions.
extern "C" __declspec(dllexport) const SynthExternalAPIV1* SYNTH_GetExternalAPI(std::uint32_t version) noexcept {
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
    if (version==SYNTH_EXTERNAL_API_VERSION_1) return &api;
    return version==SYNTH_EXTERNAL_API_VERSION_2 ? reinterpret_cast<const SynthExternalAPIV1*>(&api_v2) : nullptr;
}
