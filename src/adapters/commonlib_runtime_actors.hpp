#pragma once

#include "adapters/commonlib_capture.hpp"
#include "core/runtime_actors.hpp"
#include "media_fetch/media_fetch.hpp"

#include <cstddef>
#include <optional>
#include <string>
#include <vector>

// Game-thread half of identity.runtime_actors (protocol/v2/README.md "Runtime actors"): names the 0xFF actors the client
// asked for (talk target, audience) or capture flagged (followers, workshop settlers), and checks the names a load restored
// against the engine. Engine behaviour assumed here and not yet verified in game: a created actor of a save keeps its 0xFF
// form id for the life of that save, GetFormByID finds it while the save is loaded, and a deleted one reports IsDeleted().
namespace synth::adapters::commonlib {

// Fallout4.esm WorkshopNPCFaction: settlers assigned to a workshop.
inline constexpr std::uint32_t workshop_npc_faction = 0x000337F3;
inline constexpr std::size_t maximum_template_depth = 16;
inline constexpr std::size_t maximum_named_per_frame = 8;

[[nodiscard]] inline std::optional<core::PluginLocal> plugin_local(const RE::TESForm* form) {
    if (form == nullptr) return std::nullopt;
    const auto id = form->GetFormID();
    if (core::runtime_form_id(id)) return std::nullopt;
    auto plugin = origin_plugin(*form);
    if (!core::valid_plugin_name(plugin)) return std::nullopt;
    const auto local = (id >> 24) == 0xFE ? (id & 0x00000FFFU) : (id & 0x00FFFFFFU);
    return core::PluginLocal{std::move(plugin), local};
}

[[nodiscard]] inline bool workshop_settler(const std::vector<core::FactionMembershipSnapshot>& factions) {
    for (const auto& faction : factions) {
        if (faction.form_id == workshop_npc_faction && faction.origin_plugin == "Fallout4.esm") return true;
    }
    return false;
}

// The first plugin-backed NPC up the template chain (bounded), and whether a leveled list stood on the way.
struct TemplateRoot final {
    std::optional<core::PluginLocal> root;
    bool leveled{};
};

[[nodiscard]] inline TemplateRoot template_root(const RE::TESNPC* npc) {
    TemplateRoot result;
    const RE::TESForm* form = npc == nullptr ? nullptr : npc->baseTemplateForm;
    for (std::size_t depth = 0; form != nullptr && depth < maximum_template_depth; ++depth) {
        if (form->GetFormType() == RE::ENUM_FORM_ID::kLVLN) {
            result.leveled = true;
            if (!result.root) result.root = plugin_local(form);
            break;
        }
        const auto* next = form->As<RE::TESNPC>();
        if (next == nullptr) break;
        if (!result.root) result.root = plugin_local(next);
        if (result.root) break;
        form = next->baseTemplateForm;
    }
    return result;
}

[[nodiscard]] inline std::optional<core::RuntimeActorDetails> runtime_actor_details(RE::Actor& actor) {
    if (!core::runtime_form_id(actor.GetFormID()) || actor.IsDeleted()) return std::nullopt;
    core::RuntimeActorDetails details;
    details.form_id = actor.GetFormID();
    const auto* display = actor.GetDisplayFullName();
    details.name = display == nullptr || *display == '\0' ? std::string{"Unnamed actor"} : std::string{display};
    if (details.name.size() > 255) details.name.resize(255);
    auto* npc = actor.GetNPC();
    if (npc != nullptr) {
        const auto sex = npc->GetSex();
        details.sex = sex == RE::SEX::kFemale ? "female" : sex == RE::SEX::kMale ? "male" : "unknown";
    }
    details.race = plugin_local(actor.race);
    details.base = plugin_local(npc);
    const auto chain = template_root(npc);
    details.template_root = chain.root;
    auto factions = faction_memberships(actor, npc).factions;
    if (workshop_settler(factions)) details.spawn_kind = "workshop_settler";
    else if (chain.leveled) details.spawn_kind = "leveled_spawn";
    if (const auto* cell = actor.GetParentCell(); cell != nullptr) {
        details.cell = plugin_local(cell);
        details.worldspace = plugin_local(cell->worldSpace);
    }
    details.location = plugin_local(actor.GetCurrentLocation());
    details.gamets = game_time_ticks();
    // Only a base or template from a plugin makes a fingerprint worth comparing; a bare runtime base has none.
    if (details.base || details.template_root) {
        const auto source = core::runtime_actor_fingerprint_source(details);
        media_fetch::Bytes bytes(source.size());
        for (std::size_t index = 0; index < source.size(); ++index) bytes[index] = static_cast<std::byte>(source[index]);
        const auto hex = media_fetch::sha256_hex(bytes);
        std::array<std::uint8_t, 32> value{};
        for (std::size_t index = 0; index < value.size() && index * 2 + 1 < hex.size(); ++index) {
            const auto digit = [](char c) { return c <= '9' ? c - '0' : c - 'a' + 10; };
            value[index] = static_cast<std::uint8_t>((digit(hex[index * 2]) << 4) | digit(hex[index * 2 + 1]));
        }
        details.fingerprint = value;
    }
    return details;
}

// Once after a load: a restored name whose actor is gone or deleted is retired (deleted); one whose form id now holds an
// actor with another fingerprint is retired (id_reused); the rest are kept, the unacknowledged ones registered again.
inline void validate_restored_runtime_actors() {
    auto& store = core::runtime_actor_store();
    const auto restored = store.take_validation();
    if (!restored) return;
    std::vector<core::RuntimeActorDetails> unacknowledged;
    for (const auto& record : *restored) {
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(record.form_id);
        if (actor == nullptr || actor->IsDeleted()) {
            (void)store.retire(record.form_id, "deleted");
            continue;
        }
        auto details = runtime_actor_details(*actor);
        if (!details || (record.fingerprint && details->fingerprint && *record.fingerprint != *details->fingerprint)) {
            (void)store.retire(record.form_id, "id_reused");
            continue;
        }
        if (!record.acknowledged) unacknowledged.push_back(std::move(*details));
    }
    store.validated(unacknowledged);
}

// Each frame on the game thread: post-load validation, then up to 8 of the asked-for actors named (the rest stay asked for).
inline void pump_runtime_actors() noexcept {
    try {
        validate_restored_runtime_actors();
        auto& store = core::runtime_actor_store();
        auto wanted = store.take_wanted();
        std::size_t named{};
        for (const auto form_id : wanted) {
            if (named >= maximum_named_per_frame) {
                (void)store.want(form_id);
                continue;
            }
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(form_id);
            if (actor == nullptr) continue;
            auto details = runtime_actor_details(*actor);
            const auto random = details ? system_random_identity() : std::nullopt;
            if (details && random && store.mint(std::move(*details), *random)) ++named;
        }
    } catch (...) {}
}

} // namespace synth::adapters::commonlib
