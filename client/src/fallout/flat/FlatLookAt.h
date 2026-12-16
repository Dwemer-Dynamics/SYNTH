// Flat Fallout 4 head tracking for SYNTH speech: performs HeadTracking's commands with the game's own
// Papyrus Actor.SetLookAt and Actor.ClearLookAt, through original SYNTHWait functions. No engine address
// is used. VR does not include this file; its lane keeps the one-shot facing only.

#pragma once

#include "features/speech/HeadTracking.h"

namespace RE::BSScript {
    class IVirtualMachine;
}

namespace synth {

    class FlatLookAt {
    public:
        // Registers the token guards and clear acknowledgement for SYNTHWait.
        static bool bind(RE::BSScript::IVirtualMachine& argVm);

        // Game thread. Verifies the actor (and the target of a look-at) is still the exact one SYNTH copied,
        // then queues the script call. A load probe only verifies identity and 3D.
        static HeadTracking::Result apply(const HeadTracking::Command& argCommand);
    };

}
