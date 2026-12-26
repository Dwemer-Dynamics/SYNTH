#include "fallout/flat/flat_confirmation_view.hpp"

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
#include "actions/player_confirm.hpp"
#include "protocol/json.hpp"
#include "trade/confirmed_trade.hpp"
#include "ui/hud_layout.hpp"
#include "ui/theme_colour.hpp"
#include <PrismaUI_F4_Modern_API.h>
#include <REX/REX/LOG.h>

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <utility>

namespace synth::adapters::flat_confirmation_view {
namespace {

namespace api = PRISMA_UI_FLAT_API;
using Clock = std::chrono::steady_clock;

constexpr std::string_view kPageVersion = "2";
constexpr auto kLoadTimeout = std::chrono::seconds{5};
constexpr std::size_t kMaxAnswerBytes = 128;
constexpr std::size_t kMaxTitleBytes = 160;
constexpr std::size_t kMaxMessageBytes = 1024;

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
// attribution records owner='SYNTH.dll' (instead of 'PrismaUI_F4.dll' via the ViewAPI thunk).
PrismaView create_owned_view(const char* path, api::OnDomReadyCallback cb) noexcept {
    return legacy_v1 ? legacy_v1->CreateView(path, cb) : views.CreateView(path, cb);
}

enum class Source : unsigned char { none, trade, confirm, rollback, warning };

PrismaView view{};
std::uint64_t opening{0};
Source active_source{Source::none};
Kind active_kind{Kind::trade};
std::uint64_t active_token{0};
RollbackCallback active_rollback_cb;
WarningCallback active_warning_cb;
WarningCallback active_warning_failed_cb;
std::string active_title;
std::string active_message;
core::RuntimeGeneration active_generation{};
Clock::time_point load_deadline{};
bool shown{false};
bool asked_version{false};
bool page_compatible{false};
bool js_error_logged{false};
std::string sent_theme;

std::mutex gate;
std::uint64_t listening_opening{0};
PrismaView active_view{0};
std::optional<std::string> version_reply;
std::optional<std::string> pending_answer;

bool foreground() noexcept {
    DWORD process{};
    return GetWindowThreadProcessId(GetForegroundWindow(), &process) && process == GetCurrentProcessId();
}

std::string limit_utf8(std::string_view text, std::size_t limit) {
    if (text.size() <= limit) return std::string{text};
    std::size_t end = limit;
    while (end > 0 && (static_cast<unsigned char>(text[end]) & 0xC0U) == 0x80U) --end;
    return std::string{text.substr(0, end)};
}

const char* kind_name(Kind kind) noexcept {
    switch (kind) {
        case Kind::trade: return "trade";
        case Kind::payment: return "payment";
        case Kind::action: return "action";
        case Kind::rollback: return "rollback";
        case Kind::rollback_delete: return "rollbackDelete";
        case Kind::version: return "version";
        case Kind::incompatible: return "incompatible";
        case Kind::connection: return "connection";
        case Kind::plugin_issues: return "pluginIssues";
    }
    return "trade";
}

void destroy_view() noexcept {
    const auto old = std::exchange(view, 0);
    {
        std::scoped_lock lock{gate};
        listening_opening = 0;
        active_view = 0;
        version_reply.reset();
        pending_answer.reset();
    }
    if (old && module == GetModuleHandleW(L"PrismaUI_F4.dll") && views.IsValid(old)) {
        if (shown && page_compatible) {
            try {
                const auto closed = json::write(json::Value::Object{
                    {"opening", std::to_string(opening)},
                    {"status", "closed"}
                }, {256, 4, 128, 8, 8});
                interop.InteropCall(old, "synthConfirmationSetState", closed.c_str());
            } catch (...) {}
        }
        if (controller.SetViewOwnsEscape) controller.SetViewOwnsEscape(old, false);
        if (views.HasFocus(old)) views.Unfocus(old);
        views.Hide(old);
        views.Destroy(old);
    }
    shown = false;
    asked_version = false;
    page_compatible = false;
    js_error_logged = false;
    sent_theme.clear();
}

void retire(bool cancel_prompt, bool notify_rollback_interrupted = true) noexcept {
    const auto src = std::exchange(active_source, Source::none);
    const auto tok = std::exchange(active_token, 0);
    const bool was_shown = shown;
    auto rollback_cb = std::exchange(active_rollback_cb, {});
    auto warning_cb = std::exchange(active_warning_cb, {});
    auto warning_failed_cb = std::exchange(active_warning_failed_cb, {});
    active_kind = Kind::trade;
    active_title.clear();
    active_message.clear();
    active_generation = {};
    destroy_view();
    ++opening;
    if (cancel_prompt) {
        try {
            if (src == Source::trade && tok) {
                (void)trade::prompt().answer(tok, trade::Answer::cancel);
            } else if (src == Source::confirm && tok) {
                (void)actions::confirm::prompt().answer(tok, false);
            } else if (src == Source::rollback && rollback_cb && notify_rollback_interrupted) {
                rollback_cb(RollbackAnswer::interrupted);
            } else if (src == Source::warning) {
                if (!was_shown && warning_failed_cb) warning_failed_cb();
                else if (warning_cb) warning_cb();
            }
        } catch (const std::exception& error) {
            REX::WARN("SYNTH flat_confirmation_view: retire callback failed: {}", error.what());
        } catch (...) {
            REX::WARN("SYNTH flat_confirmation_view: retire callback threw unknown exception");
        }
    }
}

void mark_installed_if_ready() noexcept {
    if (!available()) return;
    ui::prisma_confirmation_owned.store(true, std::memory_order_release);
    trade::prompt().set_installed(true);
    actions::confirm::prompt().set_installed(true);
}

bool start_view(Source src, Kind kind, std::uint64_t tok,
                std::string title, std::string message, core::RuntimeGeneration generation,
                RollbackCallback rollback_cb = {}, WarningCallback warning_cb = {},
                WarningCallback warning_failed_cb = {}) noexcept {
    destroy_view();
    const auto next_opening = ++opening;
    {
        std::scoped_lock lock{gate};
        listening_opening = next_opening;
        active_view = 0;
        version_reply.reset();
        pending_answer.reset();
    }
    view = create_owned_view("SYNTH/confirmation.html", nullptr);
    if (!view || !views.IsValid(view)) {
        view = 0;
        std::scoped_lock lock{gate};
        listening_opening = 0;
        active_view = 0;
        return false;
    }
    {
        std::scoped_lock lock{gate};
        active_view = view;
    }
    if (controller.SetViewRole) controller.SetViewRole(view, api::ViewRole::kPanel);
    views.Hide(view);
    active_source = src;
    active_kind = kind;
    active_token = tok;
    active_rollback_cb = std::move(rollback_cb);
    active_warning_cb = std::move(warning_cb);
    active_warning_failed_cb = std::move(warning_failed_cb);
    active_title = limit_utf8(title, kMaxTitleBytes);
    active_message = limit_utf8(message, kMaxMessageBytes);
    active_generation = generation;
    load_deadline = Clock::now() + kLoadTimeout;
    shown = false;
    asked_version = false;
    page_compatible = false;
    js_error_logged = false;
    sent_theme.clear();
    return true;
}

bool underlying_prompt_matches() noexcept {
    try {
        if (active_source == Source::trade) {
            const auto current = trade::prompt().view();
            return current && current->token == active_token;
        }
        if (active_source == Source::confirm) {
            const auto current = actions::confirm::prompt().view();
            return current && current->token == active_token;
        }
        if (active_source == Source::rollback || active_source == Source::warning) {
            return true;
        }
    } catch (...) {}
    return false;
}

}  // namespace

bool available() noexcept {
    static const bool discovered = [] {
        module = GetModuleHandleW(L"PrismaUI_F4.dll");
        if (!module) return false;
        if (const auto req = reinterpret_cast<void* (*)(std::uint8_t)>(GetProcAddress(module, "RequestPluginAPI"))) {
            legacy_v1 = static_cast<LegacyPrismaV1*>(req(0));
        }
        const bool ok = api::Discover<api::ApiFeature::Core>(api::CoreApiVersion, provider) &&
            provider.HasAnyActiveFocus &&
            api::Discover<api::ApiFeature::View>(api::ViewApiVersion, views) &&
            api::Discover<api::ApiFeature::Interop>(api::InteropApiVersion, interop) &&
            views.CreateView && views.IsValid && views.GetViewHealth && views.Show && views.Hide &&
            views.Focus && views.HasFocus && views.Unfocus && views.Destroy &&
            interop.Invoke && interop.RegisterJSListener && interop.InteropCall;
        if (ok) (void)api::Discover<api::ApiFeature::Controller>(api::ControllerApiVersion, controller);
        return ok;
    }();
    return discovered && module == GetModuleHandleW(L"PrismaUI_F4.dll") &&
        api::GetRuntimeState() == api::RuntimeState::Ready;
}

bool active() noexcept {
    return active_source != Source::none;
}

bool pauses_game() noexcept {
    return active() && pauses_game(active_kind);
}

bool rollback_active() noexcept {
    return active_source == Source::rollback;
}

bool open_rollback(Kind kind, std::string title, std::string message,
                   core::RuntimeGeneration generation, RollbackCallback on_answer) noexcept {
    try {
        if ((kind != Kind::rollback && kind != Kind::rollback_delete) || !on_answer || message.empty()) return false;
        if (!available() || active() || !foreground() || provider.HasAnyActiveFocus()) return false;
        return start_view(Source::rollback, kind, 0, std::move(title), std::move(message),
                          generation, std::move(on_answer), {});
    } catch (...) {
        return false;
    }
}

bool open_warning(Kind kind, std::string message,
                  core::RuntimeGeneration generation, WarningCallback on_closed,
                  WarningCallback on_failed) noexcept {
    try {
        if (!pauses_game(kind) || message.empty()) return false;
        if (!available() || active() || !foreground() || provider.HasAnyActiveFocus()) return false;
        return start_view(Source::warning, kind, 0, {}, std::move(message),
                          generation, {}, std::move(on_closed), std::move(on_failed));
    } catch (const std::exception& error) {
        REX::WARN("SYNTH flat_confirmation_view: open_warning failed: {}", error.what());
        return false;
    } catch (...) {
        REX::WARN("SYNTH flat_confirmation_view: open_warning threw unknown exception");
        return false;
    }
}

void close_rollback() noexcept {
    if (active_source == Source::rollback) {
        retire(false, false);
    }
}

void init() noexcept {
    mark_installed_if_ready();
}

void close() noexcept {
    retire(true);
}

void pump(core::RuntimeGeneration generation, bool blocked) noexcept {
    try {
        mark_installed_if_ready();
        if (!available()) {
            if (active_source != Source::none) retire(true);
            return;
        }

        if (active_source != Source::none) {
            if (!underlying_prompt_matches()) {
                retire(false);
                return;
            }
            // Warning kinds pause the game themselves once shown; do not self-close on pause-induced menu_mode.
            const bool pause_warning = pauses_game(active_kind);
            if ((!pause_warning && blocked) || !foreground() || generation != active_generation || !view || !views.IsValid(view)) {
                retire(true);
                return;
            }
            const auto health = views.GetViewHealth(view);
            if (!shown) {
                if (health >= api::ViewHealth::kLoadFailed || Clock::now() >= load_deadline ||
                    (GetAsyncKeyState(VK_ESCAPE) & 0x8000) != 0) {
                    retire(true);
                    return;
                }
                if (health < api::ViewHealth::kDomReady) return;
                if (auto hue = ui::theme::css(); hue != sent_theme) {
                    interop.InteropCall(view, "synthTheme", hue.c_str());
                    sent_theme = std::move(hue);
                }
                if (!asked_version) {
                    asked_version = true;
                    interop.RegisterJSListener(view, "synthConfirmationAnswer", [](const char* raw) {
                        try {
                            if (!raw) return;
                            std::string copy{raw};
                            if (copy.size() > kMaxAnswerBytes) return;
                            std::scoped_lock lock{gate};
                            if (listening_opening != 0 && active_view != 0 && !pending_answer) {
                                pending_answer = std::move(copy);
                            }
                        } catch (const std::exception& error) {
                            REX::WARN("SYNTH flat_confirmation_view: answer callback failed: {}", error.what());
                        } catch (...) {
                            REX::WARN("SYNTH flat_confirmation_view: answer callback threw unknown exception");
                        }
                    });
                    const auto script = "String(window.synthConfirmationVersion) + ':' + '" + std::to_string(opening) + "'";
                    interop.Invoke(view, script.c_str(), [](const char* result) {
                        try {
                            std::string_view sv = result ? result : "";
                            if (sv.size() >= 2 && sv.front() == '"' && sv.back() == '"') {
                                sv = sv.substr(1, sv.size() - 2);
                            }
                            const auto sep = sv.rfind(':');
                            if (sep == std::string_view::npos) return;
                            const auto tag = sv.substr(sep + 1);
                            const auto ver = sv.substr(0, sep);
                            std::scoped_lock lock{gate};
                            if (listening_opening != 0 && active_view != 0 && !version_reply &&
                                tag == std::to_string(listening_opening)) {
                                version_reply = std::string{ver};
                            }
                        } catch (const std::exception& error) {
                            REX::WARN("SYNTH flat_confirmation_view: version probe failed: {}", error.what());
                        } catch (...) {
                            REX::WARN("SYNTH flat_confirmation_view: version probe threw unknown exception");
                        }
                    });
                    return;
                }
                if (!page_compatible) {
                    std::optional<std::string> reply;
                    {
                        std::scoped_lock lock{gate};
                        reply = std::exchange(version_reply, std::nullopt);
                    }
                    if (!reply) return;
                    if (*reply != kPageVersion) {
                        retire(true);
                        return;
                    }
                    page_compatible = true;
                }
                if (provider.HasAnyActiveFocus()) {
                    retire(true);
                    return;
                }
                json::Value::Object payload;
                payload.emplace_back("opening", std::to_string(opening));
                payload.emplace_back("status", "open");
                payload.emplace_back("kind", kind_name(active_kind));
                if (!active_title.empty()) payload.emplace_back("title", active_title);
                payload.emplace_back("message", active_message);
                const auto state_json = json::write(json::Value{std::move(payload)}, {8192, 4, 2048, 16, 16});
                interop.InteropCall(view, "synthConfirmationSetState", state_json.c_str());
                views.Show(view);
                // SYNTHPause owns the game pause count for warning dialogs; never double-pause via PrismaUI Focus().
                if (!views.Focus(view, false, false) || !views.HasFocus(view)) {
                    retire(true);
                    return;
                }
                if (controller.SetViewOwnsEscape) controller.SetViewOwnsEscape(view, true);
                shown = true;
                return;
            }

            // Dialog is shown and focused: treat kJsError as non-fatal once shown, and ensure focus stays intact.
            const bool fatal_health = health == api::ViewHealth::kLoadFailed ||
                health == api::ViewHealth::kDomReadyTimeout || health == api::ViewHealth::kUnresponsive;
            if (health == api::ViewHealth::kJsError && !js_error_logged) {
                js_error_logged = true;
                REX::WARN("SYNTH flat_confirmation_view: non-fatal JS error reported inside confirmation dialog (keeping view open)");
            }
            if (fatal_health || !views.HasFocus(view)) {
                retire(true);
                return;
            }
            if (auto hue = ui::theme::css(); hue != sent_theme) {
                interop.InteropCall(view, "synthTheme", hue.c_str());
                sent_theme = std::move(hue);
            }
            std::optional<std::string> raw_answer;
            {
                std::scoped_lock lock{gate};
                raw_answer = std::exchange(pending_answer, std::nullopt);
            }
            if (!raw_answer) return;

            const auto parsed = json::parse(*raw_answer, {kMaxAnswerBytes, 2, kMaxAnswerBytes, 4, 8});
            if (!parsed.is_object()) return;
            const auto* echoed = parsed.find("opening");
            const auto* choice = parsed.find("answer");
            if (!echoed || !echoed->is_string() || !choice || !choice->is_string()) return;
            if (echoed->as_string() != std::to_string(opening)) return;

            const std::string_view ans = choice->as_string();
            const auto src = active_source;
            const auto kind = active_kind;
            const auto tok = active_token;

            if (src == Source::warning) {
                if (ans != "dismiss") return;
                auto cb = std::exchange(active_warning_cb, {});
                retire(false);
                if (cb) cb();
                return;
            }
            if (src == Source::rollback) {
                RollbackAnswer result{RollbackAnswer::dismiss};
                bool known = false;
                if (kind == Kind::rollback) {
                    known = (ans == "keep" || ans == "delete" || ans == "dismiss");
                    if (ans == "keep") result = RollbackAnswer::keep;
                    else if (ans == "delete") result = RollbackAnswer::discard;
                } else if (kind == Kind::rollback_delete) {
                    known = (ans == "confirmDelete" || ans == "dismiss");
                    if (ans == "confirmDelete") result = RollbackAnswer::discard;
                }
                if (!known) return;
                auto cb = std::exchange(active_rollback_cb, {});
                retire(false, false);
                if (cb) cb(result);
                return;
            }

            bool known = false;
            bool accepted = false;
            if (src == Source::trade) {
                known = (ans == "buy" || ans == "cancel");
                accepted = (ans == "buy");
            } else if (kind == Kind::payment) {
                known = (ans == "give" || ans == "cancel");
                accepted = (ans == "give");
            } else {
                known = (ans == "allow" || ans == "cancel");
                accepted = (ans == "allow");
            }
            if (!known) return;

            retire(false);
            if (src == Source::trade) {
                (void)trade::prompt().answer(tok, accepted ? trade::Answer::yes : trade::Answer::cancel);
            } else if (src == Source::confirm) {
                (void)actions::confirm::prompt().answer(tok, accepted);
            }
            return;
        }

        // No confirmation dialog active: pick up any pending prompt once the screen is clear.
        if (blocked || !foreground() || provider.HasAnyActiveFocus()) return;

        if (const auto confirm_view = actions::confirm::prompt().view()) {
            const bool payment = confirm_view->kind == actions::confirm::Prompt::Kind::payment;
            (void)start_view(Source::confirm, payment ? Kind::payment : Kind::action, confirm_view->token,
                             payment ? "Give Caps" : "Allow Action?", confirm_view->body, generation);
            return;
        }
        if (const auto trade_view = trade::prompt().view()) {
            (void)start_view(Source::trade, Kind::trade, trade_view->token,
                             trade_view->title.empty() ? "Confirm Purchase" : trade_view->title,
                             trade_view->body, generation);
        }
    } catch (...) {
        if (active_source != Source::none) retire(true);
    }
}

}  // namespace synth::adapters::flat_confirmation_view
#endif
