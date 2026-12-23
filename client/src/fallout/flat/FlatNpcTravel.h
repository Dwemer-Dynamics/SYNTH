// Flat Fallout 4 NPC editor moves and lines (game RPC npc.travel and npc.say). Moves run through the game's own Papyrus
// ObjectReference.MoveTo and PlaceAtMe in one original SYNTHWait function; no engine address is used. A line goes to the
// existing exact-speech queue (the same one SYNTHNative.SpeakExact fills) from plugin_entry, which owns that queue. VR does
// not include this file and never offers either method.

#pragma once

#include "features/npcs/NpcTravel.h"

#include <optional>

namespace RE {
    class Actor;
}

namespace RE::BSScript {
    class IVirtualMachine;
}

namespace synth {

    class FlatNpcTravel {
    public:
        // Registers the ticket guard and the answer of SYNTHWait.TravelByFormIds.
        static bool bind(RE::BSScript::IVirtualMachine& argVm);

        // Game thread. Checks the player and the NPC, then queues the script call. Nothing when the NPC does not belong to
        // this playthrough or is not the named actor; an outcome when the move is refused at once; otherwise the ticket.
        static std::optional<NpcTravel::Start> start(const NpcTravel::Request& argRequest);

        // Game thread. The live NPC that may say a line now: the named actor of this playthrough, loaded, alive and enabled.
        static RE::Actor* speaker(const NpcTravel::Request& argRequest);

        // Game thread. The runtime form id of a Settings placement ("0x" plus eight hex digits, or "local-" plus six hex
        // digits in the plugin), or zero when the plugin is not loaded.
        static std::uint32_t placedForm(std::string_view argActor, std::string_view argPlugin);
    };

}
