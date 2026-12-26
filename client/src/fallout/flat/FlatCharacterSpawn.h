// Flat Fallout 4 Create Character placement (game RPC character.spawn). The actor is placed by the game's own Papyrus
// PlaceAtMe in one original SYNTHWait function, from a SYNTH.esp Create Character base (client/plugin/build_gameplay.py) that
// takes only Traits from its Fallout4.esm face donor; no engine address is used for the placement. The second step names the
// actor, gives the recipe's Fallout4.esm items and asks SYNTH to register it. VR does not include this file and never offers
// the method.

#pragma once

#include "features/npcs/CharacterPlacement.h"

#include <cstdint>
#include <optional>

namespace RE::BSScript {
    class IVirtualMachine;
}

namespace synth {

    class FlatCharacterSpawn {
    public:
        // Game thread: whether SYNTH.esp carries the Create Character bases (the first one resolves).
        static bool available();

        // Registers the ticket guard and the answer of SYNTHWait.CreateCharacterAtMarker.
        static bool bind(RE::BSScript::IVirtualMachine& argVm);

        // Game thread. Checks the load, the player, the base and the items, then answers an actor this load already placed for
        // the creation key, or queues the script call and answers its ticket, or refuses.
        static CharacterPlacement::Start start(const CharacterPlacement::Request& argRequest);

        // Game thread, after the script placed argActor: verifies start location, names it, gives the items, and sets
        // disposition once per placement. On retry, returns the first placement's cached complete flag.
        static std::optional<CharacterPlacement::Receipt> finish(const CharacterPlacement::Request& argRequest, std::uint32_t argActor,
                                                                 bool argRepeated);

        // Game thread: revalidate the destination after disposition and start travel if still safe.
        static std::optional<std::string> startTravel(std::uint32_t argActor, const CharacterPlacement::LocationTarget& argTarget);

    private:
        static std::optional<std::string> applyDisposition(std::uint32_t argActor, CharacterPlacement::Disposition argDisposition);
    };

}
