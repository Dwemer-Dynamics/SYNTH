// Keep a read-only directory of the actors authorized for one flat menu opening.
#pragma once

#include "client/menu_bridge_codec.hpp"
#include "client/menu_panels.hpp"
#include "integration/prompt_target.hpp"

#include <charconv>
#include <optional>

namespace synth::client {

// A read-only copy of names already displayed by this wheel. Never resolve an actor from DOM input.
template<class Receipt>
class NpcDirectory {
    Receipt owner;
    json::Value::Array names;
    struct Placement { std::string form_id, origin_plugin, playthrough_id; };
    std::vector<Placement> placements;
    std::uint64_t request{};

    // Echo only the opening, generation and request that own this view.
    json::Value::Object envelope(std::uint64_t argOpening, std::uint64_t argGeneration, std::uint64_t argId) const {
        return {{"type", "settings.npcs.v1"}, {"opening", std::to_string(argOpening)},
                {"generation", std::to_string(argGeneration)}, {"request", argId}};
    }

public:
    // Recheck the frozen identities against the scene captured when leaving the wheel.
    void capture(const Receipt& argReceipt, const core::RuntimeSnapshot& argScene,
                 const std::vector<MenuBridgeCodec::Row>& argRows, const std::vector<integration::PromptTarget>& argFrozen) {
        using Panels = MenuPanels<Receipt>;
        *this = {};
        if (argScene.variant() != core::RuntimeVariant::flat || !Panels::matches(argReceipt, argScene) ||
            argRows.empty() || argRows.size() > 16) return;
        const auto& actors = argScene.actors();
        for (const auto& row : argRows) {
            const auto it = std::ranges::find(actors, row.form, &core::ActorSnapshot::form_id);
            const auto original = std::ranges::find(argFrozen, row.form, &integration::PromptTarget::form_id);
            if (!row.form || row.form == 0x14 || row.form == argScene.player().form_id() ||
                row.name.empty() || row.name.size() > 4096 || original == argFrozen.end() ||
                original->display_name != row.name || original->playthrough_id != argReceipt->playthrough_id ||
                it == actors.end() ||
                std::ranges::count(actors, row.form, &core::ActorSnapshot::form_id) != 1 ||
                !original->matches(*it) || !it->alive() || it->disabled() ||
                !Panels::placed(argReceipt, {row.form, it->base_form_id(), it->origin_plugin(), it->base_origin_plugin(), {}})) {
                if (&row == &argRows.front()) return;
                continue;
            }
            names.emplace_back(row.name);
            placements.push_back({core::runtime_form_text(row.form), it->origin_plugin(), it->playthrough_id()});
        }
        owner = argReceipt;
    }

    // A replacement publication can revoke this opening but cannot repopulate it.
    std::string poll(std::string_view argCommand, std::uint64_t argOpening, std::uint64_t argGeneration, const std::optional<Receipt>& argCurrent) {
        // A busy context mutex is unknown. Decline this read, then retry on explicit refresh.
        const bool revoked = owner && ((argCurrent && owner != *argCurrent) || owner->generation.value() != argGeneration);
        if (revoked) {
            owner.reset();
            names.clear();
            placements.clear();
        }
        // A bridge failure may skip a read. Accept a newer safe integer only in the exact envelope.
        std::uint64_t next{};
        const auto separator = argCommand.rfind(':');
        if (separator != std::string_view::npos && argCommand.back() == '}') {
            const auto end = argCommand.data() + argCommand.size() - 1;
            const auto parsed = std::from_chars(argCommand.data() + separator + 1, end, next);
            if (parsed.ec != std::errc{} || parsed.ptr != end) next = 0;
        }
        if (next > request && next <= 9007199254740991ULL &&
            argCommand == json::write(envelope(argOpening, argGeneration, next))) request = next;
        else if (!revoked || !request) return {};
        auto reply = envelope(argOpening, argGeneration, request);
        reply.emplace_back("ok", owner && argCurrent.has_value());
        if (owner && argCurrent) reply.emplace_back("names", names);
        return json::write(reply);
    }

    // Only the same publication can resolve a displayed group index.
    const auto& editors(const std::optional<Receipt>& current) const {
        static const std::vector<Placement> empty;
        return owner && current && owner == *current && request ? placements : empty;
    }

    std::uint64_t displayedRequest() const { return request; }

    // Keep checking for publication loss while a directory is visible.
    bool active() const { return !!owner; }
};

}  // namespace synth::client
