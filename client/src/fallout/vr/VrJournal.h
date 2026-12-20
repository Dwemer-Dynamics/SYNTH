#pragma once

#include "core/quest_event_mailbox.hpp"
#include "core/snapshot.hpp"
#include <algorithm>
#include <array>
#include <chrono>
#include <cstdint>
#include <optional>
#include <mutex>
#include <span>

namespace synth::adapters {

// The VM sees only IDs from this generation's target journal. No engine pointers cross threads.
class VrJournal final {
    using Clock = core::SnapshotClock;
    using Rows = std::array<int, 8>;
    static constexpr Rows emptyRows{-1, -1, -1, -1, -1, -1, -1, -1};
    struct Entry {
        std::uint32_t id{};
        std::uint16_t stage{};
        Clock::time_point shown{};
        Rows rows = emptyRows;
        bool active{};
        Rows witnessed = emptyRows;
    };
    struct Pending {
        core::QuestEvent event;
        Clock::time_point at;
    };
    std::mutex mutex_;
    std::array<Entry, 16> targets_{};
    std::array<Pending, 16> pending_{};
    std::size_t head_{}, size_{};
    int epoch_{static_cast<int>(Clock::now().time_since_epoch().count() & INT32_MAX)};
    bool enabled_{};

public:
    void enable(bool enabled) {
        std::scoped_lock lock{mutex_};
        if (enabled_ == enabled) return;
        enabled_ = enabled;
        epoch_ = epoch_ == INT32_MAX ? 1 : epoch_ + 1;
        targets_ = {};
        head_ = size_ = 0;
    }

    int epoch() {
        std::scoped_lock lock{mutex_};
        return enabled_ ? epoch_ : 0;
    }

    int target(int ticket, int slot) {
        std::scoped_lock lock{mutex_};
        if (!enabled_ || ticket != epoch_ || slot < 0 || slot >= 16) return 0;
        return static_cast<int>(targets_[slot].id);
    }

    // A legacy observer has no evidence for the additional slots.
    void sample(int ticket, std::uint32_t id, int stage, bool active, std::array<int, 4> rows) {
        auto extended = emptyRows;
        std::ranges::copy(rows, extended.begin());
        sample8(ticket, id, stage, active, extended);
    }

    // Replace the entire sample atomically. Only an index witnessed displayed in this
    // ticket may transition to completed or failed. Empty scans revoke the old witness.
    void sample8(int ticket, std::uint32_t id, int stage, bool active, Rows rows) {
        if (!id || stage < 0 || stage > 65535) return;
        std::scoped_lock lock{mutex_};
        if (!enabled_ || ticket != epoch_) return;
        for (auto& entry : targets_) {
            if (entry.id != id) continue;
            for (std::size_t i = 0; i < rows.size(); ++i) {
                const auto row = rows[i];
                if (row == -1) continue;
                if (row < 0 || row >= 3 * 65536) return;
                const auto index = row % 65536;
                for (std::size_t j = 0; j < i; ++j)
                    if (rows[j] >= 0 && rows[j] % 65536 == index) return;
                if (row >= 65536 && std::ranges::find(entry.witnessed, index) == entry.witnessed.end())
                    rows[i] = -1;
            }
            entry = {id, static_cast<std::uint16_t>(stage), Clock::now(), rows, active, rows};
            if (std::ranges::all_of(rows, [](int row) { return row < 0; })) entry.shown = {};
            return;
        }
    }

    // Retain compatibility with the original observer. Only OnStageSet supplies an item.
    void observe(int ticket, std::uint32_t id, int stage, int item) {
        if (!id || id >> 24 == 0xff || stage < 0 || stage > 65535 || item < -1 || item > 255) return;
        std::scoped_lock lock{mutex_};
        if (!enabled_ || ticket != epoch_) return;
        for (auto& entry : targets_) {
            if (entry.id != id) continue;
            const auto witnessed = entry.witnessed;
            entry = {id, static_cast<std::uint16_t>(stage)};
            entry.witnessed = witnessed;
            entry.shown = Clock::now();
            if (item >= 0 && size_ < pending_.size()) {
                pending_[(head_ + size_++) % pending_.size()] = {
                    {core::QuestEventKind::stage, id, entry.stage, static_cast<std::uint8_t>(item), false}, entry.shown};
            }
            return;
        }
    }

    // Reconcile only current targets at the exact witnessed stage. Never infer hidden text or totals.
    void capture(std::span<core::QuestSnapshot> quests, Clock::time_point now) {
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock || !enabled_) return;
        std::array<Entry, 16> next{};
        std::size_t count{};
        for (auto& quest : quests) {
            if (count == next.size()) break;
            if (!quest.form_id || quest.form_id >> 24 == 0xff || quest.display_name == quest.editor_id ||
                quest.display_name.starts_with("<ID=")) continue;
            auto& target = next[count++];
            target.id = quest.form_id;
            for (const auto& previous : targets_) {
                if (previous.id != target.id) continue;
                target.witnessed = previous.witnessed;
                if (previous.stage != quest.current_stage ||
                    previous.shown == Clock::time_point{} || now < previous.shown ||
                    now - previous.shown > std::chrono::seconds{4}) continue;
                target = previous;
                core::VrQuestJournal journal{previous.active, {}};
                for (const int row : previous.rows) {
                    if (row < 0) continue;
                    journal.rows.emplace_back(static_cast<std::uint16_t>(row % 65536),
                        row < 65536 ? "displayed" : row < 131072 ? "completed" : "failed");
                    if (row < 65536) ++quest.active_objectives;
                }
                if (journal.rows.empty()) quest.active_objectives = 1;
                else {
                    std::ranges::sort(journal.rows);
                    quest.vr_journal = std::move(journal);
                }
                quest.objectives_observation = "partial";
                break;
            }
        }
        targets_ = next;
    }

    std::optional<core::QuestEvent> take(Clock::time_point now) {
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock) return {};
        while (size_) {
            const auto sample = pending_[head_];
            head_ = (head_ + 1) % pending_.size();
            --size_;
            if (now >= sample.at && now - sample.at <= std::chrono::seconds{4}) return sample.event;
        }
        return {};
    }
};

inline VrJournal vrJournal;

} // namespace synth::adapters
