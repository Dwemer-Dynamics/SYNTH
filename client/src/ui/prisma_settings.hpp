#pragma once

#include "fallout/adapter_descriptor.hpp"
#include "protocol/json.hpp"
#include "ui/settings_catalog.hpp"

#include <algorithm>
#include <cmath>
#include <optional>
#include <vector>

namespace synth::ui {

// One render-owner instance per focused document. A dead opening cannot be revived.
class PrismaSettings final {
    using Value = json::Value;
    using Kind = SettingKind;

public:
    static constexpr auto listener = "synthMcmCommand";
    static constexpr auto receiver = "synthMcmReceive";
    static constexpr std::size_t maximum_command = 4096;

    struct Device { std::string id, name; };
    struct PageToken {
        std::uint64_t opening, generation;
        bool operator==(const PageToken&) const = default;
    };

    explicit PrismaSettings(PageToken page, std::optional<bool> ready = std::nullopt)
        : page_(page), ready_(ready) {}
    PrismaSettings(const PrismaSettings&) = delete;
    PrismaSettings& operator=(const PrismaSettings&) = delete;

    void retire() noexcept { active_ = false; }
    [[nodiscard]] bool active() const noexcept { return active_; }

    // Empty input is permitted once for native initial delivery. The host drops empty JS events.
    // live() returns the current focused document, or nullopt on loss/cancellation.
    template<class Store, class Live>
    [[nodiscard]] std::string dispatch(std::string_view raw, Store& store, Live live,
                                       std::optional<bool> argReady) noexcept {
        try {
            const auto valid = [&] {
                if (!active_ || live() != page_) retire();
                return active_;
            };
            if (!valid()) return {};
            Value message;
            std::uint64_t request{};
            std::string op;
            if (!raw.empty()) {
                if (!revision_) return {};
                try {
                    message = json::parse(raw, {maximum_command, 2, 512, 1, 8});
                } catch (const json::Error&) { return {}; }
                const auto number = message.find("request");
                const auto schema = message.find("schema");
                const auto operation = message.find("op");
                if (!schema || *schema != Value{std::uint64_t{1}} ||
                    !matches(message, "opening", page_.opening) ||
                    !matches(message, "generation", page_.generation) ||
                    !number || !std::holds_alternative<std::uint64_t>(number->storage()) ||
                    !operation || !operation->is_string() || !message.find("revision")) return {};
                request = number->as_uint64();
                if (request <= last_ || request > 2147483647) return {};
                last_ = request;
                op = operation->as_string();
                if (op == "close" && message.as_object().size() == 6) {
                    retire();
                    return {};
                }
            } else if (revision_) return {};

            auto devices = store.devices();
            std::erase_if(devices, [](const Device& d) {
                return d.id.empty() || d.id.size() > 256 || d.name.size() > 512 ||
                    std::ranges::any_of(d.id, [](unsigned char c) {
                        return c < 32 || c > 126 || c == '"' || c == ';';
                    });
            });
            if (devices.size() > 32) devices.resize(32);
            devices.insert(devices.begin(), Device{"", "Windows Default"});

            // Serialize the comparison, single keyed update and readback with native writers.
            [[maybe_unused]] auto guard = store.lock();
            auto current = store.load();
            std::string code;
            Value::Object defaultConflict;
            std::optional<std::string> addressNotice;
            if (request) {
                if (!matches(message, "revision", revision_) || current != acknowledged_) {
                    code = "stale";
                } else if (op == "read" && message.as_object().size() == 6) {
                    ready_ = argReady;
                    refreshed_ = true;
                } else if (op == "address" && message.as_object().size() == 7) {
                    // The Status tab's Server Address card: the title page's check and write, then a readback.
                    const auto typed = message.find("value");
                    if (!typed || !typed->is_string()) {
                        code = "invalid";
                    } else {
                        const auto saved = store.save_address(typed->as_string());
                        addressNotice = saved.notice;
                        if (!saved.saved) code = "address";
                        current = store.load();
                    }
                } else {
                    code = edit(message, op, devices, current, store, valid, defaultConflict);
                }
            }
            if (!valid()) return {};
            acknowledged_ = current;
            Value::Object values;
            for (const auto& page : pages) {
                for (const auto& row : page.settings) {
                    if (!row.interactive()) continue;
                    values.emplace_back(std::string{row.section} + "." + std::string{row.key}, value(current, row));
                }
            }
            Value::Array choices;
            for (auto& device : devices)
                choices.emplace_back(Value::Object{{"id", device.id}, {"name", device.name}});
            // Show the plain mod version ("1.0.0"), matching the menu footer and startup header,
            // keeping build_info commit metadata internal rather than displaying a commit hash in Settings.
            const auto build =
                std::to_string(adapters::synth_plugin_version.major) + "." +
                std::to_string(adapters::synth_plugin_version.minor) + "." +
                std::to_string(adapters::synth_plugin_version.patch);
            Value::Object status{
                {"asOf", refreshed_ ? "refresh" : "opening"}, {"build", build},
                {"session", !ready_ ? "unknown" : *ready_ ? "ready" : "not_ready"},
                {"server", current.server.base_url.size() <= 512 ? current.server.base_url : std::string{}}};
            Value::Object reply{
                {"schema", 1}, {"opening", std::to_string(page_.opening)},
                {"generation", std::to_string(page_.generation)}, {"request", request},
                {"revision", std::to_string(++revision_)}, {"outcome", code.empty() ? "ok" : "error"},
                {"code", code}, {"status", std::move(status)},
                {"values", std::move(values)}, {"devices", std::move(choices)}};
            if (!defaultConflict.empty()) reply.emplace_back("defaultConflict", std::move(defaultConflict));
            if (addressNotice) reply.emplace_back("addressNotice", std::move(*addressNotice));
            return json::write(std::move(reply),
                {65536, 5, 1024, 33, 128});
        } catch (...) {
            // Never acknowledge an unreadable store or send exception text to the view.
            retire();
            return {};
        }
    }

private:
    static bool matches(const Value& message, const char* name, std::uint64_t expected) {
        const auto field = message.find(name);
        return field && field->is_string() && field->as_string() == std::to_string(expected);
    }

    static Value value(const config::Config& config, const Setting& row) {
        if (row.kind == Kind::microphone) return config.audio.microphone_device;
        const auto number = current_value(config, row);
        if (row.kind == Kind::toggle || row.kind == Kind::action) return number != 0;
        return number;
    }

    template<class Store, class Live>
    static std::string edit(const Value& message, const std::string& op, const std::vector<Device>& devices,
                            config::Config& current, Store& store, Live valid, Value::Object& argDefaultConflict) {
        const auto name = message.find("setting");
        const auto input = message.find("value");
        if (!name || !name->is_string() || message.as_object().size() != (op == "set" ? 8 : 7) ||
            (op == "set") != (input != nullptr)) return "invalid";
        const std::string_view id = name->as_string();
        const auto dot = id.find('.');
        if (dot == id.npos) return "invalid";
        const auto row = find_setting(id.substr(0, dot), id.substr(dot + 1));
        if (!row) return "invalid";
        const auto kind = row->kind;
        Value desired;
        if (kind == Kind::action) {
            if (op != "run") return "invalid";
            if (current_value(current, *row)) return "unavailable";
            desired = true;
        } else if (op == "default") {
            desired = value(store.defaults(), *row);
        } else if (op != "set") {
            return "invalid";
        } else if (kind == Kind::microphone) {
            if (!input->is_string() ||
                std::ranges::find(devices, input->as_string(), &Device::id) == devices.end()) return "invalid";
            desired = *input;
        } else if (kind == Kind::toggle) {
            if (!input->is_bool()) return "invalid";
            desired = *input;
        } else {
            if (!input->is_number()) return "invalid";
            const auto number = input->as_double();
            if (number < row->minimum || number > row->maximum) return "invalid";
            const auto steps = (number - row->minimum) / row->step;
            if (kind == Kind::decimal ? std::abs(steps - std::round(steps)) > 1e-9
                                     : steps != std::round(steps)) return "invalid";
            // Remove floating point noise from a slider's 0.1 increments.
            desired = kind == Kind::decimal ? std::round(number * 10) / 10 : number;
        }
        if (desired == value(current, *row)) return {};
        const HotkeyBinding* binding{};
        if (kind == Kind::keybind) {
            const HotkeyBinding* owner{};
            for (const auto& item : hotkey_bindings) {
                if (item.key == row->key) binding = &item;
                else if (desired.as_double() != 0) {
                    const auto other = find_setting("Hotkeys", item.key);
                    if (!other) return "unavailable";
                    if (current_value(current, *other) == desired.as_double()) {
                        // Only a unique local owner can guide a Default retry.
                        if (op != "default" || owner) return "conflict";
                        owner = &item;
                    }
                }
            }
            if (!binding) return "unavailable";
            if (owner) {
                argDefaultConflict = {{"owner", "Hotkeys." + std::string{owner->key}}, {"scan", desired}};
                return "conflict";
            }
        }
        // Preserve shipped decimal precision on reset, including off-grid defaults.
        const auto text = kind == Kind::decimal ? json::write(desired) :
            desired.is_string() ? desired.as_string() :
            format_value(*row, desired.is_bool() ? double(desired.as_bool()) : desired.as_double());
        auto expected = current;
        config::detail::apply(expected, row->section, row->key, text);
        if (value(expected, *row) != desired) return "invalid";
        if (!valid()) return "unavailable";
        const auto error = store.commit(*row, text, binding, valid, current);
        if (!error.empty()) return error;
        return current == expected ? "" : "unconfirmed";
    }

    const PageToken page_;
    std::optional<bool> ready_;
    bool refreshed_{};
    bool active_{true};
    std::uint64_t last_{}, revision_{};
    config::Config acknowledged_;
};

}  // namespace synth::ui
