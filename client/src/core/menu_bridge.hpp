#pragma once

#include "core/cancellation.hpp"
#include "core/runtime_actors.hpp"
#include "core/snapshot.hpp"
#include "features/chat/ChatPanel.h"

#include <algorithm>
#include <array>
#include <cstddef>
#include <cstdint>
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

    enum class Action { invalid, send, read_note, save_note, clear_note, read_profile, assign, middle_term, random, roleplay, bgl };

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

    // The host supplies eligible forms from this capture, wheel recipient first.
    [[nodiscard]] std::optional<Opening> open(const RuntimeSnapshot& snapshot, CancellationToken session,
                                              std::span<const std::uint32_t> forms) {
        close();
        const auto& world = snapshot.world();
        const auto& save = snapshot.player().playthrough_id();
        if (session.is_cancelled() || session.generation() != snapshot.generation() ||
            save.empty() || save == "unknown" || !world || !world->scene || !world->scene->valid(world->interior) ||
            forms.empty() || forms.size() > 16) return {};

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
        if (chat_ || !current(now, wheel, 1)) return {};
        chat_ = true;
        opening_.serial = ++serial_;
        return opening_;
    }

    // An already dispatched mutation may still commit. Keep its lock until the host
    // reports an outcome, but never publish that outcome to another opening.
    void close() {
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
    [[nodiscard]] bool wheel(const RuntimeSnapshot& now, Opening page) { return !chat_ && current(now, page, 1); }

    // Refresh only rows that still resolve to their original actor.
    [[nodiscard]] bool refresh(const RuntimeSnapshot& now, Opening page, std::uint32_t row) {
        return chat_ && current(now, page, row);
    }

    [[nodiscard]] std::optional<Ticket> begin(const RuntimeSnapshot& now, const Command& cmd) {
        if (!chat_ || cmd.opening != opening_ || cmd.request <= last_request_) return {};
        last_request_ = cmd.request;
        if (!current(now, cmd.opening, cmd.row) || write_) return {};

        const bool plain = !cmd.profile && !cmd.enabled && cmd.revision.empty() && !cmd.roleplay;
        const bool editing = cmd.row == profile_row_ && !profile_.revision.empty() &&
                             cmd.revision == profile_.revision && cmd.text.empty();
        switch (cmd.action) {
        case Action::send:
            if (cmd.row != 1 || !plain || !valid_text(cmd.text, 4096)) return {};
            break;
        case Action::save_note:
            // The host decoder supplies valid UTF-8. Count code points, not bytes.
            if (cmd.row != 1 || !plain || !valid_text(cmd.text, ChatPanel::NOTE_LIMIT * 4) ||
                std::ranges::count_if(cmd.text, [](unsigned char c) { return (c & 0xC0) != 0x80; }) >
                    static_cast<std::ptrdiff_t>(ChatPanel::NOTE_LIMIT)) return {};
            break;
        case Action::read_note:
        case Action::clear_note:
            if (cmd.row != 1 || !plain || !cmd.text.empty()) return {};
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

        Ticket ticket{cmd, playthrough_, scene_, rows_[cmd.row - 1]};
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
        if (!current(now, cmd.opening, cmd.row)) return Outcome::drop;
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
