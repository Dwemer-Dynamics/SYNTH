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
#include <mutex>
#include <optional>
#include <regex>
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
bool shown{}, asked{};

// Page callbacks may arrive off the game thread; they only leave a copied value here for the next pump.
std::mutex gate;
std::uint64_t listening{};
std::optional<std::string> version, command;
bool csp_fallback_requested{};

void fallback(const std::string& target) {
    ShellExecuteA(nullptr, "open", target.c_str(), nullptr, nullptr, SW_SHOWNORMAL);
}

void on_console_message(PrismaView, api::ConsoleMessageLevel level, const char* message) {
    if (!message || !*message) return;
    const std::string_view text{message, strnlen(message, 1024)};
    if (level == api::ConsoleMessageLevel::Error) {
        REX::WARN("SYNTH browser console [error]: {}", text);
    } else if (level == api::ConsoleMessageLevel::Warning) {
        REX::WARN("SYNTH browser console [warn]: {}", text);
    } else {
        REX::INFO("SYNTH browser console: {}", text);
    }
    if (text.find("Refused to frame") != std::string_view::npos ||
        text.find("frame-src") != std::string_view::npos) {
        std::scoped_lock lock{gate};
        if (listening) csp_fallback_requested = true;
    }
}

// Starts one opening of the local shell. The remote page loads only once the shell answers with its version.
bool create() {
    {
        std::scoped_lock lock{gate};
        listening = ++opening;
        version.reset();
        command.reset();
        csp_fallback_requested = false;
    }
    view = create_owned_view("SYNTH/browser.html", [](PrismaView) {}, api::ViewRole::kPanel);
    if (!view) return false;
    if (interop.RegisterConsoleCallback) {
        interop.RegisterConsoleCallback(view, on_console_message);
    }
    views.Hide(view);
    shown = asked = false;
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
    {
        std::scoped_lock lock{gate};
        listening = 0;
        version.reset();
        command.reset();
        csp_fallback_requested = false;
    }
    url.clear();
    shown = false;
    if (old && module == GetModuleHandleW(L"PrismaUI_F4.dll") && views.IsValid(old)) {
        if (controller.SetViewOwnsEscape) controller.SetViewOwnsEscape(old, false);
        if (views.HasFocus(old)) views.Unfocus(old);
        views.Hide(old);
        views.Destroy(old);
    }
}

const char* pump(core::RuntimeGeneration argGeneration, bool argBlocked) {
    if (pending && !view) {
        // A newer game drops the request silently. Wait while the closing menu still holds the keyboard.
        if (pending->generation != argGeneration) {
            close();
            return nullptr;
        }
        if (Clock::now() >= pending->deadline || argBlocked || !foreground()) {
            close();
            return "SYNTH server page unavailable. Try again.";
        }
        if (!available()) {
            const auto target = std::move(pending->url);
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
            close();
            fallback(target);
            return "SYNTH opened the server page in your browser.";
        }
        return nullptr;
    }
    if (!view) return nullptr;
    if (generation != argGeneration || argBlocked || !foreground() || !available() || !views.IsValid(view)) {
        close();
        return nullptr;
    }
    const auto health = views.GetViewHealth(view);
    if (!shown) {
        // The shell failed to load or answer: PrismaUI cannot show it, so the system browser opens the page.
        if (health >= api::ViewHealth::kLoadFailed || Clock::now() >= deadline) {
            const auto target = url;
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
                    const auto size = text ? strnlen(text, 257) : 0;
                    std::scoped_lock lock{gate};
                    if (listening && size && size <= 256) command = std::string{text, size};
                });
                interop.Invoke(view, "String(window.synthBrowserVersion)", [](const char* text) {
                    const auto size = text ? strnlen(text, 17) : 0;
                    std::scoped_lock lock{gate};
                    if (listening) version = std::string{text ? text : "", size};
                });
            }
            return nullptr;
        }
        if (*answer != page_version && *answer != "\"" + std::string{page_version} + "\"") {
            const auto target = url;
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
    if (health >= api::ViewHealth::kLoadFailed || !views.HasFocus(view)) {
        close();
        return nullptr;
    }
    std::optional<std::string> received;
    bool csp_fallback = false;
    {
        std::scoped_lock lock{gate};
        received = std::exchange(command, std::nullopt);
        csp_fallback = std::exchange(csp_fallback_requested, false);
    }
    const auto opening_str = std::to_string(opening);
    if (csp_fallback || (received && *received == R"({"action":"fallback","opening":")" + opening_str + R"("})")) {
        const auto target = url;
        close();
        fallback(target);
        return "SYNTH opened the server page in your browser.";
    }
    // Only the local shell's confirmed Close of this opening closes the page.
    if (received && *received == R"({"action":"close","opening":")" + opening_str + R"("})") close();
    return nullptr;
}
}  // namespace synth::adapters::flat_server_page
#endif
