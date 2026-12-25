#pragma once

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
#include "core/DefaultIni.h"
#include "fallout/native_microphone.hpp"
#include "net/winhttp_transport.hpp"
#include "ui/prisma_settings.hpp"
#include "ui/settings_store.hpp"
#include "ui/hud_layout.hpp"

namespace synth::adapters {

// Include after the framework consumer header. Instantiate only on its render owner.
// With no registered framework the INI remains authoritative for all twelve keys.
class PrismaSettingsStore final {
public:
    explicit PrismaSettingsStore(bool registry_ready) : registry_ready_(registry_ready) {}

    [[nodiscard]] auto lock() const {
        return std::unique_lock<std::recursive_mutex>{ui::detail::settings_write_mutex};
    }

    [[nodiscard]] config::Config defaults() const {
        const auto defaults_path = ui::settings_override_path().parent_path() / "SYNTH.ini";
        std::error_code error;
        if (std::filesystem::is_regular_file(defaults_path, error) && !error) {
            try {
                return config::load(defaults_path);
            } catch (const std::exception&) {
            }
        }
        config::Config fallback;
        config::detail::merge_text(fallback, config::DefaultIni::text(), "built-in defaults");
        config::detail::validate(fallback);
        return fallback;
    }

    [[nodiscard]] config::Config load() const {
        const auto custom_path = ui::settings_override_path();
        const auto defaults_path = custom_path.parent_path() / "SYNTH.ini";
        std::error_code error;
        if (std::filesystem::is_regular_file(defaults_path, error) && !error) {
            try {
                return config::load(defaults_path, custom_path);
            } catch (const std::exception&) {
            }
        }
        config::Config fallback;
        config::detail::merge_text(fallback, config::DefaultIni::text(), "built-in defaults");
        if (std::filesystem::exists(custom_path, error) && !error) {
            config::detail::merge_text(fallback, config::detail::read_file(custom_path), custom_path.string());
        }
        config::detail::validate(fallback);
        return fallback;
    }

    [[nodiscard]] std::map<std::string, double> load_extended() const {
        return ui::read_extended_settings();
    }

    // The Status tab's Server Address, checked and written the same way as the title page's.
    [[nodiscard]] ui::AddressSave save_address(std::string_view typed) const {
        return ui::save_server_address(load().server, typed);
    }

    template<class Live>
    [[nodiscard]] ui::HudSave save_corner(config::HudCorners expected, ui::HudPanel panel,
                                          std::string_view value, Live valid) const {
        return ui::save_hud_corner(*this, expected, panel, value, valid,
            [](std::string_view key, std::string_view digit) {
                return ui::write_setting("Menu", key, digit);
            });
    }

    [[nodiscard]] std::vector<ui::PrismaSettings::Device> devices() const {
        std::vector<ui::PrismaSettings::Device> result;
        for (const auto& item : input::NativeMicrophone::devices())
            result.push_back({item.id, item.name});
        return result;
    }

    template<class Live>
    [[nodiscard]] ui::PrismaSettings::ServerReply server_call(std::string_view target,
                                                              std::string_view body,
                                                              Live valid) const {
        if (target != "/api/v1/settings/catalog") return {};
        try {
            const auto cfg = load();
            client::WinHttpTransport transport{cfg.server.base_url,
                                               std::min<std::uint32_t>(cfg.server.connect_timeout_ms, 2000U)};
            client::HttpRequest req;
            req.method = client::HttpMethod::post;
            req.target = std::string{target};
            req.content_type = "application/json; charset=utf-8";
            req.accept = "application/json";
            req.body = std::string{body};
            req.timeout_ms = 4000;
            req.maximum_response_bytes = 524288U;
            req.request_marker = "edit-api";
            req.send_server_origin = true;
            const auto res = transport.send(req, [&] { return !valid(); });
            if (!res.delivered()) return {};
            return {res.response.status >= 200 && res.response.status < 500,
                    res.response.status, res.response.body};
        } catch (...) {
            return {};
        }
    }

private:
    friend class ui::PrismaSettings;
    bool registry_ready_;
    inline static const ui::HotkeyBinding* unresolved_{};

    template<class Live>
    std::string commit_extended(const ui::ExtendedSetting& row, double value, Live valid,
                                std::map<std::string, double>& extCurrent) const {
        if (!valid()) return "unavailable";
        if (!ui::write_extended_setting(row, value)) return "writeFailed";
        extCurrent = load_extended();
        return {};
    }

    // Only the catalog validator can reach persistence. Registry state may differ from the INI.
    template<class Live>
    std::string commit(const ui::Setting& row, const std::string& text,
                       const ui::HotkeyBinding* binding, Live valid, config::Config& current) const {
        const auto write = [&]() -> std::string {
            if (!valid()) return "unavailable";
            return ui::write_setting(row.section, row.key, text) ? "" : "writeFailed";
        };
        const auto readback = [&](std::string error) {
            current = load();
            return error;
        };
        if (!binding) return readback(write());
#if defined(SYNTH_HAS_MENU_FRAMEWORK) && SYNTH_HAS_MENU_FRAMEWORK
        // Stores are per dispatch. Under settings_write_mutex, quarantine an uncertain
        // binding across reopenings until both authorities agree without our intervention.
        if (unresolved_) {
            const auto row_to_check = ui::find_setting("Hotkeys", unresolved_->key);
            if (!registry_ready_ || !F4SEMenuFramework::IsInstalled() || !row_to_check ||
                F4SEMenuFramework::Hotkeys::GetBinding(unresolved_->framework_id) !=
                    ui::current_value(current, *row_to_check)) return "unavailable";
            unresolved_ = nullptr;
        }
        if (!F4SEMenuFramework::IsInstalled()) return registry_ready_ ? "unavailable" : readback(write());
        if (!registry_ready_) return "unavailable";
        const auto id = binding->framework_id;
        const auto key = static_cast<unsigned int>(std::stoul(text));
        if (key && F4SEMenuFramework::Hotkeys::HasConflict(key, id)) return "conflict";
        const auto previous = F4SEMenuFramework::Hotkeys::GetBinding(id);
        const auto original = ui::current_value(current, row);
        if (!valid()) return "unavailable";

        // Arm before mutation so even an exception during readback leaves rebinds blocked.
        unresolved_ = binding;
        F4SEMenuFramework::Hotkeys::SetBinding(id, key);
        auto error = readback(F4SEMenuFramework::Hotkeys::GetBinding(id) == key
                                  ? write() : std::string{"unavailable"});
        const auto persisted = ui::current_value(current, row);
        const auto actual = F4SEMenuFramework::Hotkeys::GetBinding(id);
        if (persisted == original) {
            // Only undo our own tentative binding. Never repair the INI or a third-party binding.
            if (actual == key && actual != previous)
                F4SEMenuFramework::Hotkeys::SetBinding(id, previous);
            if (F4SEMenuFramework::Hotkeys::GetBinding(id) != previous) return "unconfirmed";
        } else if (persisted != key || actual != key) {
            return "unconfirmed";
        }
        unresolved_ = nullptr;
        return error;
#else
        return registry_ready_ ? "unavailable" : readback(write());
#endif
    }
};

}  // namespace synth::adapters
#endif
