#pragma once
#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include <cstdint>
#include <string>

namespace synth::integration {
// Copied prompt identity and session liveness only; no actor, runtime, UI or session object is retained.
struct PromptTarget final {
    core::CancellationToken session;
    std::uint32_t form_id{}, base_form_id{};
    std::string origin_plugin, base_origin_plugin, playthrough_id, display_name;
    bool manual_chat{};
    std::string conversation_mode;
    std::uint64_t conversation_model_slot{1};
    bool nearby_conversation{};

    // Names and poses may change; a retained recipient must keep its full canonical identity.
    [[nodiscard]] bool matches(const core::ActorSnapshot& actor) const noexcept {
        return actor.form_id() == form_id && actor.base_form_id() == base_form_id &&
            actor.origin_plugin() == origin_plugin && actor.base_origin_plugin() == base_origin_plugin &&
            actor.playthrough_id() == playthrough_id;
    }

    // Keep display-only facts after the positional identity and routing fields.
    bool activation_confirmed{};  // Sampled when the draft opens.
    // Chosen by the nearest-NPC fallback when the draft or recording opened, never by the crosshair, ray, gaze or a
    // recipient the player picked. Only such a target may be replaced by an opening name address.
    bool nearest_fallback{};
    std::uint64_t joining{}; // A new choice of the same actor is a different membership.
    std::string runtime_id{};
    bool automatic{}; // Scene Auto explicitly releases the opening direct target.
};
}
