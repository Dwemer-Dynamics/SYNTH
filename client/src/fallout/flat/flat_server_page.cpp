#include "fallout/flat/flat_server_page.hpp"

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
#include "fallout/flat/flat_menu.hpp"
#include "fallout/flat/flat_plugins_view.hpp"
#include "ui/server_page_url.hpp"
#include "ui/theme_colour.hpp"
#include <PrismaUI_F4_Modern_API.h>
#include <REX/REX/LOG.h>
#include <shellapi.h>

#include <atomic>
#include <chrono>
#include <cstring>
#include <deque>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <utility>

namespace synth::adapters::flat_server_page {
namespace {
namespace api = PRISMA_UI_FLAT_API;
using Clock = std::chrono::steady_clock;

// Must equal window.synthBrowserVersion in browser.js.
constexpr std::string_view page_version = "3";
// How long a queued page waits for the closing menu to release focus, and for the shell to load.
constexpr auto settle_timeout = std::chrono::seconds{2};
constexpr auto load_timeout = std::chrono::seconds{5};

api::ViewAPI views{};
api::InteropAPI interop{};
api::CoreAPI provider{};
api::ControllerAPI controller{};
HMODULE module{};

struct LegacyPrismaV1 {
    virtual PrismaView CreateView(const char* htmlPath, api::OnDomReadyCallback onDomReadyCallback) noexcept = 0;
};
LegacyPrismaV1* legacy_v1{};

PrismaView create_owned_view(const char* path, api::OnDomReadyCallback cb, api::ViewRole role) noexcept {
    PrismaView created = legacy_v1 ? legacy_v1->CreateView(path, cb) : views.CreateView(path, cb);
    if (created && controller.SetViewRole) controller.SetViewRole(created, role);
    return created;
}

// Resolve once, as flat_menu does. Never let SDK discovery select the VR provider.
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

// The checked base (scheme, host, optional port, plain path segments) and one of the fixed dashboard pages or
// allowlisted plugin web pages below its ui/ folder. browser.js checks the same rules before creating a frame.
bool frameable(const std::string& url) {
    return ui::is_frameable_server_page_url(url);
}

struct Pending {
    std::string url;
    core::RuntimeGeneration generation;
    Clock::time_point deadline;
};
std::optional<Pending> pending;

PrismaView view{};
std::string url;
core::RuntimeGeneration generation;
Clock::time_point deadline{};
std::uint64_t opening{};
bool shown{}, asked{}, js_error_logged{};

// Page callbacks may arrive off the game thread; they only leave a copied value here for the next pump.
std::mutex gate;
std::uint64_t listening{};
PrismaView active_view{};
std::optional<std::string> version;
std::deque<std::string> pending_commands;
bool csp_fallback_requested{};

void fallback(const std::string& target) {
    if (target.empty()) return;
    ShellExecuteA(nullptr, "open", target.c_str(), nullptr, nullptr, SW_SHOWNORMAL);
}

bool is_csp_frame_refusal(api::ConsoleMessageLevel level, std::string_view text) noexcept {
    if (level != api::ConsoleMessageLevel::Error) return false;
    if (text.find("Refused to frame") != std::string_view::npos) return true;
    return text.find("Refused to load") != std::string_view::npos &&
           (text.find("frame-src") != std::string_view::npos || text.find("child-src") != std::string_view::npos);
}

void on_console_message(PrismaView source, api::ConsoleMessageLevel level, const char* message) {
    try {
        if (!message || !*message) return;
        const std::string_view text{message, strnlen(message, 1024)};
        {
            std::scoped_lock lock{gate};
            if (!listening || source == 0 || source != active_view) return;
            if (is_csp_frame_refusal(level, text)) {
                csp_fallback_requested = true;
            }
        }
        if (level == api::ConsoleMessageLevel::Error) {
            REX::WARN("SYNTH browser console [error]: {}", text);
        } else if (level == api::ConsoleMessageLevel::Warning) {
            REX::WARN("SYNTH browser console [warn]: {}", text);
        } else {
            REX::INFO("SYNTH browser console: {}", text);
        }
    } catch (...) {}
}

// Starts one opening of the local shell. The remote page loads only once the shell answers with its version.
bool create() {
    const auto next_opening = ++opening;
    {
        std::scoped_lock lock{gate};
        listening = next_opening;
        active_view = 0;
        version.reset();
        pending_commands.clear();
        csp_fallback_requested = false;
    }
    const auto created = create_owned_view("SYNTH/browser.html", [](PrismaView) {}, api::ViewRole::kPanel);
    if (!created) {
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
    if (interop.RegisterConsoleCallback) {
        interop.RegisterConsoleCallback(view, on_console_message);
    }
    views.Hide(view);
    shown = asked = js_error_logged = false;
    deadline = Clock::now() + load_timeout;
    return true;
}
}  // namespace

bool request(std::string argUrl, core::RuntimeGeneration argGeneration) {
    if (!argGeneration.valid() || !available() || !frameable(argUrl)) return false;
    close();
    pending = Pending{std::move(argUrl), argGeneration, Clock::now() + settle_timeout};
    return true;
}

bool active() noexcept { return view != 0 || pending.has_value(); }

void close() noexcept {
    pending.reset();
    const auto old = std::exchange(view, 0);
    const auto was_shown = std::exchange(shown, false);
    const auto closed_opening = opening;
    ++opening;
    asked = false;
    js_error_logged = false;
    generation = {};
    {
        std::scoped_lock lock{gate};
        listening = 0;
        active_view = 0;
        version.reset();
        pending_commands.clear();
        csp_fallback_requested = false;
    }
    url.clear();
    if (old && module == GetModuleHandleW(L"PrismaUI_F4.dll") && views.IsValid(old)) {
        if (was_shown) {
            try {
                const auto closed_state = R"({"opening":")" + std::to_string(closed_opening) +
                    R"(","status":"closed","url":""})";
                interop.InteropCall(old, "synthBrowserSetState", closed_state.c_str());
            } catch (...) {}
        }
        if (controller.SetViewOwnsEscape) controller.SetViewOwnsEscape(old, false);
        if (views.HasFocus(old)) views.Unfocus(old);
        views.Hide(old);
        views.Destroy(old);
    }
}

const char* pump(core::RuntimeGeneration argGeneration, bool argBlocked) {
    try {
        if (pending && !view) {
            // A newer game drops the request silently. Wait while the closing menu still holds the keyboard.
            if (pending->generation != argGeneration) {
                close();
                return nullptr;
            }
            if (Clock::now() >= pending->deadline || argBlocked || !foreground()) {
                REX::INFO("SYNTH flat_server_page: pending request cancelled (blocked={} foreground={})",
                    argBlocked, foreground());
                close();
                return "SYNTH server page unavailable. Try again.";
            }
            if (!available()) {
                const auto target = std::move(pending->url);
                REX::WARN("SYNTH flat_server_page: PrismaUI unavailable; falling back to system browser");
                close();
                fallback(target);
                return "SYNTH opened the server page in your browser.";
            }
            if (flat_menu::active() || flat_plugins_view::active() || provider.HasAnyActiveFocus()) return nullptr;
            url = std::move(pending->url);
            generation = pending->generation;
            pending.reset();
            if (!create()) {
                const auto target = url;
                REX::WARN("SYNTH flat_server_page: CreateView failed for browser.html; falling back to system browser");
                close();
                fallback(target);
                return "SYNTH opened the server page in your browser.";
            }
            return nullptr;
        }
        if (!view) return nullptr;
        if (generation != argGeneration || argBlocked || !foreground() || !available() || !views.IsValid(view)) {
            if (shown) {
                REX::INFO("SYNTH flat_server_page: closing view (gen_match={} blocked={} foreground={} valid={})",
                    generation == argGeneration, argBlocked, foreground(), available() && views.IsValid(view));
            }
            close();
            return nullptr;
        }
        const auto health = views.GetViewHealth(view);
        if (!shown) {
            if ((GetAsyncKeyState(VK_ESCAPE) & 0x8000) != 0) {
                close();
                return nullptr;
            }
            // The shell failed to load or answer: PrismaUI cannot show it, so the system browser opens the page.
            if (health >= api::ViewHealth::kLoadFailed || Clock::now() >= deadline) {
                const auto target = url;
                REX::WARN("SYNTH flat_server_page: shell load failed (health={} timed_out={}); falling back to browser",
                    static_cast<int>(health), Clock::now() >= deadline);
                close();
                fallback(target);
                return "SYNTH opened the server page in your browser.";
            }
            if (health < api::ViewHealth::kDomReady) return nullptr;
            std::optional<std::string> answer;
            {
                std::scoped_lock lock{gate};
                answer = std::exchange(version, std::nullopt);
            }
            // An answer that came before this opening registered its listener may belong to an earlier opening.
            if (!answer || !asked) {
                if (!asked) {
                    asked = true;
                    interop.RegisterJSListener(view, "synthBrowserCommand", [](const char* text) {
                        try {
                            const auto size = text ? strnlen(text, 257) : 0;
                            std::scoped_lock lock{gate};
                            if (listening && size && size <= 256 && pending_commands.size() < 8) {
                                pending_commands.emplace_back(text, size);
                            }
                        } catch (...) {}
                    });
                    const auto probe = "String(" + std::to_string(opening) + ") + ':' + String(window.synthBrowserVersion)";
                    interop.Invoke(view, probe.c_str(), [](const char* text) {
                        try {
                            const auto size = text ? strnlen(text, 48) : 0;
                            std::scoped_lock lock{gate};
                            if (listening) version = std::string{text ? text : "", size};
                        } catch (...) {}
                    });
                }
                return nullptr;
            }
            const auto expected = std::to_string(opening) + ":" + std::string{page_version};
            if (*answer != expected && *answer != "\"" + expected + "\"") {
                const auto target = url;
                REX::WARN("SYNTH flat_server_page: browser shell version mismatch (got='{}' expected='{}'); falling back",
                    *answer, expected);
                close();
                fallback(target);
                return "SYNTH opened the server page in your browser.";
            }
            if (provider.HasAnyActiveFocus() || flat_menu::active() || flat_plugins_view::active()) {
                close();
                return "SYNTH server page unavailable. Try again.";
            }
            ui::theme::refresh();
            const auto hue = ui::theme::css();
            interop.InteropCall(view, "synthTheme", hue.c_str());
            views.Show(view);
            if (!views.Focus(view, false, false) || !views.HasFocus(view)) {
                REX::WARN("SYNTH flat_server_page: Focus() failed for browser.html");
                close();
                return "SYNTH server page unavailable. Try again.";
            }
            if (controller.SetViewOwnsEscape) controller.SetViewOwnsEscape(view, true);
            shown = true;
            // The URL passed frameable(): it carries no quote or backslash, so it is safe inside the JSON string.
            const auto state = R"({"opening":")" + std::to_string(opening) + R"(","status":"open","url":")" + url + R"("})";
            interop.InteropCall(view, "synthBrowserSetState", state.c_str());
            return nullptr;
        }
        const bool fatal_health = health == api::ViewHealth::kLoadFailed ||
            health == api::ViewHealth::kDomReadyTimeout || health == api::ViewHealth::kUnresponsive;
        if (health == api::ViewHealth::kJsError && !js_error_logged) {
            js_error_logged = true;
            REX::WARN("SYNTH flat_server_page: non-fatal JS error reported inside framed page (keeping view open)");
        }
        if (fatal_health || !views.HasFocus(view)) {
            REX::INFO("SYNTH flat_server_page: closing view (health={} has_focus={})",
                static_cast<int>(health), views.HasFocus(view));
            close();
            return nullptr;
        }
        std::deque<std::string> commands;
        bool csp_fallback = false;
        {
            std::scoped_lock lock{gate};
            commands.swap(pending_commands);
            csp_fallback = std::exchange(csp_fallback_requested, false);
        }
        const auto opening_str = std::to_string(opening);
        const auto fallback_cmd = R"({"action":"fallback","opening":")" + opening_str + R"("})";
        const auto close_cmd = R"({"action":"close","opening":")" + opening_str + R"("})";
        bool wants_fallback = csp_fallback;
        bool wants_close = false;
        for (const auto& received : commands) {
            if (received == fallback_cmd) wants_fallback = true;
            else if (received == close_cmd) wants_close = true;
        }
        if (wants_fallback) {
            const auto target = url;
            REX::WARN("SYNTH flat_server_page: CSP/frame refusal triggered system browser fallback (csp={})", csp_fallback);
            close();
            fallback(target);
            return "SYNTH opened the server page in your browser.";
        }
        // Only the local shell's confirmed Close of this opening closes the page.
        if (wants_close) close();
        return nullptr;
    } catch (...) {
        close();
        return "SYNTH server page unavailable. Try again.";
    }
}
}  // namespace synth::adapters::flat_server_page
#endif
