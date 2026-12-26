#pragma once

#include "core/cancellation.hpp"
#include "core/runtime_actors.hpp"
#include "core/snapshot.hpp"
#include "features/chat/ChatPanel.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <cstddef>
#include <cstdint>
#include <map>
#include <memory>
#include <optional>
#include <span>
#include <string>
#include <utility>
#include <vector>

namespace synth::core {

// One game-thread owner. Workers return the copied ticket with their decoded answer.
// The page only names an opening, a request and a one-based row in the frozen scene.
class MenuBridge final {
public:
    MenuBridge() = default;
    MenuBridge(const MenuBridge&) = delete;
    MenuBridge& operator=(const MenuBridge&) = delete;

    struct Opening final {
        RuntimeGeneration generation;
        std::uint64_t serial{};
        bool operator==(const Opening&) const = default;
    };

    struct Actor final {
        std::uint32_t form{}, base{};
        std::string plugin, base_plugin, runtime_id;
        bool operator==(const Actor&) const = default;
    };

    // narrator: a line to the private narrator from the chat opened with no NPC (row zero, no recipient).
    // untargeted_send: a chat send with no NPC row (NARRATOR, INJECTION_LOG, or Everyone audience).
    enum class Action { invalid, send, narrator, untargeted_send, read_note, save_note, clear_note, read_profile, assign, middle_term, random, roleplay, bgl };

    // Personality, background, speech style and goals: what the in-game Profile may rewrite, each up to 4,000 bytes.
    static constexpr std::size_t roleplay_limit = 4000;
    using Roleplay = std::array<std::string, 4>;

    struct Command final {
        Opening opening;
        std::uint64_t request{};
        Action action{};
        std::uint32_t row{};
        std::string text;
        std::uint64_t profile{};
        std::optional<bool> enabled;
        std::string revision;
        std::optional<Roleplay> roleplay;
        bool operator==(const Command&) const = default;
    };

    struct Ticket final {
        Command command;
        std::string playthrough;
        SceneIdentity scene;
        Actor actor;
        bool operator==(const Ticket&) const = default;
    };

    // Only the server's current revision and offered assignments authorize an edit.
    struct Profile final {
        std::string revision;
        std::vector<std::uint64_t> slots;
    };

    // The host supplies eligible forms from this capture, wheel recipient first. No forms opens the menu with no NPC
    // (CHIM 4's full menu): its actions need only the same session, save and scene, and every row action is refused.
    [[nodiscard]] std::optional<Opening> open(const RuntimeSnapshot& snapshot, CancellationToken session,
                                              std::span<const std::uint32_t> forms) {
        close();
        const auto& world = snapshot.world();
        const auto& save = snapshot.player().playthrough_id();
        if (serial_ == RuntimeGeneration::maximum_wire_value || session.is_cancelled() || session.generation() != snapshot.generation() ||
            save.empty() || save == "unknown" || !world || !world->scene || !world->scene->valid(world->interior) ||
            forms.size() > 16) return {};

        std::vector<Actor> rows;
        for (auto form : forms) {
            auto actor = resolve(snapshot, form);
            if (!actor || std::ranges::find(rows, form, &Actor::form) != rows.end()) return {};
            rows.push_back(std::move(*actor));
        }
        rows_ = std::move(rows);
        session_ = session;
        playthrough_ = save;
        scene_ = *world->scene;
        opening_ = {session.generation(), ++serial_};
        return opening_;
    }

    [[nodiscard]] std::optional<Opening> chat(const RuntimeSnapshot& now, Opening wheel) {
        // With no NPC rows the chat is the narrator-only / untargeted one: it needs only the same session, save and scene.
        if (serial_ == RuntimeGeneration::maximum_wire_value || chat_ ||
            !(rows_.empty() ? current(now, wheel) : current(now, wheel, 1))) return {};
        interact_.reset();
        chat_ = true;
        opening_.serial = ++serial_;
        return opening_;
    }

    // Return from Chat back to the Master Menu within the same session, save and scene.
    [[nodiscard]] std::optional<Opening> leave_chat(const RuntimeSnapshot& now, Opening page) {
        if (serial_ == RuntimeGeneration::maximum_wire_value || !chat_ ||
            !(rows_.empty() ? current(now, page) : current(now, page, 1))) return {};
        chat_ = false;
        note_read_.reset();
        profile_read_.reset();
        profile_row_ = 0;
        profile_ = {};
        opening_.serial = ++serial_;
        return opening_;
    }

    // An already dispatched mutation may still commit. Keep its lock until the host
    // reports an outcome, but never publish that outcome to another opening.
    void close() {
        interact_.reset();
        opening_ = {};
        session_ = {};
        chat_ = false;
        rows_.clear();
        last_request_ = 0;
        note_read_.reset();
        profile_read_.reset();
        profile_row_ = 0;
        profile_ = {};
    }

    // Page-originated close must not revoke a successor.
    bool close(Opening page) {
        if (!page.serial || page != opening_) return false;
        close();
        return true;
    }

    // The wheel's own actions apply only while its recipient is still the same actor in the same scene.
    [[nodiscard]] bool wheel(const RuntimeSnapshot& now, Opening page) {
        return !chat_ && (rows_.empty() ? current(now, page) : current(now, page, 1));
    }

    [[nodiscard]] std::optional<Actor> wheel_target(const RuntimeSnapshot& now, Opening page) {
        if (rows_.empty() || !wheel(now, page)) return {};
        return rows_.front();
    }

    // Scoped to one player, opening and base form. Never expose native IDs as row selectors.
    struct InteractStack final {
        std::uint32_t base;
        std::uint16_t unique;
        // Reloading the same playthrough can restore an identical native stack ID.
        std::uint64_t lifetime;
        bool operator==(const InteractStack&) const = default;
    };
    using InteractEvidence = std::map<std::uint32_t, InteractStack>;

    // A copied choice is evidence for planning only. It cannot authorize a native transfer.
    struct InteractChoice final {
        Opening opening;
        CancellationToken session;
        std::string playthrough;
        SceneIdentity scene;
        Actor donor, recipient;
        InventoryItemSnapshot item;
        InteractStack stack;
        std::uint32_t amount;
        bool give{};
        bool recipient_teammate{};
    };

    using InteractRows = std::vector<InventoryItemSnapshot>;

    // One frozen list per wheel. Never reuse an old row number for a refreshed inventory.
    template <class Inspect>
    [[nodiscard]] std::shared_ptr<const InteractRows> offer_interact(
        const RuntimeSnapshot& now, Opening page, CancellationToken session, const Inspect& inspect) {
        if (interact_ || !interact_current(now, page, session)) return {};
        const auto& inventory = now.player().inventory();
        std::map<std::uint32_t, unsigned> counts;
        for (const auto& item : inventory) ++counts[item.form_id];
        const auto& player = now.player();
        Actor donor{player.form_id(), player.base_form_id(), player.origin_plugin(), player.base_origin_plugin(), {}};
        InteractRows rows;
        for (const auto& item : inventory) {
            // A repeated base remains ambiguous even if the display names differ.
            // Limit selection to the armor, weapon, ammunition and aid types used by equipment.hpp.
            if (item.valid() && counts[item.form_id] == 1 && !runtime_form_id(item.form_id) &&
                item.form_id != 0xF &&
                !item.equipped && item.count <= 2147483647U && item.value >= 0 &&
                valid_text(item.display_name, 255) && !item.origin_plugin.contains('\0') &&
                (item.form_type == 0x1D || item.form_type == 0x2B ||
                 item.form_type == 0x2C || item.form_type == 0x30)) rows.push_back(item);
        }
        // No movable item still opens the chooser for a described action; Compare and Give then have no row.
        if (session.is_cancelled()) return {};
        // The synchronous reader may retire this opening. Never lend it a reference into rows_.
        const auto recipient = rows_.front();
        const bool teammate = std::ranges::find(now.actors(), recipient.form, &ActorSnapshot::form_id)->teammate();
        const auto frame = now.frame();
        const auto ticks = now.game_time_ticks();
        const auto captured = now.captured_at();
        auto evidence = rows.empty() ? InteractEvidence{} : inspect(now, recipient, std::span<const InventoryItemSnapshot>{rows});
        if (interact_ || page != opening_ || !session_.same_owner(session) || session.is_cancelled()) return {};
        std::erase_if(rows, [&](const auto& item) {
            const auto found = evidence.find(item.form_id);
            return found == evidence.end() || !found->second.base || !found->second.unique || !found->second.lifetime;
        });
        auto offered = std::make_shared<const InteractRows>(std::move(rows));
        interact_.emplace(InteractState{std::move(donor), offered, std::move(evidence), frame, ticks, captured, teammate});
        return offered;
    }

    // The caller can supply only a one-based offered row and a bounded quantity.
    [[nodiscard]] bool select_interact(Opening page, const CancellationToken& session,
                                       std::uint32_t row, std::uint32_t amount, bool give = false) {
        if (!interact_ || !interact_->rows || page != opening_ || !session_.same_owner(session) ||
            session.is_cancelled() || !row || row > interact_->rows->size()) return false;
        const auto& item = (*interact_->rows)[row - 1];
        if (!amount || amount > 1'000'000 || amount > item.count) return false;
        interact_->choice = std::make_shared<const InteractChoice>(
            InteractChoice{page, session, playthrough_, scene_, interact_->donor, rows_.front(), item,
                           interact_->evidence.at(item.form_id), amount, give, interact_->recipient_teammate});
        interact_->rows.reset();
        return true;
    }

    // The worker receives only a copy of the proposed binding. Execution still consumes confirm_interact.
    [[nodiscard]] std::shared_ptr<const InteractChoice> pendingInteract() const {
        return interact_ ? interact_->choice : nullptr;
    }

    // Consume the matching attempt even on failure. A stale caller cannot spend a successor's choice.
    template <class Inspect>
    [[nodiscard]] std::shared_ptr<const InteractChoice> confirm_interact(
        const RuntimeSnapshot& now, Opening page, CancellationToken session, const Inspect& inspect) {
        if (!interact_ || page != opening_ || !session_.same_owner(session)) return {};
        interact_->rows.reset();
        auto choice = std::move(interact_->choice);
        // Menu pumps can advance both the capture serial and wall clock while the world is paused.
        if (!choice || now.game_time_ticks() <= interact_->game_ticks ||
            now.frame() <= interact_->frame || now.captured_at() <= interact_->captured ||
            !interact_current(now, page, session)) return {};
        const auto& player = now.player();
        if (player.base_form_id() != choice->donor.base ||
            player.base_origin_plugin() != choice->donor.base_plugin) return {};
        const auto& item = choice->item;
        const auto& inventory = now.player().inventory();
        if (std::ranges::count(inventory, item.form_id, &InventoryItemSnapshot::form_id) != 1) return {};
        const auto live = std::ranges::find(inventory, item.form_id, &InventoryItemSnapshot::form_id);
        if (!live->valid() || live->origin_plugin != item.origin_plugin || live->form_type != item.form_type ||
            live->display_name != item.display_name || live->count != item.count || live->equipped ||
            live->value != item.value || live->weight != item.weight || session.is_cancelled()) return {};
        const auto evidence = inspect(now, choice->recipient, std::span<const InventoryItemSnapshot>{&item, 1});
        const auto found = evidence.find(item.form_id);
        if (found == evidence.end() || found->second != choice->stack ||
            page != opening_ || !session_.same_owner(session) || session.is_cancelled()) return {};
        return choice;
    }

    // Refresh only rows that still resolve to their original actor.
    [[nodiscard]] bool refresh(const RuntimeSnapshot& now, Opening page, std::uint32_t row) {
        return chat_ && current(now, page, row);
    }

    // The narrator-only chat (no NPC rows) while its session, save and scene stay the same.
    [[nodiscard]] bool refresh(const RuntimeSnapshot& now, Opening page) { return chat_ && current(now, page); }

    [[nodiscard]] std::optional<Ticket> begin(const RuntimeSnapshot& now, const Command& cmd) {
        if (!chat_ || cmd.opening != opening_ || cmd.request <= last_request_) return {};
        last_request_ = cmd.request;
        // narrator, untargeted_send, and untargeted standing notes use row zero when opened with no NPC rows.
        const bool note = cmd.action == Action::read_note || cmd.action == Action::save_note || cmd.action == Action::clear_note;
        const bool nobody = cmd.action == Action::narrator || cmd.action == Action::untargeted_send ||
            (note && rows_.empty());
        if (nobody != !cmd.row || !(nobody ? current(now, cmd.opening) : current(now, cmd.opening, cmd.row)) || write_)
            return {};

        const bool plain = !cmd.profile && !cmd.enabled && cmd.revision.empty() && !cmd.roleplay;
        const bool editing = cmd.row == profile_row_ && !profile_.revision.empty() &&
                             cmd.revision == profile_.revision && cmd.text.empty();
        switch (cmd.action) {
        case Action::send:
            if (cmd.row != 1 || !plain || !valid_text(cmd.text, 4096)) return {};
            break;
        case Action::narrator:
        case Action::untargeted_send:
            if (!plain || !valid_text(cmd.text, 4096)) return {};
            break;
        case Action::save_note:
            // The host decoder supplies valid UTF-8. Count code points, not bytes.
            if (cmd.row != (rows_.empty() ? 0U : 1U) || !plain || !valid_text(cmd.text, ChatPanel::NOTE_LIMIT * 4) ||
                std::ranges::count_if(cmd.text, [](unsigned char c) { return (c & 0xC0) != 0x80; }) >
                    static_cast<std::ptrdiff_t>(ChatPanel::NOTE_LIMIT)) return {};
            break;
        case Action::read_note:
        case Action::clear_note:
            if (cmd.row != (rows_.empty() ? 0U : 1U) || !plain || !cmd.text.empty()) return {};
            break;
        case Action::read_profile:
            if (!plain || !cmd.text.empty()) return {};
            break;
        case Action::assign:
            if (!editing || cmd.enabled || !cmd.profile || !std::ranges::contains(profile_.slots, cmd.profile))
                return {};
            break;
        case Action::middle_term:
        case Action::random:
        case Action::bgl:
            if (!editing || !cmd.enabled || cmd.profile || cmd.roleplay) return {};
            break;
        case Action::roleplay:
            if (!editing || cmd.enabled || cmd.profile || !cmd.roleplay ||
                std::ranges::any_of(*cmd.roleplay, [](const std::string& text) {
                    return text.size() > roleplay_limit || text.contains('\0');
                })) return {};
            break;
        default:
            return {};
        }

        Ticket ticket{cmd, playthrough_, scene_, cmd.row ? rows_[cmd.row - 1] : Actor{}};
        if (cmd.action == Action::read_profile) {
            profile_row_ = cmd.row;
            profile_ = {};
            profile_read_ = ticket;
        } else if (cmd.action == Action::read_note) {
            note_read_ = ticket;
        } else {
            if (cmd.action == Action::save_note || cmd.action == Action::clear_note) note_read_.reset();
            if (editing) profile_ = {};
            write_ = ticket;
        }
        return ticket;
    }

    enum class Outcome { drop, failed, apply };

    // Call once for success, refusal, enqueue failure or timeout. Only apply permits
    // publishing server data. A failed profile mutation requires a fresh read.
    [[nodiscard]] Outcome finish(const RuntimeSnapshot& now, const Ticket& ticket, bool acknowledged,
                                 Profile profile = {}) {
        const auto& cmd = ticket.command;
        auto& pending = cmd.action == Action::read_profile ? profile_read_ :
                        cmd.action == Action::read_note ? note_read_ : write_;
        if (pending != ticket) return Outcome::drop;
        pending.reset();
        if (!(cmd.row ? current(now, cmd.opening, cmd.row) : current(now, cmd.opening))) return Outcome::drop;
        if (!acknowledged) return Outcome::failed;
        if (cmd.action == Action::read_profile || cmd.action == Action::assign ||
            cmd.action == Action::middle_term || cmd.action == Action::random || cmd.action == Action::roleplay ||
            cmd.action == Action::bgl) {
            if (!valid_text(profile.revision, 256) || profile.revision == cmd.revision ||
                profile.slots.size() > 256) return Outcome::failed;
            profile_ = std::move(profile);
        }
        return Outcome::apply;
    }

private:
    static bool valid_text(const std::string& text, std::size_t limit) {
        return text.size() <= limit && !text.contains('\0') &&
               text.find_first_not_of(" \t\r\n\v\f") != std::string::npos;
    }

    // A recycled runtime form must still own the same co-save UUID.
    static std::optional<Actor> resolve(const RuntimeSnapshot& snapshot, std::uint32_t form) {
        if (!form || form == 0x14 || form == snapshot.player().form_id()) return {};
        const auto& actors = snapshot.actors();
        const auto it = std::ranges::find(actors, form, &ActorSnapshot::form_id);
        if (it == actors.end() || !it->alive() || it->disabled() ||
            it->playthrough_id() != snapshot.player().playthrough_id() ||
            std::ranges::count(actors, form, &ActorSnapshot::form_id) != 1) return {};
        Actor actor{form, it->base_form_id(), it->origin_plugin(), it->base_origin_plugin(), {}};
        if (runtime_form_id(form)) {
            actor.runtime_id = runtime_actor_store().id_for(form);
            if (!parse_runtime_actor_id(actor.runtime_id)) return {};
        }
        return actor;
    }

    // An opening with no NPC stays current while its session, save and scene do.
    bool current(const RuntimeSnapshot& now, Opening page) {
        if (!page.serial || page != opening_ || !rows_.empty()) return false;
        const auto& world = now.world();
        if (session_.is_cancelled() || now.generation() != page.generation ||
            now.player().playthrough_id() != playthrough_ || !world || world->scene != scene_ ||
            !scene_.valid(world->interior)) {
            close();
            return false;
        }
        return true;
    }

    bool current(const RuntimeSnapshot& now, Opening page, std::uint32_t row) {
        if (!page.serial || page != opening_ || !row || row > rows_.size()) return false;
        const auto& world = now.world();
        if (session_.is_cancelled() || now.generation() != page.generation ||
            now.player().playthrough_id() != playthrough_ || !world || world->scene != scene_ ||
            !scene_.valid(world->interior) || resolve(now, rows_.front().form) != rows_.front() ||
            (row != 1 && resolve(now, rows_[row - 1].form) != rows_[row - 1])) {
            close();
            return false;
        }
        return true;
    }

    struct InteractState final {
        Actor donor;
        std::shared_ptr<const InteractRows> rows;
        InteractEvidence evidence;
        std::uint64_t frame;
        std::uint64_t game_ticks;
        SnapshotClock::time_point captured;
        bool recipient_teammate;
        std::shared_ptr<const InteractChoice> choice{};
    };
    std::optional<InteractState> interact_;

    // Retain the wheel recipient through focus changes. Never retarget by name or current gaze.
    bool interact_current(const RuntimeSnapshot& now, Opening page, const CancellationToken& session) {
        if (!now.game_time_ticks() || now.game_time_ticks() > RuntimeGeneration::maximum_wire_value ||
            now.variant() != RuntimeVariant::flat || !session_.same_owner(session) ||
            session.is_cancelled() || rows_.empty() || !wheel(now, page)) return false;
        const auto& player = now.player();
        const auto& actor = *std::ranges::find(now.actors(), rows_.front().form, &ActorSnapshot::form_id);
        const auto from = player.position();
        const auto to = actor.position();
        return player.form_id() == 0x14 && player.origin_plugin() == "Fallout4.esm" &&
               player.alive() && !player.disabled() && !player.in_combat() && !actor.in_combat() &&
               player.inventory_observation() == "complete" && actor.inventory_observation() == "complete" &&
               std::hypot(from.x - to.x, from.y - to.y, from.z - to.z) <= 512.0;
    }

    Opening opening_{};
    std::uint64_t serial_{}, last_request_{};
    CancellationToken session_;
    bool chat_{};
    std::string playthrough_;
    SceneIdentity scene_;
    std::vector<Actor> rows_;
    std::optional<Ticket> note_read_, profile_read_, write_;
    std::uint32_t profile_row_{};
    Profile profile_;
};

}  // namespace synth::core
