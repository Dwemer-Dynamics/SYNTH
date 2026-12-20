#include "fallout/vr/VrWorldEvents.h"
#include "fallout/commonlib_capture.hpp"

namespace synth::adapters {

bool VrWorldEvents::install() {
    if (checked_) return installed_;
    checked_ = true;
    const REL::Offset2ID mappings{};
    // Events.h source getters, UI menu lock, TESForms.h form map, lock and plugin getter.
    for (const auto id : {166230u, 678665u, 578487u, 422985u, 691815u, 1376557u}) {
        if (!std::ranges::any_of(mappings, [id](const auto& entry) { return entry.id == id && entry.offset != 0; }))
            return false;
    }
    auto* activation = RE::TESActivateEvent::GetEventSource();
    auto* furniture = RE::TESFurnitureEvent::GetEventSource();
    if (!activation || !furniture) return false;
    thread_ = std::this_thread::get_id();
    activation->RegisterSink(this);
    furniture->RegisterSink(this);
    installed_ = true;
    return true;
}

void VrWorldEvents::reset() {
    armed_ = false;
    count_ = 0;
    recent_.clear();
}

bool VrWorldEvents::arm(bool argEnabled, bool argDetails) {
    if (installed_ && argEnabled) {
        const auto* ui = RE::UI::GetSingleton();
        argEnabled = ui && !ui->GetMenuOpen(RE::BSFixedString{"WorkshopMenu"});
    }
    armed_ = installed_ && argEnabled;
    details_ = argDetails;
    if (!armed_) count_ = 0;
    return armed_;
}

std::vector<core::WorldEvent> VrWorldEvents::take(Clock::time_point argNow) {
    using namespace std::chrono_literals;
    std::vector<core::WorldEvent> events;
    if (!count_) return events;
    const auto [forms, lock] = RE::TESForm::GetAllForms();
    commonlib::TryReadLock guard{lock.get()};
    if (!forms || !guard.owns_lock()) return events;
    const auto observations = pending_;
    const auto count = std::exchange(count_, 0);
    std::erase_if(recent_, [argNow](const auto& entry) { return argNow < entry.second || argNow - entry.second >= 30s; });
    for (std::size_t i = 0; i < count; ++i) {
        const auto& value = observations[i];
        if (argNow < value.time || argNow - value.time > 2s || recent_.contains(value.base) ||
            recent_.size() + events.size() >= 128 || (value.kind == Kind::object_activated && !details_)) continue;
        const auto found = forms->find(value.base);
        const auto* base = found != forms->end() ? found->second : nullptr;
        if (!base || base->GetFormID() != value.base || base->GetFormType() != type(value.kind)) continue;
        core::WorldForm object{value.base, commonlib::origin_plugin(*base),
            core::bound_reading_title(RE::TESFullName::GetFullName(*base, true))};
        if (!object.valid()) continue;
        core::WorldEvent event;
        event.kind = value.kind;
        event.object = std::move(object);
        event.observed_at = value.time;
        events.push_back(std::move(event));
    }
    return events;
}

void VrWorldEvents::admitted(const std::vector<core::WorldEvent>& argEvents) {
    for (const auto& event : argEvents) recent_[event.object->form_id] = event.observed_at;
}

RE::ENUM_FORM_ID VrWorldEvents::type(Kind argKind) {
    return argKind == Kind::object_activated ? RE::ENUM_FORM_ID::kACTI : RE::ENUM_FORM_ID::kFURN;
}

void VrWorldEvents::record(const RE::TESObjectREFR* argActor, const RE::TESObjectREFR* argTarget, Kind argKind) {
    if (std::this_thread::get_id() != thread_ || !armed_ || !argActor || !argTarget ||
        (argKind == Kind::object_activated && !details_) || count_ == pending_.size() ||
        argActor != RE::PlayerCharacter::GetSingleton() || argActor->GetFormID() != 0x14) return;
    const auto* base = argTarget->GetObjectReference();
    if (!base || base->GetFormType() != type(argKind)) return;
    const auto id = base->GetFormID();
    if (!id || (id >> 24) == 0xff) return;
    for (std::size_t i = 0; i < count_; ++i) if (pending_[i].base == id) return;
    pending_[count_++] = {id, argKind, Clock::now()};
}

RE::BSEventNotifyControl VrWorldEvents::ProcessEvent(const RE::TESActivateEvent& argEvent, RE::BSTEventSource<RE::TESActivateEvent>*) {
    record(argEvent.actionRef.get(), argEvent.objectActivated.get(), Kind::object_activated);
    return RE::BSEventNotifyControl::kContinue;
}

RE::BSEventNotifyControl VrWorldEvents::ProcessEvent(const RE::TESFurnitureEvent& argEvent, RE::BSTEventSource<RE::TESFurnitureEvent>*) {
    if (argEvent.IsEnter()) record(argEvent.actor.get(), argEvent.targetFurniture.get(), Kind::furniture_used);
    return RE::BSEventNotifyControl::kContinue;
}

}  // namespace synth::adapters
