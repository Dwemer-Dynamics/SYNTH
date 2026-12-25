#include "fallout/vr/VrContextSources.h"
#include "fallout/commonlib_capture.hpp"
#include "fallout/holotape_reading.hpp"
#include "core/vr_native_context.hpp"

#include <algorithm>
#include <array>
#include <chrono>
#include <cstdint>
#include <string>
#include <string_view>
#include <utility>

namespace synth::adapters {

namespace {

bool bookTextMapped{};

// BGSTerminal::MenuItem::flags low-3-bit item kind values (matches Fallout 4 TERM record / CommonLibF4).
constexpr std::uint8_t kTerminalMenuFlagMask = 0x07u;
constexpr std::uint8_t kTerminalMenuFlagText = 0x03u;
constexpr std::uint8_t kTerminalMenuFlagHolotape = 0x05u;

// Whether the loaded VR Address Library maps every ID.
template <std::size_t N>
bool mapped(const REL::Offset2ID& argMappings, const std::array<std::uint64_t, N>& argIds) {
    return std::ranges::all_of(argIds, [&](std::uint64_t id) {
        return std::ranges::any_of(argMappings, [id](const auto& entry) { return entry.id == id && entry.offset != 0; });
    });
}

}  // namespace

void checkVrContextSources() {
    const REL::Offset2ID mappings{};
    bookTextMapped = mapped(mappings, std::array<std::uint64_t, 18>{
        166230u, 523613u, 548587u, 578487u, 422985u, 691815u, 1573164u, 303410u, 1376557u,
        1204430u, 1390486u, 507142u, 345043u, 343176u, 652767u, 1582181u, 226372u, 1372435u});
    core::vr_native_context::message_box.store(mapped(mappings, std::array<std::uint64_t, 2>{959572u, 89563u}));
}

bool VrBookReads::install() {
    if (installed_) return true;
    if (!bookTextMapped) return false;
    auto* source = RE::TESActivateEvent::GetEventSource();
    if (!source) return false;
    thread_ = std::this_thread::get_id();
    source->RegisterSink(this);
    installed_ = true;
    core::vr_native_context::book_text.store(true);
    return true;
}

void VrBookReads::reset() {
    candidate_ = 0;
    open_ = false;
    terminal_open_ = false;
    terminal_mode_ = -1;
    terminal_key_.clear();
    holotapes_.reset();
}

std::string VrBookReads::text_of(const RE::BGSLocalizedString& value) {
    const std::string_view text{value};
    // An unresolved localization placeholder is not the text the player sees.
    return text.starts_with("<ID=") ? std::string{} : std::string{text};
}

std::string VrBookReads::terminal_screen_text(const RE::BGSTerminal& terminal) {
    std::string combined;
    const auto append_part = [&](std::string_view part) {
        if (part.empty()) return;
        if (!combined.empty()) combined.append("\n");
        combined.append(part);
    };
    append_part(text_of(terminal.headerTextOverride));
    append_part(text_of(terminal.welcomeText));
    for (const auto& body : terminal.bodyTextItems) append_part(text_of(body.itemText));
    return combined;
}

std::optional<core::ReadingEvent> VrBookReads::make_reading(core::ReadingKind kind, const RE::TESForm& form,
                                                            std::string_view title, std::string_view raw_text,
                                                            Clock::time_point argNow) {
    core::ReadingEvent event;
    event.kind = kind;
    event.form_id = form.GetFormID();
    event.origin_plugin = commonlib::origin_plugin(form);
    event.title = core::bound_reading_title(title);
    auto bounded = core::bound_reading_text(raw_text);
    event.text = std::move(bounded.text);
    event.text_truncated = bounded.truncated && !event.text.empty();
    event.observed_at = argNow;
    event.serial = 1;  // Placeholder so valid() can judge the rest; the session stamps the real serial.
    if (!event.valid()) return std::nullopt;
    event.serial = 0;
    return event;
}

std::optional<core::ReadingEvent> VrBookReads::poll_terminal(RE::UI& ui, Clock::time_point argNow) {
    if (!ui.GetMenuOpen(RE::BSFixedString{"TerminalMenu"})) {
        terminal_open_ = false;
        terminal_mode_ = -1;
        terminal_key_.clear();
        return std::nullopt;
    }
    auto menu = ui.GetMenu<RE::TerminalMenu>();
    if (!menu || menu->history.empty()) return std::nullopt;
    const auto mode = static_cast<int>(menu->mode.get());
    const RE::BGSTerminal* terminal = menu->history.back();
    if (!terminal) return std::nullopt;
    const bool entered = !terminal_open_ || mode != terminal_mode_;
    terminal_open_ = true;
    terminal_mode_ = mode;

    if (mode == static_cast<int>(RE::TerminalMenu::Mode::kList)) {
        const auto key = std::to_string(terminal->GetFormID()) + ":list";
        if (key == terminal_key_) return std::nullopt;
        const auto screen = terminal_screen_text(*terminal);
        if (screen.empty()) return std::nullopt;
        terminal_key_ = key;
        const auto header = text_of(terminal->headerTextOverride);
        const auto title = !header.empty() ? std::string_view{header} : RE::TESFullName::GetFullName(*terminal, true);
        return make_reading(core::ReadingKind::terminal, *terminal, title, screen, argNow);
    }

    const bool is_text = mode == static_cast<int>(RE::TerminalMenu::Mode::kText);
    const bool is_holotape = mode == static_cast<int>(RE::TerminalMenu::Mode::kHolotape);
    if ((!is_text && !is_holotape) || !entered) return std::nullopt;

    // Resolve the chosen BGSTerminal::MenuItem through the menu's lastSelectionMap.
    const RE::BGSTerminal::MenuItem* chosen = nullptr;
    const std::uint8_t wanted_flag = is_text ? kTerminalMenuFlagText : kTerminalMenuFlagHolotape;
    for (const auto& pair : menu->lastSelectionMap) {
        if (pair.first != static_cast<const void*>(terminal) || pair.second >= menu->menuItemList.size()) continue;
        const auto* item = static_cast<const RE::BGSTerminal::MenuItem*>(menu->menuItemList[pair.second].menuItem);
        if (item && (static_cast<std::uint8_t>(item->flags) & kTerminalMenuFlagMask) == wanted_flag) {
            chosen = item;
            break;
        }
    }
    if (!chosen) return std::nullopt;

    const auto title = text_of(chosen->itemText);
    const auto key = std::to_string(terminal->GetFormID()) + ":" + title + ":" + std::to_string(mode);
    if (key == terminal_key_) return std::nullopt;
    terminal_key_ = key;

    if (is_holotape) {
        auto* note = chosen->selectionResult.holotape;
        if (!note) return std::nullopt;
        return make_reading(core::ReadingKind::holotape, *note, RE::TESFullName::GetFullName(*note, true),
                            holotape_reading::transcript(*note), argNow);
    }

    const auto* display = chosen->selectionResult.displayText;
    if (!display) return std::nullopt;
    const auto body = text_of(*display);
    const auto entry_title = !title.empty() ? std::string_view{title} : RE::TESFullName::GetFullName(*terminal, true);
    return make_reading(core::ReadingKind::terminal, *terminal, entry_title, body, argNow);
}

std::optional<core::ReadingEvent> VrBookReads::poll(Clock::time_point argNow) {
    using namespace std::chrono_literals;
    auto* ui = RE::UI::GetSingleton();
    if (!installed_ || !ui) return {};
    const bool open = ui->GetMenuOpen(RE::BSFixedString{"BookMenu"});
    const bool opened = open && !open_;
    open_ = open;
    // An activation no book menu claimed in time cannot be what opens later.
    if (candidate_ && (argNow < candidateAt_ || argNow - candidateAt_ > 3s)) candidate_ = 0;
    if (opened && candidate_ && !ui->GetMenuOpen(RE::BSFixedString{"PipboyMenu"})) {
        auto* book = RE::TESForm::GetFormByID<RE::TESObjectBOOK>(std::exchange(candidate_, 0));
        // Paper notes are private and shared only on request; they never become a reading here.
        if (book && !book->HasKeywordString("ObjectTypeNote")) {
            RE::BSStringT<char> description;
            static_cast<RE::TESDescription*>(book)->GetDescription(description, book);
            const auto kind = book->HasKeywordString("ObjectTypeMagazine")
                ? core::ReadingKind::magazine : core::ReadingKind::book;
            const auto body = description.c_str() ? std::string_view{description.c_str()} : std::string_view{};
            if (auto reading = make_reading(kind, *book, RE::TESFullName::GetFullName(*book, true), body, argNow))
                return reading;
        }
    }
    auto reading = poll_terminal(*ui, argNow);
    // Always polled so its state stays current; a start in the same pump as another reading is dropped.
    auto* played = holotapes_.poll(ui->GetMenuOpen(RE::BSFixedString{"TerminalMenu"}));
    if (!reading && played)
        reading = make_reading(core::ReadingKind::holotape, *played, RE::TESFullName::GetFullName(*played, true),
                               holotape_reading::transcript(*played), argNow);
    return reading;
}

RE::BSEventNotifyControl VrBookReads::ProcessEvent(const RE::TESActivateEvent& argEvent,
                                                   RE::BSTEventSource<RE::TESActivateEvent>*) {
    if (std::this_thread::get_id() != thread_ || argEvent.actionRef.get() != RE::PlayerCharacter::GetSingleton())
        return RE::BSEventNotifyControl::kContinue;
    const auto* base = argEvent.objectActivated ? argEvent.objectActivated->GetObjectReference() : nullptr;
    // Activating anything else means an earlier book can no longer be what opens next.
    candidate_ = base && base->GetFormType() == RE::ENUM_FORM_ID::kBOOK ? base->GetFormID() : 0;
    if (candidate_) candidateAt_ = Clock::now();
    return RE::BSEventNotifyControl::kContinue;
}

}  // namespace synth::adapters
