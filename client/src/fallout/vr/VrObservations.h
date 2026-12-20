#pragma once

#include "fallout/vr/VrObservationQueue.h"
#include <RE/Fallout.h>
#include <atomic>

namespace synth::adapters {

extern core::VrObservationQueue vrObservations;
inline std::atomic_bool vrJournalBound{};
extern std::atomic_bool vrObserverBound;

// VM callbacks only copy primitives. Registration cannot grant a server capability.
bool bindVrObserver(RE::BSScript::IVirtualMachine& argVm);
std::optional<core::ReadingEvent> vrMagazine(const core::VrObservationQueue::Sample& argSample);

} // namespace synth::adapters
