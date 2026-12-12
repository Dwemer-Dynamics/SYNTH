// Sample only: not part of any SYNTH build target. Copy into your own F4SE plugin.
// It asks SYNTH, through its exported native API, to make one loaded NPC speak.
#include <Windows.h>

#include <cstdint>
#include <cstring>

#include "synth_external_api.h"

namespace {

const SynthExternalAPIV1* FindSynth() {
    // Use the DLL the game already loaded. Never LoadLibrary SYNTH yourself.
    HMODULE module = GetModuleHandleW(L"SYNTH.dll");
    if (!module) {
        module = GetModuleHandleW(L"SYNTHVR.dll");
    }
    if (!module) {
        return nullptr;
    }
    auto getApi = reinterpret_cast<SynthGetExternalAPIFn>(GetProcAddress(module, "SYNTH_GetExternalAPI"));
    if (!getApi) {
        return nullptr;
    }
    const auto* api = getApi(SYNTH_EXTERNAL_API_VERSION_1);
    if (!api || api->size != sizeof(SynthExternalAPIV1)) {
        return nullptr;
    }
    return api;
}

// Returns the SYNTH admission status, or SYNTH_EXTERNAL_UNAVAILABLE when SYNTH is absent.
uint32_t Submit(uint32_t kind, uint32_t actorFormId, const char* text) {
    const auto* api = FindSynth();
    if (!api) {
        return SYNTH_EXTERNAL_UNAVAILABLE;
    }
    SynthExternalRequestV1 request{};
    request.size = sizeof(request);
    request.kind = kind;
    request.actor_form_id = actorFormId;  // the live NPC's full FormID, never the player
    if (text) {
        const std::size_t length = std::strlen(text);
        if (length >= sizeof(request.text)) {
            return SYNTH_EXTERNAL_INVALID;  // at most 1000 bytes of UTF-8
        }
        std::memcpy(request.text, text, length);
    }
    // Read the epoch right before submitting. Zero means SYNTH is not accepting requests.
    request.epoch = api->get_epoch();
    if (request.epoch == 0) {
        return SYNTH_EXTERNAL_UNAVAILABLE;
    }
    return api->submit(&request);
}

}  // namespace

// One in-character comment from the actor. No text.
uint32_t SampleRequestComment(uint32_t actorFormId) {
    return Submit(SYNTH_EXTERNAL_COMMENT, actorFormId, nullptr);
}

// The actor speaks this exact line through its TTS voice, with no model turn.
uint32_t SampleRequestSpeakExact(uint32_t actorFormId, const char* line) {
    if (!line || !*line) {
        return SYNTH_EXTERNAL_INVALID;
    }
    return Submit(SYNTH_EXTERNAL_SPEAK_EXACT, actorFormId, line);
}
