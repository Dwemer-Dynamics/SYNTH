#include "fallout/vr/VrObservations.h"
#include "fallout/vr/VrJournal.h"
#include "fallout/commonlib_capture.hpp"
#include <variant>

namespace synth::adapters {

core::VrObservationQueue vrObservations;
std::atomic_bool vrObserverBound{};

// VM callbacks only copy primitives. Registration cannot grant a server capability.
bool bindVrObserver(RE::BSScript::IVirtualMachine& argVm) {
    const auto epoch = +[](std::monostate) { return vrObservations.epoch(); };
    const auto observe = +[](std::monostate, int argOwner, int argSignal, int argBook) {
        vrObservations.observe(argOwner, argSignal, static_cast<std::uint32_t>(argBook));
    };
    const bool bound = argVm.BindNativeMethod(new RE::BSScript::NativeFunction(
        "SYNTHVRObservations", "ObservationEpoch", epoch, false)) &&
        argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHVRObservations", "Observe", observe, false));
    const auto journalEpoch = +[](std::monostate) { return vrJournal.epoch(); };
    const auto target = +[](std::monostate, int ticket, int slot) { return vrJournal.target(ticket, slot); };
    const auto visible = +[](std::monostate, int ticket, int id, int stage, int item) {
        vrJournal.observe(ticket, static_cast<std::uint32_t>(id), stage, item);
    };
    const auto sample = +[](std::monostate, int ticket, int id, int stage, bool active, int a, int b, int c, int d) {
        vrJournal.sample(ticket, static_cast<std::uint32_t>(id), stage, active, {a, b, c, d});
    };
    const auto sample8 = +[](std::monostate, int ticket, int id, int stage, bool active,
                             int a, int b, int c, int d, int e, int f, int g, int h) {
        vrJournal.sample8(ticket, static_cast<std::uint32_t>(id), stage, active, {a, b, c, d, e, f, g, h});
    };
    vrJournalBound.store(bound && argVm.BindNativeMethod(new RE::BSScript::NativeFunction(
        "SYNTHVRObservations", "JournalEpoch", journalEpoch, false)) &&
        argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHVRObservations", "JournalTarget", target, false)) &&
        argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHVRObservations", "VisibleQuest", visible, false)) &&
        argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHVRObservations", "JournalSample", sample, false)));
    // An older script can bind the original methods without declaring the wider sample.
    if (vrJournalBound.load()) {
        (void)argVm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHVRObservations", "JournalSample8", sample8, false));
    }
    vrObserverBound.store(bound);
    return bound;
}

// Re-resolve the exact base on the game thread. Only perk magazines have a public title here.
std::optional<core::ReadingEvent> vrMagazine(const core::VrObservationQueue::Sample& argSample) {
    auto* book = RE::TESForm::GetFormByID<RE::TESObjectBOOK>(argSample.book);
    if (!book || !book->HasKeywordString("PerkMagKeyword")) return {};
    const auto* title = book->TESFullName::GetFullName();
    if (!title || std::string_view{title}.starts_with("<ID=")) return {};
    core::ReadingEvent event;
    event.kind = core::ReadingKind::magazine;
    event.form_id = argSample.book;
    event.origin_plugin = commonlib::origin_plugin(*book);
    event.title = core::bound_reading_title(title);
    event.observed_at = argSample.at;
    return event;
}

} // namespace synth::adapters
