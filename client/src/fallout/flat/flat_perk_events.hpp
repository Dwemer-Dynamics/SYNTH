#pragma once

#if !defined(SYNTH_WITH_F4SEVR)

#include "fallout/commonlib_capture.hpp"
#include "core/world_event.hpp"

#include <F4SE/F4SE.h>
#include <RE/B/BGSPerk.h>
#include <RE/T/TESDataHandler.h>

#include <algorithm>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <map>
#include <set>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::adapters {

using namespace std::literals;

// Flat-only observer for player_perk_gained (context.world_events.perk.v1): a perk the player took, with its rank.
// The game's PerkAdded event has no reachable event source, so this diffs instead, all on the game pump:
//
// - A perk is a rank chain: a playable, visible BGSPerk that no other perk names as nextPerk, then its nextPerk links.
//   The chain's rank is the sum of Actor::GetPerkRank over its links, so one record with several ranks and one record
//   per rank both count.
// - settle after a reset or a loading screen, every chain's rank is read once as the baseline.
// - When LevelUpMenu closes, every chain is read again; each chain whose rank rose becomes one event naming the highest
//   rank the player holds and the new total. At most world_event_capacity wait, drained as the batch has room.
//
// Perks from the console or a quest show up at the next LevelUpMenu close. Never compiled for VR.
class FlatPerkEvents final {
public:
    // Not granted, turned off, a new save or session retirement: forget the baseline and anything waiting.
    static void reset() noexcept {
        baseline_.clear();
        pending_.clear();
        settled_ = false;
        have_baseline_ = false;
        level_up_open_ = false;
    }

    // Game pump only, after the server's perk_events grant. Appends at most the free room of the batch.
    static void poll(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto* ui = RE::UI::GetSingleton();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!ui || !player) return;
        // A load moves to another save: wait settle past it, then take a fresh baseline.
        if (!settled_ || ui->GetMenuOpen("LoadingMenu"sv)) {
            baseline_.clear();
            pending_.clear();
            settled_ = true;
            have_baseline_ = false;
            settle_until_ = now + settle;
        }
        const bool level_up_open = ui->GetMenuOpen("LevelUpMenu"sv);
        const bool closed = level_up_open_ && !level_up_open;
        level_up_open_ = level_up_open;
        if (!have_baseline_ && now >= settle_until_ && !level_up_open) {
            for (auto* head : heads()) baseline_[head->GetFormID()] = chain_rank(*player, *head).first;
            have_baseline_ = true;
        } else if (have_baseline_ && closed) {
            for (auto* head : heads()) {
                const auto [rank, held] = chain_rank(*player, *head);
                auto& known = baseline_[head->GetFormID()];
                if (rank <= known) {
                    known = rank;
                    continue;
                }
                known = rank;
                if (pending_.size() >= core::world_event_capacity || !held) continue;
                core::WorldEvent event;
                event.kind = core::WorldEventKind::player_perk_gained;
                event.object = core::WorldForm{held->GetFormID(), commonlib::origin_plugin(*held),
                    core::bound_reading_title(RE::TESFullName::GetFullName(*held))};
                // A later rank without its own name keeps the chain's first name.
                if (!event.object->valid())
                    event.object = core::WorldForm{held->GetFormID(), commonlib::origin_plugin(*held),
                        core::bound_reading_title(RE::TESFullName::GetFullName(*head))};
                event.rank = std::min(rank, core::world_rank_limit);
                event.observed_at = now;
                event.serial = 1;  // Placeholder so valid() can judge the rest; the session stamps the real serial.
                if (!event.valid()) continue;
                event.serial = 0;
                pending_.push_back(std::move(event));
            }
        }
        while (!pending_.empty() && out.size() < core::world_event_capacity) {
            out.push_back(std::move(pending_.front()));
            pending_.pop_front();
        }
    }

private:
    static constexpr auto settle = 10s;
    static constexpr std::size_t chain_limit = 32;

    // Game thread, once per process: the first rank of every playable, visible perk. Forms are fixed after data load.
    static const std::vector<RE::BGSPerk*>& heads() {
        if (heads_built_) return heads_;
        heads_built_ = true;
        auto* handler = RE::TESDataHandler::GetSingleton();
        if (!handler) return heads_;
        auto& perks = handler->GetFormArray<RE::BGSPerk>();
        std::set<const RE::BGSPerk*> later;
        for (const auto* perk : perks)
            if (perk && perk->nextPerk && perk->nextPerk != perk) later.insert(perk->nextPerk);
        for (auto* perk : perks)
            if (perk && perk->data.playable && !perk->data.hidden && !later.contains(perk)) heads_.push_back(perk);
        REX::INFO("SYNTH perk events: {} perk rank chains mapped", heads_.size());
        return heads_;
    }

    // The ranks the player holds along one chain, and the last link held (nullptr when none).
    static std::pair<std::uint32_t, RE::BGSPerk*> chain_rank(RE::PlayerCharacter& player, RE::BGSPerk& head) {
        std::uint32_t total = 0;
        RE::BGSPerk* held = nullptr;
        std::size_t steps = 0;
        for (auto* perk = &head; perk && steps < chain_limit; perk = perk->nextPerk, ++steps) {
            if (steps > 0 && perk == &head) break;
            if (const auto rank = player.GetPerkRank(perk); rank > 0) {
                total += rank;
                held = perk;
            }
        }
        return {total, held};
    }

    static inline std::vector<RE::BGSPerk*> heads_;
    static inline bool heads_built_{};
    static inline std::map<std::uint32_t, std::uint32_t> baseline_;
    static inline std::deque<core::WorldEvent> pending_;
    static inline bool settled_{};
    static inline bool have_baseline_{};
    static inline bool level_up_open_{};
    static inline core::SnapshotClock::time_point settle_until_{};
};

}  // namespace synth::adapters

#endif
