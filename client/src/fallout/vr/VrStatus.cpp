// Gather the VR Status rows from the game's loaded runtimes. Nothing here starts OpenVR or FRIK.
#include "fallout/vr/VrStatus.h"

#include "fallout/vr/VrFrik.h"
#include "fallout/vr/VrHaptics.h"
#include "fallout/vr/VrOpenVr.h"
#include "fallout/vr/VrSubtitles.h"

#include <filesystem>
#include <system_error>

namespace synth::adapters {

std::vector<std::string> vr_status_lines(const config::Config& argConfig, const VrStatus& argStatus) {
    std::error_code error;
    // CommonLibF4VR's REL::IDDB file for 1.2.72; SYNTHVR could not have loaded without it.
    const bool addresses = std::filesystem::exists("Data/F4SE/Plugins/version-1-2-72-0.csv", error);
    const auto generation = openvr::token();
    const bool running = openvr::borrow<openvr::System019>("FnTable:IVRSystem_019", generation) != nullptr;
    std::string first = "SYNTHVR status: " + argStatus.versions + ", VR Address Library " +
        (addresses ? "found" : "missing") + ", OpenVR " + (running ? "running" : "unavailable");

    std::string frik = !argConfig.vr_frik.enabled ? "FRIK off" : !vrFrik.present() ? "FRIK not found" :
        "FRIK " + (vrFrik.modVersion().empty() ? std::string{"found"} : vrFrik.modVersion()) +
        " (API " + std::to_string(vrFrik.version()) + ")";
    constexpr const char* WRIST[]{"Off", "Glance", "Always"};
    const auto& haptics = argConfig.vr_haptics;
    const bool pulse = haptics.enabled && haptics.strength && running;
    if (pulse) VrHaptics::play(VrHaptics::Cue::start, haptics);
    std::string second = "Controllers: " + (argStatus.controllers.empty() ? std::string{"not read yet"} : argStatus.controllers) +
        " | " + frik + " | Wrist " + WRIST[static_cast<int>(argConfig.vr_wrist.mode)] + " | Haptics " +
        (!haptics.enabled || !haptics.strength ? std::string{"off"} : std::to_string(haptics.strength) + "%" +
            (pulse ? ", test pulse sent" : ""));

    std::string third = std::string{"Server "} + (argStatus.server_online ? "online" : "offline") + ", settings " +
        (argStatus.settings_confirmed ? "confirmed" : "not confirmed") + " | Last error: " +
        (argStatus.last_error.empty() ? "none" : argStatus.last_error);

    // No speaker form, so a directional preview shows the name but never an arrow.
    presentation::DialogueCaption preview;
    preview.speaker = "SYNTH";
    preview.text = "This is how NPC lines appear in your headset.";
    return {std::move(first), std::move(second), std::move(third), "Subtitle preview: " + vr_subtitle(argConfig.vr_subtitles, preview)};
}

}  // namespace synth::adapters
