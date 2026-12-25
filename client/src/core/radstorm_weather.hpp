#pragma once

#include <cstddef>
#include <cstdint>
#include <string_view>

namespace synth::core {

// The radstorm weathers (WTHR) of Fallout 4 and its DLC, by defining plugin and plugin-local FormID. WTHR records carry no
// radstorm flag or keyword (their DATA classification byte matches other weathers), so the list is explicit. Read from the
// installed masters: Fallout4.esm 1.11.240 ships three, DLCCoast.esm two, DLCworkshop02.esm one. A mod that overrides one of
// these records keeps its FormID and still counts; a new mod weather does not.
// Left out on purpose: VRWorkshopShared_CommonwealthGSRadstormNoHazard (Fallout4.esm 0x24A3C0, a radiation-free copy for
// the Vault-Tec workshop simulation) and the Far Harbor rad fog and mist weathers (DLC03_RadFogWeather and friends).
struct RadstormWeather final {
    std::string_view plugin;
    std::uint32_t local_form_id;
    std::string_view editor_id;
};

inline constexpr RadstormWeather radstorm_weathers[]{
    {"Fallout4.esm", 0x1C3D5E, "CommonwealthGSRadstorm"},
    {"Fallout4.esm", 0x2392A3, "CommonwealthGSRadstormBackup"},
    {"Fallout4.esm", 0x222394, "CommonwealthGSRadstormOld"},
    {"DLCCoast.esm", 0x0074C6, "DLC03_RadStorm"},
    {"DLCCoast.esm", 0x0247B6, "DLC03AtomM01_RadStorm"},
    {"DLCworkshop02.esm", 0x000A4F, "DLC05CommonwealthGSRadstormFastTransition"},
};

// Whether the weather defined by `plugin` with this plugin-local FormID is a radstorm. Plugin names compare ignoring case.
[[nodiscard]] constexpr bool radstorm_weather(std::string_view plugin, std::uint32_t local_form_id) noexcept {
    const auto same = [](std::string_view a, std::string_view b) {
        if (a.size() != b.size()) return false;
        for (std::size_t i = 0; i < a.size(); ++i) {
            const auto lower = [](char c) { return c >= 'A' && c <= 'Z' ? static_cast<char>(c - 'A' + 'a') : c; };
            if (lower(a[i]) != lower(b[i])) return false;
        }
        return true;
    };
    for (const auto& weather : radstorm_weathers)
        if (weather.local_form_id == local_form_id && same(weather.plugin, plugin)) return true;
    return false;
}

}  // namespace synth::core
