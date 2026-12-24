#include "fallout/flat/flat_server_page.hpp"

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
#include "fallout/flat/flat_menu.hpp"
#include <PrismaUI_F4_Modern_API.h>
#include <shellapi.h>

#include <chrono>
#include <cstring>
#include <mutex>
#include <optional>
#include <regex>
#include <utility>

namespace synth::adapters::flat_server_page {
namespace {
namespace api = PRISMA_UI_FLAT_API;
using Clock = std::chrono::steady_clock;

// Must equal window.synthBrowserVersion in browser.js.
constexpr std::string_view page_version = "1";
// How long a queued page waits for the closing menu to release focus, and for the shell to load.
constexpr auto settle_timeout = std::chrono::seconds{2};
constexpr auto load_timeout = std::chrono::seconds{5};

api::ViewAPI views{};
api::InteropAPI interop{};
api::CoreAPI provider{};
HMODULE module{};

// Resolve once, as flat_menu does. Never let SDK discovery select the VR provider.
bool available() noexcept {
    static const bool discovered = [] {
        module = GetModuleHandleW(L"PrismaUI_F4.dll");
        return module && api::Discover<api::ApiFeature::Core>(api::CoreApiVersion, provider) &&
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

// The checked base (scheme, host, optional port, plain path segments) and one of the fixed dashboard pages below
// its ui/ folder, as PluginSession builds them. browser.js checks the same list again before it creates a frame.
bool frameable(const std::string& url) {
    if (url.size() > 4096) return false;
    static const std::regex address(
        R"(^https?://([A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*|\[[A-Fa-f0-9:]+\])(:([0-9]{1,5}))?((/[A-Za-z0-9_.-]+)*)/ui/(.*)$)");
    static const std::regex page(
        R"(^(|\?section=roleplay&tab=backgroundlife(&bgl_tab=history)?|)"
        R"(\?section=roleplay&tab=diaries#narrator(/[A-Za-z0-9][A-Za-z0-9._:-]{0,127}){0,2}|)"
        R"(configuration\?tab=(narration|prompts|settings|npc|serverplugins)|)"
        R"(configuration\?tab=settings&settings_tab=global-connectors|configuration\?tab=player#player-character|)"
        R"(configuration\?tab=profiles(&profile=[1-9][0-9]{0,19})?|)"
        R"(configuration\?tab=npc&actor=(0x[0-9A-F]{8}|local-[0-9a-f]{6})&playthrough=[A-Za-z0-9][A-Za-z0-9._:-]{0,127}&)"
        R"((runtime=[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|plugin=(%[0-9A-F]{2}){0,512}))$)");
    std::smatch match;
    if (!std::regex_match(url, match, address) || !std::regex_match(match[7].first, match[7].second, page)) return false;
    if (match[4].matched) {
        const auto port = std::stoul(match[4].str());
        if (port == 0 || port > 65535) return false;
    }
    const auto path = match[5].str() + "/";
    return path.find("/./") == std::string::npos && path.find("/../") == std::string::npos;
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

void fallback(const std::string& target) {
    ShellExecuteA(nullptr, "open", target.c_str(), nullptr, nullptr, SW_SHOWNORMAL);
}

// Starts one opening of the local shell. The remote page loads only once the shell answers with its version.
bool create() {
    {
        std::scoped_lock lock{gate};
        listening = ++opening;
        version.reset();
        command.reset();
    }
    view = views.CreateView("SYNTH/browser.html", [](PrismaView) {});
    if (!view) return false;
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
    }
    url.clear();
    shown = false;
    if (old && module == GetModuleHandleW(L"PrismaUI_F4.dll") && views.IsValid(old)) {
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
        if (flat_menu::active() || provider.HasAnyActiveFocus()) return nullptr;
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
        if (provider.HasAnyActiveFocus() || flat_menu::active()) {
            close();
            return "SYNTH server page unavailable. Try again.";
        }
        views.Show(view);
        if (!views.Focus(view, false, false) || !views.HasFocus(view)) {
            close();
            return "SYNTH server page unavailable. Try again.";
        }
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
    {
        std::scoped_lock lock{gate};
        received = std::exchange(command, std::nullopt);
    }
    // Only the local shell's confirmed Close of this opening closes the page.
    if (received && *received == R"({"action":"close","opening":")" + std::to_string(opening) + R"("})") close();
    return nullptr;
}
}  // namespace synth::adapters::flat_server_page
#endif
