#include "fallout/vr/VrContextSources.h"
#include "fallout/commonlib_capture.hpp"
#include "core/vr_native_context.hpp"

#include <algorithm>
#include <array>
#include <chrono>
#include <utility>

namespace synth::adapters {

namespace {

bool bookTextMapped{};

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
    bookTextMapped = mapped(mappings, std::array<std::uint64_t, 16>{166230, 523613, 548587, 578487, 422985, 691815, 1573164,
        303410, 1376557, 1204430, 1390486, 507142, 345043, 343176, 652767, 1582181});
    core::vr_native_context::message_box.store(mapped(mappings, std::array<std::uint64_t, 2>{959572, 89563}));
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
    if (!opened || !candidate_ || ui->GetMenuOpen(RE::BSFixedString{"PipboyMenu"})) return {};
    auto* book = RE::TESForm::GetFormByID<RE::TESObjectBOOK>(std::exchange(candidate_, 0));
    // Paper notes are private and shared only on request; they never become a reading here.
    if (!book || book->HasKeywordString("ObjectTypeNote")) return {};
    RE::BSStringT<char> description;
    static_cast<RE::TESDescription*>(book)->GetDescription(description, book);
    core::ReadingEvent event;
    event.kind = book->HasKeywordString("ObjectTypeMagazine") ? core::ReadingKind::magazine : core::ReadingKind::book;
    event.form_id = book->GetFormID();
    event.origin_plugin = commonlib::origin_plugin(*book);
    event.title = core::bound_reading_title(RE::TESFullName::GetFullName(*book));
    auto bounded = core::bound_reading_text(description.c_str() ? std::string_view{description.c_str()} : std::string_view{});
    event.text = std::move(bounded.text);
    event.text_truncated = bounded.truncated && !event.text.empty();
    event.observed_at = argNow;
    event.serial = 1;  // Placeholder so valid() can judge the rest; the session stamps the real serial.
    if (!event.valid()) return {};
    event.serial = 0;
    return event;
}

RE::BSEventNotifyControl VrBookReads::ProcessEvent(const RE::TESActivateEvent& argEvent, RE::BSTEventSource<RE::TESActivateEvent>*) {
    if (std::this_thread::get_id() != thread_ || argEvent.actionRef.get() != RE::PlayerCharacter::GetSingleton())
        return RE::BSEventNotifyControl::kContinue;
    const auto* base = argEvent.objectActivated ? argEvent.objectActivated->GetObjectReference() : nullptr;
    // Activating anything else means an earlier book can no longer be what opens next.
    candidate_ = base && base->GetFormType() == RE::ENUM_FORM_ID::kBOOK ? base->GetFormID() : 0;
    if (candidate_) candidateAt_ = Clock::now();
    return RE::BSEventNotifyControl::kContinue;
}

}  // namespace synth::adapters
