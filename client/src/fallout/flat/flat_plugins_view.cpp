#include "fallout/flat/flat_plugins_view.hpp"

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
#include "fallout/flat/flat_menu.hpp"
#include "fallout/flat/flat_server_page.hpp"
#include "features/plugins/PluginSettingsClient.h"
#include "net/winhttp_transport.hpp"
#include "protocol/json.hpp"
#include "ui/server_page_url.hpp"
#include "ui/theme_colour.hpp"
#include <PrismaUI_F4_Modern_API.h>
#include <REX/REX/LOG.h>

#include <algorithm>
#include <atomic>
#include <charconv>
#include <chrono>
#include <condition_variable>
#include <cstring>
#include <deque>
#include <functional>
#include <map>
#include <memory>
#include <mutex>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <thread>
#include <utility>
#include <vector>

namespace synth::adapters::flat_plugins_view {
namespace {

namespace api = PRISMA_UI_FLAT_API;
using Clock = std::chrono::steady_clock;

constexpr std::string_view kPageVersion = "1";
constexpr auto kSettleTimeout = std::chrono::seconds{2};
constexpr auto kLoadTimeout = std::chrono::seconds{5};
constexpr std::size_t kMaxCommandBytes = 64U * 1024U;
constexpr std::size_t kMaxPlugins = 128;
constexpr std::size_t kMaxSections = 32;
constexpr std::size_t kMaxSettings = 128;
constexpr std::size_t kMaxOptions = 200;
constexpr std::size_t kMaxConnectors = 256;
constexpr std::size_t kMaxTextBytes = 8192;
constexpr std::size_t kMaxSecretBytes = 4096;

const std::set<std::string, std::less<>> kSettingTypes{
    "string", "text", "integer", "number", "boolean", "enum", "secret",
    "llm_connector", "decision_connector", "tts_connector", "stt_connector", "vision_connector"
};
const std::set<std::string, std::less<>> kConnectorKinds{
    "llm", "decision", "tts", "stt", "vision"
};

api::ViewAPI views{};
api::InteropAPI interop{};
api::CoreAPI provider{};
api::ControllerAPI controller{};
HMODULE module{};

struct LegacyPrismaV1 {
    virtual PrismaView CreateView(const char* htmlPath, api::OnDomReadyCallback onDomReadyCallback) noexcept = 0;
};
LegacyPrismaV1* legacy_v1{};

// Calling IVPrismaUI1::CreateView directly from SYNTH.dll ensures PrismaUI_F4's caller-module
// attribution records owner='SYNTH.dll' (instead of 'PrismaUI_F4.dll' via the ViewAPI thunk) so
// SYNTH appears in the ESC Prisma Dock with Interface/SYNTH/dockimage.png and dock.json.
PrismaView create_owned_view(const char* path, api::OnDomReadyCallback cb, api::ViewRole role) noexcept {
    PrismaView created = legacy_v1 ? legacy_v1->CreateView(path, cb) : views.CreateView(path, cb);
    if (created && controller.SetViewRole) controller.SetViewRole(created, role);
    return created;
}

bool available() noexcept {
    static const bool discovered = [] {
        module = GetModuleHandleW(L"PrismaUI_F4.dll");
        if (!module) return false;
        if (const auto req = reinterpret_cast<void* (*)(std::uint8_t)>(GetProcAddress(module, "RequestPluginAPI"))) {
            legacy_v1 = static_cast<LegacyPrismaV1*>(req(0));
        }
        (void)api::Discover<api::ApiFeature::Controller>(api::ControllerApiVersion, controller);
        return api::Discover<api::ApiFeature::Core>(api::CoreApiVersion, provider) &&
            provider.HasAnyActiveFocus &&
            api::Discover<api::ApiFeature::View>(api::ViewApiVersion, views) &&
            api::Discover<api::ApiFeature::Interop>(api::InteropApiVersion, interop) &&
            views.CreateView && views.IsValid && views.GetViewHealth && views.Show && views.Hide &&
            views.Focus && views.HasFocus && views.Unfocus && views.Destroy &&
            interop.Invoke && interop.RegisterJSListener && interop.InteropCall;
    }();
    return discovered && module == GetModuleHandleW(L"PrismaUI_F4.dll") &&
        api::GetRuntimeState() == api::RuntimeState::Ready;
}

bool foreground() noexcept {
    DWORD process{};
    return GetWindowThreadProcessId(GetForegroundWindow(), &process) && process == GetCurrentProcessId();
}

// Truncates UTF-8 text cleanly at a codepoint boundary to at most limit bytes.
std::string limit_utf8(std::string_view text, std::size_t limit) {
    if (text.size() <= limit) return std::string{text};
    std::size_t end = limit;
    while (end > 0 && (static_cast<unsigned char>(text[end]) & 0xC0U) == 0x80U) --end;
    return std::string{text.substr(0, end)};
}

std::string text_of(const json::Value& object, std::string_view key, std::size_t limit, std::string fallback = {}) {
    const auto* value = object.find(key);
    if (!value || !value->is_string()) return fallback;
    return limit_utf8(value->as_string(), limit);
}

bool bool_of(const json::Value& object, std::string_view key, bool fallback = false) {
    const auto* value = object.find(key);
    return (value && value->is_bool()) ? value->as_bool() : fallback;
}

std::optional<std::uint64_t> parse_u64(std::string_view text) noexcept {
    if (text.empty() || text.size() > 20) return std::nullopt;
    if (text.size() > 1 && text.front() == '0') return std::nullopt;
    std::uint64_t value{};
    const auto res = std::from_chars(text.data(), text.data() + text.size(), value);
    if (res.ec != std::errc{} || res.ptr != text.data() + text.size()) return std::nullopt;
    return value;
}

std::uint64_t receipt_of(const json::Value& command, std::string_view key) noexcept {
    const auto* value = command.find(key);
    if (!value || !value->is_string()) return 0;
    return parse_u64(value->as_string()).value_or(0);
}

json::Value scalar_of(const json::Value& value) {
    if (value.is_bool() || value.is_number()) return value;
    if (value.is_string() && value.as_string().size() <= kMaxTextBytes) return value;
    return nullptr;
}

bool is_json_integer(const json::Value& value) noexcept {
    return std::holds_alternative<std::int64_t>(value.storage()) ||
           std::holds_alternative<std::uint64_t>(value.storage());
}

bool is_non_negative_integer(const json::Value& value) noexcept {
    if (const auto* s = std::get_if<std::int64_t>(&value.storage())) return *s >= 0;
    return std::holds_alternative<std::uint64_t>(value.storage());
}

bool fits_type(std::string_view type, const json::Value& value) noexcept {
    if (value.is_null()) return true;
    if (type == "boolean") return value.is_bool();
    if (type == "integer") return is_json_integer(value);
    if (type == "number") return value.is_number();
    if (type.ends_with("_connector")) return is_non_negative_integer(value);
    if (!value.is_string()) return false;
    const auto& text = value.as_string();
    return type == "secret"
               ? (!text.empty() && text.size() <= kMaxSecretBytes)
               : text.size() <= kMaxTextBytes;
}

bool same_json_number_or_value(const json::Value& left, const json::Value& right) noexcept {
    if (left == right) return true;
    if (left.is_number() && right.is_number()) {
        return left.as_double() == right.as_double();
    }
    return false;
}

const json::Value* find_setting(const json::Value& form, std::string_view key) noexcept {
    const auto* sections = form.find("sections");
    if (!sections || !sections->is_array()) return nullptr;
    for (const auto& section : sections->as_array()) {
        const auto* settings = section.find("settings");
        if (!settings || !settings->is_array()) continue;
        for (const auto& setting : settings->as_array()) {
            const auto* k = setting.find("key");
            if (k && k->is_string() && k->as_string() == key) return &setting;
        }
    }
    return nullptr;
}

std::optional<json::Value> build_page_form(
    const json::Value& body, const std::string& plugin_id, const std::string& base_url) {
    if (!body.is_object()) return std::nullopt;
    const auto* plugin = body.find("plugin");
    const auto* sections_val = body.find("sections");
    if (!plugin || !plugin->is_object() || !sections_val || !sections_val->is_array()) return std::nullopt;
    if (text_of(*plugin, "id", 65) != plugin_id) return std::nullopt;
    if (sections_val->as_array().size() > kMaxSections) return std::nullopt;

    json::Value::Array sections;
    std::size_t total_settings = 0;
    for (const auto& section : sections_val->as_array()) {
        if (!section.is_object()) return std::nullopt;
        const auto* settings_val = section.find("settings");
        if (!settings_val || !settings_val->is_array()) return std::nullopt;

        json::Value::Array settings;
        for (const auto& setting : settings_val->as_array()) {
            if (!setting.is_object()) return std::nullopt;
            const auto key = text_of(setting, "key", 65);
            const auto type = text_of(setting, "type", 40);
            if (++total_settings > kMaxSettings ||
                !PluginSettingsClient::is_valid_setting_key(key) ||
                !kSettingTypes.contains(type)) {
                return std::nullopt;
            }
            json::Value::Object field;
            field.emplace_back("key", key);
            field.emplace_back("type", type);
            field.emplace_back("label", text_of(setting, "label", 128, key));
            field.emplace_back("description", text_of(setting, "description", 600));
            const auto* def_val = setting.find("default");
            field.emplace_back("default", type == "secret" ? json::Value{nullptr} : (def_val ? scalar_of(*def_val) : json::Value{nullptr}));

            if (type == "secret") {
                // Never forward or store a secret's value: only whether one is saved.
                field.emplace_back("isSet", bool_of(setting, "is_set", false));
            } else {
                const auto* val = setting.find("value");
                field.emplace_back("value", val ? scalar_of(*val) : json::Value{nullptr});
            }
            for (const char* rule : {"min", "max", "step"}) {
                if (const auto* n = setting.find(rule); n && n->is_number()) {
                    field.emplace_back(rule, *n);
                }
            }
            if (const auto* ml = setting.find("max_length"); ml && is_json_integer(*ml)) {
                field.emplace_back("maxLength", *ml);
            }
            if (type == "enum") {
                const auto* options_val = setting.find("options");
                if (!options_val || !options_val->is_array() || options_val->as_array().size() > kMaxOptions) {
                    return std::nullopt;
                }
                json::Value::Array choices;
                for (const auto& option : options_val->as_array()) {
                    if (!option.is_object()) return std::nullopt;
                    const auto* raw_opt = option.find("value");
                    const auto val = raw_opt ? scalar_of(*raw_opt) : json::Value{nullptr};
                    if (val.is_null()) return std::nullopt;
                    const std::string fallback_label = val.is_string() ? val.as_string() : json::write(val);
                    json::Value::Object choice;
                    choice.emplace_back("value", val);
                    choice.emplace_back("label", text_of(option, "label", 128, fallback_label));
                    choices.emplace_back(std::move(choice));
                }
                field.emplace_back("options", std::move(choices));
            }
            if (type.ends_with("_connector")) {
                field.emplace_back("connectorKind", text_of(setting, "connector_kind", 20));
            }
            if (const auto* rule = setting.find("visible_if"); rule && rule->is_object()) {
                const auto target_key = text_of(*rule, "setting", 65);
                if (PluginSettingsClient::is_valid_setting_key(target_key)) {
                    if (const auto* eq = rule->find("equals")) {
                        json::Value::Object vis;
                        vis.emplace_back("setting", target_key);
                        vis.emplace_back("in", json::Value::Array{scalar_of(*eq)});
                        field.emplace_back("visibleIf", std::move(vis));
                    } else if (const auto* in_val = rule->find("in");
                               in_val && in_val->is_array() && in_val->as_array().size() <= kMaxOptions) {
                        json::Value::Array vals;
                        for (const auto& item : in_val->as_array()) vals.push_back(scalar_of(item));
                        json::Value::Object vis;
                        vis.emplace_back("setting", target_key);
                        vis.emplace_back("in", std::move(vals));
                        field.emplace_back("visibleIf", std::move(vis));
                    }
                }
            }
            settings.emplace_back(std::move(field));
        }

        json::Value::Object sec;
        sec.emplace_back("title", text_of(section, "title", 60, "General"));
        sec.emplace_back("settings", std::move(settings));
        sections.emplace_back(std::move(sec));
    }

    json::Value::Object connectors;
    if (const auto* choices = body.find("connectors"); choices && choices->is_object()) {
        for (const auto& [kind, list] : choices->as_object()) {
            if (!kConnectorKinds.contains(kind) || !list.is_array() || list.as_array().size() > kMaxConnectors) {
                return std::nullopt;
            }
            json::Value::Array kept;
            for (const auto& connector : list.as_array()) {
                if (!connector.is_object()) return std::nullopt;
                const auto* id = connector.find("id");
                if (!id || !is_json_integer(*id)) return std::nullopt;
                json::Value::Object entry;
                entry.emplace_back("id", *id);
                entry.emplace_back("label", text_of(connector, "label", 128, "Connector " + json::write(*id)));
                kept.emplace_back(std::move(entry));
            }
            connectors.emplace_back(kind, std::move(kept));
        }
    }

    const auto* img_val = plugin->find("image");
    const std::string image = (img_val && img_val->is_string() && !img_val->as_string().empty())
                                  ? PluginSettingsClient::build_plugin_image_url(base_url, plugin_id)
                                  : std::string{};

    json::Value::Object plugin_info;
    plugin_info.emplace_back("id", plugin_id);
    plugin_info.emplace_back("name", text_of(*plugin, "name", 128, plugin_id));
    plugin_info.emplace_back("version", text_of(*plugin, "version", 40));
    plugin_info.emplace_back("enabled", bool_of(*plugin, "enabled", false));
    plugin_info.emplace_back("image", image);

    json::Value::Object result;
    result.emplace_back("plugin", std::move(plugin_info));
    result.emplace_back("sections", std::move(sections));
    result.emplace_back("connectors", std::move(connectors));
    return json::Value{std::move(result)};
}

struct ListedPlugin final {
    bool enabled{false};
    bool has_settings{false};
    bool has_ingame_page{false};
    std::string page_path;
};

struct AsyncWork final {
    enum class Kind : unsigned char { list, scan, form, save, toggle };

    struct Job final {
        Kind kind{Kind::list};
        std::uint64_t opening{0};
        std::uint64_t receipt{0};
        std::string plugin_id;
        bool enabled{false};
        json::Value patch_values;
        // Secrets in `sent` are stored ONLY as bool (!is_null), never as plaintext.
        std::map<std::string, json::Value> sent_expectations;
    };

    struct Completion final {
        Kind kind{Kind::list};
        std::uint64_t opening{0};
        std::uint64_t receipt{0};
        std::string plugin_id;
        bool enabled{false};
        std::map<std::string, json::Value> sent_expectations;
        PluginApiResponse response;
    };

    AsyncWork(std::string base_url, std::uint32_t timeout_ms)
        : transport{std::make_shared<client::WinHttpTransport>(std::move(base_url), timeout_ms)} {}

    void start(std::shared_ptr<AsyncWork> self) {
        std::thread([self = std::move(self)] {
            const client::Cancelled is_cancelled = [self] {
                return self->stopped.load(std::memory_order_acquire);
            };
            for (;;) {
                Job job;
                {
                    std::unique_lock lock{self->mutex};
                    self->cv.wait(lock, [&] {
                        return self->stopped.load(std::memory_order_acquire) || !self->jobs.empty();
                    });
                    if (self->stopped.load(std::memory_order_acquire)) break;
                    job = std::move(self->jobs.front());
                    self->jobs.pop_front();
                }
                PluginApiResponse response;
                try {
                    switch (job.kind) {
                    case Kind::list:
                        response = PluginSettingsClient::get_summaries(*self->transport, is_cancelled);
                        break;
                    case Kind::scan:
                        response = PluginSettingsClient::scan(*self->transport, is_cancelled);
                        break;
                    case Kind::form:
                        response = PluginSettingsClient::get_settings(*self->transport, job.plugin_id, is_cancelled);
                        break;
                    case Kind::save:
                        response = PluginSettingsClient::patch_settings(
                            *self->transport, job.plugin_id, job.patch_values, is_cancelled);
                        // Drop patch body (which may contain a typed secret) immediately after the call.
                        job.patch_values = nullptr;
                        break;
                    case Kind::toggle:
                        response = PluginSettingsClient::set_enabled(
                            *self->transport, job.plugin_id, job.enabled, is_cancelled);
                        break;
                    }
                } catch (...) {
                    response.transport_failure = client::TransportFailure::protocol_error;
                }
                if (self->stopped.load(std::memory_order_acquire)) break;
                Completion done;
                done.kind = job.kind;
                done.opening = job.opening;
                done.receipt = job.receipt;
                done.plugin_id = std::move(job.plugin_id);
                done.enabled = job.enabled;
                done.sent_expectations = std::move(job.sent_expectations);
                done.response = std::move(response);
                std::scoped_lock lock{self->mutex};
                if (!self->stopped.load(std::memory_order_acquire)) {
                    self->completions.push_back(std::move(done));
                }
            }
        }).detach();
    }

    void enqueue(Job job) {
        {
            std::scoped_lock lock{mutex};
            if (stopped.load(std::memory_order_acquire)) return;
            jobs.push_back(std::move(job));
        }
        cv.notify_one();
    }

    std::vector<Completion> take_completions() {
        std::scoped_lock lock{mutex};
        std::vector<Completion> out;
        out.reserve(completions.size());
        while (!completions.empty()) {
            out.push_back(std::move(completions.front()));
            completions.pop_front();
        }
        return out;
    }

    void stop() noexcept {
        stopped.store(true, std::memory_order_release);
        if (transport) transport->cancel_all();
        {
            std::scoped_lock lock{mutex};
            jobs.clear();
            completions.clear();
        }
        cv.notify_all();
    }

    std::shared_ptr<client::WinHttpTransport> transport;
    std::atomic_bool stopped{false};
    std::mutex mutex;
    std::condition_variable cv;
    std::deque<Job> jobs;
    std::deque<Completion> completions;
};

struct PendingOpen final {
    std::string base_url;
    std::uint32_t connect_timeout_ms{5000};
    core::RuntimeGeneration generation;
    Clock::time_point deadline;
};

std::optional<PendingOpen> pending;
PrismaView view{};
std::string base_url;
std::uint32_t connect_timeout_ms{5000};
core::RuntimeGeneration generation;
Clock::time_point deadline{};
std::uint64_t opening{0};
std::uint64_t request_receipt{0};
std::uint64_t write_receipt{0};
bool shown{false};
bool asked{false};
bool writing{false};
bool fenced{false};
bool js_error_logged{false};
std::map<std::string, ListedPlugin> plugins;
std::string form_plugin;
std::map<std::string, std::string> form_types;
std::shared_ptr<AsyncWork> worker;

// Callback bridge: PrismaUI invokes JS listeners/callbacks on its own thread; copy strings here for pump().
std::mutex gate;
std::uint64_t listening{0};
PrismaView active_view{0};
std::optional<std::string> version_reply;
std::deque<std::string> pending_commands;

void send_state(const char* kind, const char* status, json::Value data,
                std::optional<std::uint64_t> write_override = std::nullopt) {
    if (!view || !shown || module != GetModuleHandleW(L"PrismaUI_F4.dll") || !views.IsValid(view)) return;
    json::Value::Object payload;
    payload.emplace_back("opening", std::to_string(opening));
    payload.emplace_back("request", std::to_string(request_receipt));
    payload.emplace_back("write", std::to_string(write_override.value_or(write_receipt)));
    payload.emplace_back("kind", std::string{kind});
    payload.emplace_back("status", std::string{status});
    payload.emplace_back("fenced", fenced);
    payload.emplace_back("data", std::move(data));
    try {
        json::Limits limits;
        limits.maximum_bytes = 512U * 1024U;
        limits.maximum_depth = 32;
        const auto serialized = json::write(json::Value{std::move(payload)}, limits);
        interop.InteropCall(view, "synthPluginsSetState", serialized.c_str());
    } catch (...) {}
}

bool create_view() {
    const auto next_opening = ++opening;
    {
        std::scoped_lock lock{gate};
        listening = next_opening;
        active_view = 0;
        version_reply.reset();
        pending_commands.clear();
    }
    request_receipt = 0;
    write_receipt = 0;
    writing = false;
    fenced = false;
    js_error_logged = false;
    plugins.clear();
    form_plugin.clear();
    form_types.clear();

    try {
        auto next_worker = std::make_shared<AsyncWork>(base_url, connect_timeout_ms);
        next_worker->start(next_worker);
        worker = std::move(next_worker);
    } catch (...) {
        std::scoped_lock lock{gate};
        listening = 0;
        active_view = 0;
        return false;
    }

    const auto created = create_owned_view("SYNTH/plugins.html", [](PrismaView) {}, api::ViewRole::kPanel);
    if (!created) {
        if (worker) { worker->stop(); worker.reset(); }
        std::scoped_lock lock{gate};
        listening = 0;
        active_view = 0;
        return false;
    }
    view = created;
    {
        std::scoped_lock lock{gate};
        active_view = created;
    }
    views.Hide(view);
    shown = asked = js_error_logged = false;
    deadline = Clock::now() + kLoadTimeout;
    return true;
}

void enqueue_list_or_scan(bool scan, std::uint64_t next_request) {
    request_receipt = next_request;
    if (!worker) {
        send_state("list", "error", nullptr);
        return;
    }
    AsyncWork::Job job;
    job.kind = scan ? AsyncWork::Kind::scan : AsyncWork::Kind::list;
    job.opening = opening;
    job.receipt = next_request;
    worker->enqueue(std::move(job));
}

void enqueue_form(std::uint64_t next_request, const std::string& plugin_id) {
    request_receipt = next_request;
    if (!worker) {
        json::Value::Object data;
        data.emplace_back("plugin", plugin_id);
        send_state("form", "error", std::move(data));
        return;
    }
    AsyncWork::Job job;
    job.kind = AsyncWork::Kind::form;
    job.opening = opening;
    job.receipt = next_request;
    job.plugin_id = plugin_id;
    worker->enqueue(std::move(job));
}

void enqueue_save(std::uint64_t next_write, const std::string& plugin_id, const json::Value& values) {
    json::Value::Object plugin_data;
    plugin_data.emplace_back("plugin", plugin_id);
    if (writing) {
        send_state("save", "busy", std::move(plugin_data), next_write);
        return;
    }
    write_receipt = next_write;
    if (plugin_id != form_plugin || fenced || !values.is_object() ||
        values.as_object().empty() || values.as_object().size() > kMaxSettings) {
        send_state("save", fenced ? "unknown" : "invalid", std::move(plugin_data));
        return;
    }
    std::map<std::string, json::Value> sent;
    for (const auto& [key, val] : values.as_object()) {
        const auto found = form_types.find(key);
        if (found == form_types.end() || !fits_type(found->second, val)) {
            send_state("save", "invalid", std::move(plugin_data));
            return;
        }
        // Never keep a secret's plaintext in C++ state: only whether it was set or cleared.
        sent.emplace(key, found->second == "secret" ? json::Value{!val.is_null()} : val);
    }
    if (!worker) {
        send_state("save", "not_sent", std::move(plugin_data));
        return;
    }
    writing = true;
    AsyncWork::Job job;
    job.kind = AsyncWork::Kind::save;
    job.opening = opening;
    job.receipt = next_write;
    job.plugin_id = plugin_id;
    job.patch_values = values;
    job.sent_expectations = std::move(sent);
    worker->enqueue(std::move(job));
}

void enqueue_toggle(std::uint64_t next_write, const std::string& plugin_id, bool enabled) {
    json::Value::Object plugin_data;
    plugin_data.emplace_back("plugin", plugin_id);
    if (writing) {
        send_state("toggle", "busy", std::move(plugin_data), next_write);
        return;
    }
    write_receipt = next_write;
    if (!worker) {
        send_state("toggle", "not_sent", std::move(plugin_data));
        return;
    }
    writing = true;
    AsyncWork::Job job;
    job.kind = AsyncWork::Kind::toggle;
    job.opening = opening;
    job.receipt = next_write;
    job.plugin_id = plugin_id;
    job.enabled = enabled;
    worker->enqueue(std::move(job));
}

void handle_list_completion(const AsyncWork::Completion& done, PumpResult& result) {
    if (done.receipt != request_receipt) return;
    const auto& resp = done.response;
    if (!resp.ok()) {
        send_state("list", "error", nullptr);
        return;
    }
    const auto* arr = resp.body->find("plugins");
    if (!arr || !arr->is_array()) arr = resp.body->find("extensions");
    if (!arr || !arr->is_array() || arr->as_array().size() > kMaxPlugins) {
        send_state("list", "error", nullptr);
        return;
    }
    std::map<std::string, ListedPlugin> next_listed;
    json::Value::Array list;
    for (const auto& item : arr->as_array()) {
        if (!item.is_object()) {
            send_state("list", "error", nullptr);
            return;
        }
        const auto id = text_of(item, "id", 65);
        const auto* enabled_val = item.find("enabled");
        if (!PluginSettingsClient::is_valid_plugin_id(id) ||
            next_listed.contains(id) || !enabled_val || !enabled_val->is_bool()) {
            send_state("list", "error", nullptr);
            return;
        }
        ListedPlugin entry;
        entry.enabled = enabled_val->as_bool();
        entry.has_settings = bool_of(item, "has_settings", false);
        entry.has_ingame_page = bool_of(item, "has_ingame_page", false);

        json::Value page_title{nullptr};
        if (const auto* page = item.find("page"); page && page->is_object()) {
            const auto path = text_of(*page, "path", 513);
            if (PluginSettingsClient::is_safe_plugin_web_page_path(path, id)) {
                entry.page_path = path;
                page_title = text_of(*page, "title", 60, "Plugin Page");
            }
        }
        const auto* img_val = item.find("image");
        const std::string image = (img_val && img_val->is_string() && !img_val->as_string().empty())
                                      ? PluginSettingsClient::build_plugin_image_url(base_url, id)
                                      : std::string{};
        const auto* prob = item.find("problem");
        json::Value problem = (prob && prob->is_string() && !prob->as_string().empty())
                                  ? json::Value{limit_utf8(prob->as_string(), 300)}
                                  : json::Value{nullptr};

        std::string state = text_of(item, "state", 40);
        if (state.empty()) state = text_of(item, "status", 40, entry.enabled ? "enabled" : "disabled");

        json::Value::Object row;
        row.emplace_back("id", id);
        row.emplace_back("name", text_of(item, "name", 128, id));
        row.emplace_back("version", text_of(item, "version", 40));
        row.emplace_back("description", text_of(item, "description", 300));
        row.emplace_back("state", std::move(state));
        row.emplace_back("enabled", entry.enabled);
        row.emplace_back("hasSettings", entry.has_settings);
        row.emplace_back("image", image);
        row.emplace_back("pageTitle", std::move(page_title));
        row.emplace_back("hasIngamePage", entry.has_ingame_page);
        row.emplace_back("problem", std::move(problem));
        list.emplace_back(std::move(row));
        next_listed.emplace(id, std::move(entry));
    }
    plugins = std::move(next_listed);
    if (done.kind == AsyncWork::Kind::scan) {
        result.sync_refresh_needed = true;
    }
    json::Value::Object data;
    data.emplace_back("plugins", std::move(list));
    send_state("list", "ready", std::move(data));
}

void handle_form_completion(const AsyncWork::Completion& done) {
    if (done.receipt != request_receipt) return;
    const auto& resp = done.response;
    auto form = resp.ok() ? build_page_form(*resp.body, done.plugin_id, base_url) : std::nullopt;
    if (!form) {
        json::Value::Object data;
        data.emplace_back("plugin", done.plugin_id);
        send_state("form", "error", std::move(data));
        return;
    }
    form_plugin = done.plugin_id;
    form_types.clear();
    if (const auto* sections = form->find("sections"); sections && sections->is_array()) {
        for (const auto& section : sections->as_array()) {
            if (const auto* settings = section.find("settings"); settings && settings->is_array()) {
                for (const auto& setting : settings->as_array()) {
                    const auto k = text_of(setting, "key", 65);
                    const auto t = text_of(setting, "type", 40);
                    if (!k.empty() && !t.empty()) form_types.emplace(k, t);
                }
            }
        }
    }
    fenced = false;
    send_state("form", "ready", std::move(*form));
}

void handle_save_completion(const AsyncWork::Completion& done, PumpResult& result) {
    writing = false;
    const auto& resp = done.response;
    const bool refused = resp.delivered() &&
        (resp.status == 400 || resp.status == 403 || resp.status == 404 ||
         resp.status == 405 || resp.status == 409 || resp.status == 422) &&
        resp.body && resp.body->is_object() &&
        resp.body->find("error") && resp.body->find("error")->is_string();
    auto form = resp.ok() ? build_page_form(*resp.body, done.plugin_id, base_url) : std::nullopt;
    const char* outcome = "unknown";
    json::Value::Object data;
    data.emplace_back("plugin", done.plugin_id);
    if (form) {
        bool echoed = true;
        for (const auto& [key, expected] : done.sent_expectations) {
            const auto* setting = find_setting(*form, key);
            if (!setting) {
                echoed = false;
                break;
            }
            if (const auto* is_set = setting->find("isSet")) {
                echoed = echoed && (*is_set == expected);
            } else {
                const auto* actual = setting->find("value");
                const auto* def_val = setting->find("default");
                const auto& want = expected.is_null() ? (def_val ? *def_val : expected) : expected;
                echoed = echoed && actual && same_json_number_or_value(*actual, want);
            }
        }
        outcome = echoed ? "saved" : "unknown";
        data.emplace_back("form", std::move(*form));
        if (echoed) result.sync_refresh_needed = true;
    } else if (refused) {
        outcome = "refused";
        data.emplace_back("error", limit_utf8(resp.body->find("error")->as_string(), 300));
        json::Value::Object fields;
        if (const auto* given = resp.body->find("fields");
            given && given->is_object() && given->as_object().size() <= kMaxSettings) {
            for (const auto& [key, msg] : given->as_object()) {
                if (done.sent_expectations.contains(key) && msg.is_string()) {
                    fields.emplace_back(key, limit_utf8(msg.as_string(), 300));
                }
            }
        }
        data.emplace_back("fields", std::move(fields));
    } else if (resp.transport_failure == client::TransportFailure::cancelled ||
               resp.transport_failure == client::TransportFailure::server_unavailable) {
        outcome = "not_sent";
    }
    if (std::string_view{outcome} == "unknown") {
        fenced = (form_plugin == done.plugin_id);
    } else if (std::string_view{outcome} == "saved") {
        fenced = false;
    }
    if (done.receipt == write_receipt) {
        send_state("save", outcome, std::move(data));
    }
}

void handle_toggle_completion(const AsyncWork::Completion& done, PumpResult& result) {
    writing = false;
    const auto& resp = done.response;
    json::Value::Object data;
    data.emplace_back("plugin", done.plugin_id);
    const char* outcome = "unknown";
    if (resp.ok()) {
        const auto* plugin = resp.body->find("plugin");
        if (!plugin || !plugin->is_object()) plugin = resp.body->find("extension");
        if (plugin && plugin->is_object()) {
            const bool actual_enabled = bool_of(*plugin, "enabled", text_of(*plugin, "state", 40) == "enabled");
            outcome = (actual_enabled == done.enabled) ? "saved" : "unknown";
            if (auto it = plugins.find(done.plugin_id); it != plugins.end()) {
                it->second.enabled = actual_enabled;
            }
            if (actual_enabled == done.enabled) result.sync_refresh_needed = true;
        }
    } else if (resp.delivered() &&
               (resp.status == 400 || resp.status == 403 || resp.status == 404 ||
                resp.status == 405 || resp.status == 409 || resp.status == 422) &&
               resp.body && resp.body->is_object() &&
               resp.body->find("error") && resp.body->find("error")->is_string()) {
        outcome = "refused";
        data.emplace_back("error", limit_utf8(resp.body->find("error")->as_string(), 300));
    } else if (resp.transport_failure == client::TransportFailure::cancelled ||
               resp.transport_failure == client::TransportFailure::server_unavailable) {
        outcome = "not_sent";
    }
    if (done.receipt == write_receipt) {
        send_state("toggle", outcome, std::move(data));
    }
}

void process_command(const std::string& raw, PumpResult& result) {
    json::Value cmd;
    try {
        json::Limits limits;
        limits.maximum_bytes = kMaxCommandBytes;
        limits.maximum_depth = 16;
        cmd = json::parse(raw, limits);
    } catch (...) {
        return;
    }
    if (!cmd.is_object()) return;
    if (text_of(cmd, "opening", 32) != std::to_string(opening)) return;
    const auto action = text_of(cmd, "action", 32);
    if (action == "close") {
        close();
        return;
    }
    if (!views.HasFocus(view)) return;
    const auto plugin_id = text_of(cmd, "plugin", 65);
    const auto entry = plugins.find(plugin_id);

    if (action == "fullPage") {
        if (entry != plugins.end() && entry->second.enabled && !entry->second.page_path.empty()) {
            std::string root = base_url;
            while (!root.empty() && root.back() == '/') root.pop_back();
            const std::string url = root + "/ui/" + entry->second.page_path + "?synth_embed=1";
            if (ui::is_frameable_server_page_url(url)) {
                result.open_web_page_url = url;
                close();
            }
        }
        return;
    }
    if (action == "save" || action == "toggle") {
        const auto next = receipt_of(cmd, "write");
        if (next <= write_receipt || entry == plugins.end()) return;
        if (action == "save") {
            const auto* vals = cmd.find("values");
            enqueue_save(next, plugin_id, vals ? *vals : json::Value{nullptr});
        } else if (const auto* en = cmd.find("enabled"); en && en->is_bool()) {
            enqueue_toggle(next, plugin_id, en->as_bool());
        }
        return;
    }
    const auto next = receipt_of(cmd, "request");
    if (next <= request_receipt) return;
    if (action == "list") {
        enqueue_list_or_scan(false, next);
    } else if (action == "scan") {
        enqueue_list_or_scan(true, next);
    } else if (action == "form" && entry != plugins.end()) {
        enqueue_form(next, plugin_id);
    }
}

}  // namespace

bool open(std::string argBaseUrl, std::uint32_t argConnectTimeoutMs, core::RuntimeGeneration argGeneration) {
    if (!argGeneration.valid() || !available() || client::server_origin_from_base_url(argBaseUrl).empty()) {
        return false;
    }
    close();
    pending = PendingOpen{
        std::move(argBaseUrl),
        argConnectTimeoutMs ? argConnectTimeoutMs : 5000U,
        argGeneration,
        Clock::now() + kSettleTimeout
    };
    return true;
}

bool active() noexcept { return view != 0 || pending.has_value(); }

void close() noexcept {
    pending.reset();
    if (worker) {
        worker->stop();
        worker.reset();
    }
    if (view && shown && module == GetModuleHandleW(L"PrismaUI_F4.dll") && views.IsValid(view)) {
        send_state("closed", "closed", nullptr);
    }
    const auto old = std::exchange(view, 0);
    {
        std::scoped_lock lock{gate};
        listening = 0;
        active_view = 0;
        version_reply.reset();
        pending_commands.clear();
    }
    ++opening;
    shown = asked = writing = fenced = js_error_logged = false;
    base_url.clear();
    plugins.clear();
    form_plugin.clear();
    form_types.clear();
    if (old && module == GetModuleHandleW(L"PrismaUI_F4.dll") && views.IsValid(old)) {
        if (controller.SetViewOwnsEscape) controller.SetViewOwnsEscape(old, false);
        if (views.HasFocus(old)) views.Unfocus(old);
        views.Hide(old);
        views.Destroy(old);
    }
}

PumpResult pump_impl(core::RuntimeGeneration argGeneration, bool argBlocked) {
    PumpResult result;
    if (pending && !view) {
        if (pending->generation != argGeneration) {
            close();
            return result;
        }
        if (Clock::now() >= pending->deadline || argBlocked || !foreground()) {
            close();
            result.notice = "SYNTH Plugins unavailable. Try again.";
            return result;
        }
        if (!available()) {
            close();
            result.notice = "SYNTH Plugins unavailable.";
            return result;
        }
        if (flat_menu::active() || flat_server_page::active() || provider.HasAnyActiveFocus()) {
            return result;
        }
        base_url = std::move(pending->base_url);
        connect_timeout_ms = pending->connect_timeout_ms;
        generation = pending->generation;
        pending.reset();
        if (!create_view()) {
            close();
            result.notice = "SYNTH Plugins unavailable.";
        }
        return result;
    }
    if (!view) return result;
    if (generation != argGeneration || argBlocked || !foreground() || !available() || !views.IsValid(view)) {
        close();
        return result;
    }
    const auto health = views.GetViewHealth(view);
    if (!shown) {
        if (health >= api::ViewHealth::kLoadFailed || Clock::now() >= deadline ||
            (GetAsyncKeyState(VK_ESCAPE) & 0x8000) != 0) {
            const bool escaped = (GetAsyncKeyState(VK_ESCAPE) & 0x8000) != 0;
            close();
            if (!escaped) result.notice = "SYNTH Plugins unavailable.";
            return result;
        }
        if (health < api::ViewHealth::kDomReady) return result;
        std::optional<std::string> answer;
        {
            std::scoped_lock lock{gate};
            answer = std::exchange(version_reply, std::nullopt);
        }
        if (!answer || !asked) {
            if (!asked) {
                asked = true;
                interop.RegisterJSListener(view, "synthPluginsCommand", [](const char* text) {
                    try {
                        const auto size = text ? strnlen(text, kMaxCommandBytes + 1) : 0;
                        std::scoped_lock lock{gate};
                        if (listening && active_view != 0 && size > 0 && size <= kMaxCommandBytes &&
                            pending_commands.size() < 16) {
                            pending_commands.emplace_back(text, size);
                        }
                    } catch (const std::exception& error) {
                        REX::WARN("SYNTH flat_plugins_view: command callback failed: {}", error.what());
                    } catch (...) {
                        REX::WARN("SYNTH flat_plugins_view: command callback threw unknown exception");
                    }
                });
                const auto probe = "String(" + std::to_string(opening) + ") + ':' + String(window.synthPluginsVersion)";
                interop.Invoke(view, probe.c_str(), [](const char* text) {
                    try {
                        const auto size = text ? strnlen(text, 48) : 0;
                        std::scoped_lock lock{gate};
                        if (listening && active_view != 0) version_reply = std::string{text ? text : "", size};
                    } catch (const std::exception& error) {
                        REX::WARN("SYNTH flat_plugins_view: version probe failed: {}", error.what());
                    } catch (...) {
                        REX::WARN("SYNTH flat_plugins_view: version probe threw unknown exception");
                    }
                });
            }
            return result;
        }
        const auto expected = std::to_string(opening) + ":" + std::string{kPageVersion};
        if (*answer != expected && *answer != "\"" + expected + "\"") {
            close();
            result.notice = "SYNTH Plugins view is out of date.";
            return result;
        }
        if (provider.HasAnyActiveFocus() || flat_menu::active() || flat_server_page::active()) {
            close();
            result.notice = "SYNTH Plugins unavailable. Try again.";
            return result;
        }
        const auto hue = ui::theme::css();
        interop.InteropCall(view, "synthTheme", hue.c_str());
        views.Show(view);
        if (!views.Focus(view, false, false) || !views.HasFocus(view)) {
            close();
            result.notice = "SYNTH Plugins unavailable. Try again.";
            return result;
        }
        if (controller.SetViewOwnsEscape) controller.SetViewOwnsEscape(view, true);
        shown = true;
        const auto first = ++request_receipt;
        send_state("list", "loading", nullptr);
        enqueue_list_or_scan(false, first);
        return result;
    }
    const bool fatal_health = health == api::ViewHealth::kLoadFailed ||
        health == api::ViewHealth::kDomReadyTimeout || health == api::ViewHealth::kUnresponsive;
    if (health == api::ViewHealth::kJsError && !js_error_logged) {
        js_error_logged = true;
        REX::WARN("SYNTH flat_plugins_view: non-fatal JS error reported inside Plugins view (keeping view open)");
    }
    if (fatal_health || !views.HasFocus(view)) {
        close();
        return result;
    }

    // Drain completed HTTP calls for this opening.
    if (worker) {
        const auto completed = worker->take_completions();
        for (const auto& done : completed) {
            if (done.opening != opening) continue;
            switch (done.kind) {
            case AsyncWork::Kind::list:
            case AsyncWork::Kind::scan:
                handle_list_completion(done, result);
                break;
            case AsyncWork::Kind::form:
                handle_form_completion(done);
                break;
            case AsyncWork::Kind::save:
                handle_save_completion(done, result);
                break;
            case AsyncWork::Kind::toggle:
                handle_toggle_completion(done, result);
                break;
            }
        }
    }

    // Drain incoming JS commands for this opening.
    std::vector<std::string> commands;
    {
        std::scoped_lock lock{gate};
        commands.reserve(pending_commands.size());
        while (!pending_commands.empty()) {
            commands.push_back(std::move(pending_commands.front()));
            pending_commands.pop_front();
        }
    }
    for (const auto& raw : commands) {
        if (!view) break;
        process_command(raw, result);
    }
    return result;
}

PumpResult pump(core::RuntimeGeneration argGeneration, bool argBlocked) {
    try {
        return pump_impl(argGeneration, argBlocked);
    } catch (const std::exception& error) {
        REX::WARN("SYNTH flat_plugins_view: pump failed: {}", error.what());
        close();
        PumpResult result;
        result.notice = "SYNTH Plugins unavailable. Try again.";
        return result;
    } catch (...) {
        REX::WARN("SYNTH flat_plugins_view: pump threw unknown exception");
        close();
        PumpResult result;
        result.notice = "SYNTH Plugins unavailable. Try again.";
        return result;
    }
}

}  // namespace synth::adapters::flat_plugins_view
#endif
