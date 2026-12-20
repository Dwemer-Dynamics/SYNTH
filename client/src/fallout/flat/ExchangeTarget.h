#pragma once

#include "client/menu_panels.hpp"
#include "integration/prompt_target.hpp"

namespace synth::adapters::flat_menu {

// The page cannot supply an actor ID. Match the frozen recipient, exact publication and current scene.
template<class Receipt>
bool exchangeTarget(const Receipt& receipt, const integration::PromptTarget& target, const core::RuntimeSnapshot& scene) {
    using Panels = client::MenuPanels<Receipt>;
    const auto& player = scene.player();
    const auto& actors = scene.actors();
    if (!Panels::matches(receipt, scene) || !receipt->target || target.session.is_cancelled() ||
        target.session.generation() != scene.generation() || scene.variant() != core::RuntimeVariant::flat ||
        !target.form_id || !target.base_form_id || target.form_id == 0x14 || !target.runtime_id.empty() ||
        target.playthrough_id != receipt->playthrough_id || receipt->target->first != core::runtime_form_text(target.form_id) ||
        receipt->target->second != target.origin_plugin || target.display_name.find_first_not_of(" \t\r\n") == std::string::npos ||
        target.display_name == "Unknown" || target.display_name == "unknown" ||
        !Panels::placed(receipt, {target.form_id, target.base_form_id, target.origin_plugin, target.base_origin_plugin, {}}) ||
        player.form_id() != 0x14 || player.origin_plugin() != "Fallout4.esm" || !player.alive() || player.disabled() ||
        player.in_combat() || std::ranges::count(actors, target.form_id, &core::ActorSnapshot::form_id) != 1) return false;
    const auto& actor = *std::ranges::find(actors, target.form_id, &core::ActorSnapshot::form_id);
    const auto from = player.position(), to = actor.position();
    return target.matches(actor) && actor.name() == target.display_name && actor.alive() && !actor.disabled() &&
        !actor.hostile_to_player() && !actor.in_combat() && std::hypot(from.x - to.x, from.y - to.y, from.z - to.z) <= 512.0;
}

}  // namespace synth::adapters::flat_menu
