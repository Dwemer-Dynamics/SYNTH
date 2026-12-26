#pragma once

// Persistence bridge for the in-game settings surface.
//
// SYNTH keeps exactly one authoritative persisted settings source: the shipped
// `Data/F4SE/Plugins/SYNTH.ini` defaults plus the user override
// `Data/F4SE/Plugins/SYNTH_custom.ini`. Every in-game edit is a single keyed
// write into that override, after which the plugin's existing revision watcher
// reloads the whole chain and rebuilds the session. Nothing in the UI holds
// settings state of its own; hand edits and external tooling use the same file.

#include "ui/settings_catalog.hpp"

#include <cmath>
#include <filesystem>
#include <map>
#include <mutex>
#include <string>
#include <string_view>

#include <windows.h>

namespace synth::ui {

// The user override is the only file the in-game surface writes for core::Config.
// The shipped defaults file stays read-only so a package reinstall never loses user edits.
[[nodiscard]] inline std::filesystem::path settings_override_path() {
    return std::filesystem::current_path() / "Data/F4SE/Plugins/SYNTH_custom.ini";
}

// Companion INI for extended Fallout 4 MCM settings (granular actor activation categories,
// seat parameters, perception toggle, extended hotkeys) kept separate from SYNTH_custom.ini
// so core/config.hpp's strict key parser stays cleanly isolated.
[[nodiscard]] inline std::filesystem::path extended_settings_path() {
    return std::filesystem::current_path() / "Data/F4SE/Plugins/SYNTH_mcm.ini";
}

namespace detail {

// Serialises writes from the render thread (settings pages) against writes from
// the game thread (re-arming the Tools control).
// Prisma holds this across comparison, write_setting and readback on the same thread.
inline std::recursive_mutex settings_write_mutex;

[[nodiscard]] inline std::wstring widen(std::string_view value) {
    if (value.empty()) return {};
    const auto length = ::MultiByteToWideChar(CP_UTF8, 0, value.data(),
                                              static_cast<int>(value.size()), nullptr, 0);
    if (length <= 0) return {};
    std::wstring result(static_cast<std::size_t>(length), L'\0');
    ::MultiByteToWideChar(CP_UTF8, 0, value.data(), static_cast<int>(value.size()), result.data(),
                          length);
    return result;
}

}  // namespace detail

// Writes one key into the user override. Returns false when the file could not
// be updated so the caller can surface a notification instead of silently
// dropping the edit.
[[nodiscard]] inline bool write_setting(std::string_view section, std::string_view key,
                                        std::string_view value) {
    const auto path = settings_override_path();
    const auto wide_section = detail::widen(section);
    const auto wide_key = detail::widen(key);
    const auto wide_value = detail::widen(value);
    // An empty endpoint explicitly selects Windows Default. Never treat failed UTF-8 conversion as a reset.
    if (wide_section.empty() || wide_key.empty() ||
        (wide_value.empty() && !(value.empty() && section == "OpenMic" && key == "MicrophoneDevice"))) return false;

    std::scoped_lock lock{detail::settings_write_mutex};
    std::error_code error;
    std::filesystem::create_directories(path.parent_path(), error);
    if (!::WritePrivateProfileStringW(wide_section.c_str(), wide_key.c_str(), wide_value.c_str(),
                                      path.c_str())) {
        return false;
    }
    // Windows buffers profile writes; flush so the revision watcher observes the
    // change on the very next pump instead of an arbitrary number of frames later.
    ::WritePrivateProfileStringW(nullptr, nullptr, nullptr, path.c_str());
    return true;
}

[[nodiscard]] inline bool write_setting(const Setting& setting, double value) {
    return write_setting(setting.section, setting.key, format_value(setting, value));
}

// Saves a typed Server Address as Server.BaseUrl in SYNTH_custom.ini, checked against the rest of `server` first.
// Shared by the title page (V221) and the Settings Status tab. Returns the line shown under the field; saved
// is true only after the write. The settings watcher reloads the file and SYNTH reconnects.
struct AddressSave { bool saved{}; const char* notice{}; };
[[nodiscard]] inline AddressSave save_server_address(const config::ServerConfig& server, std::string_view typed) {
    auto candidate = config::Config{};
    candidate.server = server;
    candidate.server.base_url = config::detail::trim(typed);
    if (candidate.server.base_url.empty()) return {false, "Enter the server address."};
    if (candidate.server.base_url.size() > 512) return {false, "Enter a shorter address."};
    try {
        config::detail::validate(candidate);
    } catch (const config::ConfigError&) {
        try {
            const auto url = config::detail::parse_url(candidate.server.base_url);
            if (!config::detail::is_loopback_host(url.host)) {
                if (config::detail::is_lan_host(url.host)) {
                    return {false, "A LAN server needs AllowRemote=true under [Server] in SYNTH_custom.ini."};
                }
                return {false, "A remote server needs an https:// address and AllowRemote=true under [Server] in SYNTH_custom.ini."};
            }
        } catch (const config::ConfigError&) {}
        return {false, "Enter a full address, like http://127.0.0.1:8110/synth/."};
    }
    std::scoped_lock lock{detail::settings_write_mutex};
    if (!write_setting("Server", "BaseUrl", candidate.server.base_url))
        return {false, "SYNTH could not write BaseUrl to SYNTH_custom.ini."};
    return {true, "Server address saved."};
}

// Reads all extended MCM settings from Data/F4SE/Plugins/SYNTH_mcm.ini, falling back to
// declared defaults when missing or out of range.
[[nodiscard]] inline std::map<std::string, double> read_extended_settings() {
    std::map<std::string, double> values;
    const auto path = extended_settings_path();
    std::scoped_lock lock{detail::settings_write_mutex};
    std::error_code error;
    const bool exists = std::filesystem::is_regular_file(path, error) && !error;
    for (const auto& setting : extended_settings) {
        const auto full_key = std::string{setting.section} + "." + std::string{setting.key};
        double resolved = setting.default_value;
        if (exists) {
            const auto wide_section = detail::widen(setting.section);
            const auto wide_key = detail::widen(setting.key);
            wchar_t buffer[128]{};
            const auto count = ::GetPrivateProfileStringW(
                wide_section.c_str(), wide_key.c_str(), L"", buffer,
                static_cast<DWORD>(std::size(buffer)), path.c_str());
            if (count > 0) {
                std::string raw;
                raw.reserve(count);
                for (DWORD i = 0; i < count; ++i) {
                    if (buffer[i] >= 0x20 && buffer[i] <= 0x7E) raw.push_back(static_cast<char>(buffer[i]));
                }
                const auto trimmed = config::detail::lower(config::detail::trim(raw));
                if (setting.kind == SettingKind::toggle) {
                    if (trimmed == "true" || trimmed == "1") resolved = 1.0;
                    else if (trimmed == "false" || trimmed == "0") resolved = 0.0;
                } else {
                    try {
                        std::size_t consumed{};
                        const double parsed = std::stod(trimmed, &consumed);
                        if (consumed == trimmed.size() && std::isfinite(parsed) &&
                            parsed >= setting.minimum && parsed <= setting.maximum) {
                            resolved = parsed;
                        }
                    } catch (...) {
                    }
                }
            }
        }
        values.emplace(full_key, resolved);
    }
    return values;
}

[[nodiscard]] inline bool write_extended_setting(std::string_view section, std::string_view key,
                                                 std::string_view value) {
    const auto path = extended_settings_path();
    const auto wide_section = detail::widen(section);
    const auto wide_key = detail::widen(key);
    const auto wide_value = detail::widen(value);
    if (wide_section.empty() || wide_key.empty() || wide_value.empty()) return false;

    std::scoped_lock lock{detail::settings_write_mutex};
    std::error_code error;
    std::filesystem::create_directories(path.parent_path(), error);
    if (!::WritePrivateProfileStringW(wide_section.c_str(), wide_key.c_str(), wide_value.c_str(),
                                      path.c_str())) {
        return false;
    }
    ::WritePrivateProfileStringW(nullptr, nullptr, nullptr, path.c_str());
    return true;
}

[[nodiscard]] inline bool write_extended_setting(const ExtendedSetting& setting, double value) {
    return write_extended_setting(setting.section, setting.key, format_extended_value(setting, value));
}

}  // namespace synth::ui
