#pragma once

#if !defined(SYNTH_WITH_F4SEVR)

#include "fallout/commonlib_capture.hpp"
#include "core/world_event.hpp"

#include <F4SE/F4SE.h>
#include <RE/B/BGSPerk.h>
#include <RE/T/TESDataHandler.h>
#include <RE/T/TESObjectBOOK.h>

#include <algorithm>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <map>
#include <optional>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::adapters {

using namespace std::literals;

// Flat-only observer for player_magazine_read (context.world_events.magazine.v1): a perk magazine the player read for
// the first time. BooksRead has no reachable event source, so this diffs perk ranks instead, all on the game pump:
//
// - Once per process, every BOOK whose data flags add a perk (0x10) maps its perk to the BOOK (the first BOOK wins).
// - settle after a reset or a loading screen, every mapped perk's rank is read once as the baseline.
// - Then every mapped perk is read again every poll_period, and at once when a pickup of a mapped BOOK arrives. A rank
//   that rose becomes one event naming the BOOK. At most world_event_capacity wait, drained as the batch has room.
// - A pickup of a mapped BOOK is held for up to hold: when its perk rose, the read replaces it, so history does not say
//   both "picks up" and "reads"; a copy already read raises nothing, and the pickup goes out unchanged.
//
// A magazine perk added from the console counts as a read too. Never compiled for VR.
class FlatMagazineEvents final {
public:
    // Not granted, turned off, a new save or session retirement: forget the baseline and anything waiting.
    static void reset() noexcept {
        baseline_.clear();
        pending_.clear();
        held_.clear();
        settled_ = false;
        have_baseline_ = false;
    }

    // Game pump only, after the server's magazine_events grant and after the pickup observer filled out. Appends at most
    // the free room of the batch.
    static void poll(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto* ui = RE::UI::GetSingleton();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!ui || !player) return;
        // A load moves to another save: wait settle past it, then take a fresh baseline.
        if (!settled_ || ui->GetMenuOpen("LoadingMenu"sv)) {
            baseline_.clear();
            pending_.clear();
            held_.clear();
            settled_ = true;
            have_baseline_ = false;
            settle_until_ = now + settle;
        }
        const auto& list = magazines();
        if (list.empty()) return;
        if (!have_baseline_) {
            if (now < settle_until_) return;
            for (const auto& entry : list) baseline_[entry.perk->GetFormID()] = player->GetPerkRank(entry.perk);
            have_baseline_ = true;
            next_poll_ = now + poll_period;
            return;
        }
        bool picked = false;
        for (auto it = out.begin(); it != out.end();) {
            const auto perk = it->kind == core::WorldEventKind::item_picked_up && it->object
                ? book_perk_.find(it->object->form_id) : book_perk_.end();
            if (perk == book_perk_.end()) {
                ++it;
                continue;
            }
            held_.push_back(Held{std::move(*it), perk->second, now + hold});
            it = out.erase(it);
            picked = true;
        }
        if (picked || now >= next_poll_) {
            next_poll_ = now + poll_period;
            const auto started = std::chrono::steady_clock::now();
            for (const auto& entry : list) read(*player, entry, now);
            if (!cost_logged_) {
                cost_logged_ = true;
                const auto spent = std::chrono::duration_cast<std::chrono::microseconds>(std::chrono::steady_clock::now() - started);
                REX::INFO("SYNTH magazine events: {} perk rank reads took {} us", list.size(), spent.count());
            }
        }
        // A held pickup whose perk did not rise is an ordinary pickup again.
        for (auto it = held_.begin(); it != held_.end();) {
            if (now < it->until) {
                ++it;
                continue;
            }
            if (pending_.size() < core::world_event_capacity) pending_.push_back(std::move(it->event));
            it = held_.erase(it);
        }
        while (!pending_.empty() && out.size() < core::world_event_capacity) {
            out.push_back(std::move(pending_.front()));
            pending_.pop_front();
        }
    }

private:
    struct Magazine final {
        RE::BGSPerk* perk;
        RE::TESObjectBOOK* book;
    };
    struct Held final {
        core::WorldEvent event;
        std::uint32_t perk;
        core::SnapshotClock::time_point until;
    };

    static constexpr auto settle = 10s;
    static constexpr auto poll_period = 2s;
    static constexpr auto hold = 3s;
    static constexpr std::uint8_t adds_perk = 0x10;

    // Game thread, once per process: every perk a BOOK adds, with the first such BOOK. Forms are fixed after data load.
    static const std::vector<Magazine>& magazines() {
        if (built_) return magazines_;
        built_ = true;
        auto* handler = RE::TESDataHandler::GetSingleton();
        if (!handler) return magazines_;
        std::size_t books = 0;
        std::map<std::uint32_t, std::size_t> by_perk;
        for (auto* book : handler->GetFormArray<RE::TESObjectBOOK>()) {
            if (!book || (static_cast<std::uint8_t>(book->data.flags) & adds_perk) == 0 || !book->data.teaches.perk) continue;
            auto* perk = book->data.teaches.perk;
            ++books;
            book_perk_.emplace(book->GetFormID(), perk->GetFormID());
            if (by_perk.emplace(perk->GetFormID(), magazines_.size()).second) magazines_.push_back(Magazine{perk, book});
        }
        REX::INFO("SYNTH magazine events: {} magazine perks mapped from {} BOOKs", magazines_.size(), books);
        return magazines_;
    }

    // One mapped perk: a rank that rose becomes one event, named by the held pickup of that perk's BOOK when there is one.
    static void read(RE::PlayerCharacter& player, const Magazine& entry, core::SnapshotClock::time_point now) {
        const std::uint32_t rank = player.GetPerkRank(entry.perk);
        auto& known = baseline_[entry.perk->GetFormID()];
        if (rank <= known) {
            known = rank;
            return;
        }
        known = rank;
        std::optional<core::WorldForm> object;
        const auto perk_id = entry.perk->GetFormID();
        for (auto it = held_.begin(); it != held_.end();) {
            if (it->perk != perk_id) {
                ++it;
                continue;
            }
            if (!object) object = std::move(it->event.object);
            it = held_.erase(it);
        }
        if (!object)
            object = core::WorldForm{entry.book->GetFormID(), commonlib::origin_plugin(*entry.book),
                core::bound_reading_title(RE::TESFullName::GetFullName(*entry.book))};
        if (pending_.size() >= core::world_event_capacity) return;
        core::WorldEvent event;
        event.kind = core::WorldEventKind::player_magazine_read;
        event.object = std::move(object);
        event.observed_at = now;
        event.serial = 1;  // Placeholder so valid() can judge the rest; the session stamps the real serial.
        if (!event.valid()) return;
        event.serial = 0;
        pending_.push_back(std::move(event));
    }

    static inline std::vector<Magazine> magazines_;
    static inline std::map<std::uint32_t, std::uint32_t> book_perk_;
    static inline bool built_{};
    static inline bool cost_logged_{};
    static inline std::map<std::uint32_t, std::uint32_t> baseline_;
    static inline std::deque<core::WorldEvent> pending_;
    static inline std::vector<Held> held_;
    static inline bool settled_{};
    static inline bool have_baseline_{};
    static inline core::SnapshotClock::time_point settle_until_{};
    static inline core::SnapshotClock::time_point next_poll_{};
};

}  // namespace synth::adapters

#endif
