#pragma once

// Automatic NPC headshots via Afterglow (IsolatedPortrait) and player portrait invalidation.
// Queue model: every managed/nearby eligible NPC lacking a portrait is queued (bounded to MAX_WAITING),
// checked against the server, and rendered via Afterglow (IsolatedPortrait) — never via raw world window
// screenshots. Standing idle actors are preferred over busy/seated ones; manual refreshes take priority.
#include "core/cancellation.hpp"
#include "core/menu_bridge.hpp"
#include "core/runtime_actors.hpp"
#include "core/snapshot.hpp"
#include "targeting/targeting.hpp"

#include <algorithm>
#include <atomic>
#include <cctype>
#include <chrono>
#include <cmath>
#include <cstdio>
#include <deque>
#include <map>
#include <memory>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <unordered_map>
#include <utility>
#include <vector>

namespace synth::client {

class AutoPortraits final {
public:
    using Clock = core::SnapshotClock;
    using Actor = core::MenuBridge::Actor;

    // AutoPortraits queue bounds and cadence.
    static constexpr std::size_t MAX_WAITING = 512;
    static constexpr int MAX_ATTEMPTS = 3;
    static constexpr int MAX_REFRESH_STALE_RETRIES = 4;
    static constexpr double MAX_DISTANCE = 4096.0;
    static constexpr auto CHECK_INTERVAL = std::chrono::milliseconds{1000};
    static constexpr auto AUTOMATIC_PAUSE = std::chrono::seconds{15};
    static constexpr auto NEWCOMER_SETTLE = std::chrono::seconds{5};
    static constexpr auto RECHECK_INTERVAL = std::chrono::seconds{20};
    static constexpr auto UNREGISTERED_RECHECK_INTERVAL = std::chrono::seconds{60};
    static constexpr auto pause = AUTOMATIC_PAUSE;
    static constexpr std::size_t BATCH_SIZE = 8;
    static constexpr auto REFRESH_TIMEOUT = std::chrono::seconds{30};
    static constexpr auto FACE_CHANGE_SETTLE = std::chrono::seconds{10};

    struct Check final {
        std::string key;
        std::string actor_name;
        Actor actor;
        core::SceneIdentity scene;
        Clock::time_point deadline;
        std::string playthrough;
        std::atomic_bool missing{}, present{}, refresh{}, unregistered{}, failed{};
        mutable std::mutex result_mutex;
        std::string image_id;

        void mark_present(std::string id, bool wants_refresh = false) {
            {
                std::scoped_lock lock{result_mutex};
                image_id = std::move(id);
            }
            if (wants_refresh) refresh.store(true, std::memory_order_release);
            present.store(true, std::memory_order_release);
        }

        void mark_missing(bool wants_refresh = false) noexcept {
            if (wants_refresh) refresh.store(true, std::memory_order_release);
            missing.store(true, std::memory_order_release);
        }

        void mark_unregistered() noexcept {
            unregistered.store(true, std::memory_order_release);
        }

        void mark_failed() noexcept {
            failed.store(true, std::memory_order_release);
        }

        [[nodiscard]] std::string stored_image_id() const {
            std::scoped_lock lock{result_mutex};
            return image_id;
        }
    };

    struct Candidate final {
        std::string key;
        std::string actor_name;
        Actor actor;
        bool refresh{};
    };

    // Canonical SYNTH actor key: playthrough|lowercased_plugin|0xFFFFFFFF (matches wire_actor_key).
    [[nodiscard]] static std::string actor_key(std::string_view playthrough_id, std::string_view origin_plugin,
                                               std::uint32_t form_id) {
        char form[16]{};
        std::snprintf(form, sizeof(form), "0x%08X", form_id);
        std::string key;
        key.reserve(playthrough_id.size() + origin_plugin.size() + 12);
        key.append(playthrough_id);
        key.push_back('|');
        for (const unsigned char ch : origin_plugin) {
            key.push_back(static_cast<char>(std::tolower(ch)));
        }
        key.push_back('|');
        key.append(form);
        return key;
    }

    [[nodiscard]] static std::string normalize_key(std::string_view raw_key) {
        std::string key{raw_key};
        const auto first = key.find('|');
        const auto last = key.rfind('|');
        if (first != std::string::npos && last != std::string::npos && last > first + 1) {
            for (std::size_t i = first + 1; i < last; ++i) {
                key[i] = static_cast<char>(std::tolower(static_cast<unsigned char>(key[i])));
            }
        }
        return key;
    }

    [[nodiscard]] static std::string actor_key(const core::ActorSnapshot& actor) {
        return actor_key(actor.playthrough_id(), actor.origin_plugin(), actor.form_id());
    }

    // Internal completion placeholders that must never be emitted as URLs or overwrite real media IDs.
    [[nodiscard]] static bool is_placeholder_id(std::string_view id) noexcept {
        return id == "stored" || id == "present" || id == "manual";
    }

    // True when media_id is a safe server portrait identifier ("media/<sha256>" or "profile/<file>").
    [[nodiscard]] static bool is_portrait_media_id(std::string_view media_id) noexcept {
        if (media_id.empty() || media_id.size() > 256 || media_id.find("..") != std::string_view::npos) return false;
        const bool is_media = media_id.starts_with("media/") && media_id.size() > 6;
        const bool is_profile = media_id.starts_with("profile/") && media_id.size() > 8;
        if (!is_media && !is_profile) return false;
        for (const unsigned char ch : media_id) {
            if (ch <= 0x20 || ch >= 0x7F || ch == '"' || ch == '\'' || ch == '<' || ch == '>' || ch == '\\') {
                return false;
            }
        }
        return true;
    }

    // Resolve a known portrait media ID to its absolute server URL, or empty when no real media ID is known.
    // Never emits bogus placeholders ("stored", "present", "manual") or "/ui/images/synth.png".
    [[nodiscard]] static std::string portrait_url_for(std::string_view server_base_url, std::string_view media_id) {
        while (!server_base_url.empty() && server_base_url.back() == '/') server_base_url.remove_suffix(1);
        if (server_base_url.empty() || !is_portrait_media_id(media_id)) return {};
        if (media_id.starts_with("media/")) {
            return std::string{server_base_url} + "/media.php/" + std::string{media_id};
        }
        return std::string{server_base_url} + "/data/pictures/" + std::string{media_id};
    }

    // Apply a settings reload without changing configuration borrowed by workers.
    void enable(bool value, Clock::time_point now = Clock::now()) {
        std::scoped_lock lock{mutex_};
        if (value == enabled_) return;
        cancel_locked();
        enabled_ = value;
        next_automatic_ = now + AUTOMATIC_PAUSE;
    }

    [[nodiscard]] bool enabled() const noexcept {
        std::scoped_lock lock{mutex_};
        return enabled_;
    }

    // A manual operation or settings change retires any in-flight availability check.
    void cancel() noexcept {
        std::scoped_lock lock{mutex_};
        cancel_locked();
    }

    // Manual portraits bypass the timers but still space out subsequent automatic work.
    void captured(Clock::time_point now) noexcept {
        std::scoped_lock lock{mutex_};
        next_automatic_ = now + AUTOMATIC_PAUSE;
        check_.reset();
    }

    // Bind the current runtime session ID without wiping existing cache unless switching sessions.
    void set_session(const std::string& session_id) {
        if (session_id.empty()) return;
        std::scoped_lock lock{mutex_};
        switch_session_locked(session_id);
    }

    // Any thread: record a managed NPC's known portrait ID from the server, or empty to enroll it
    // as unchecked (never marks confirmed_missing without a server status answer).
    void on_managed(const std::string& key, const std::string& session_id, const std::string& image_id,
                    Clock::time_point now = Clock::now()) {
        if (key.empty()) return;
        const auto norm = normalize_key(key);
        std::scoped_lock lock{mutex_};
        switch_session_locked(session_id);
        if (!image_id.empty()) {
            store_image_locked(norm, image_id);
            waiting_.erase(norm);
        } else if (!images_.contains(norm)) {
            if (auto it = waiting_.find(norm); it != waiting_.end()) {
                it->second.next_status_check_at = {};
            } else if (waiting_.size() < MAX_WAITING) {
                waiting_.emplace(norm, PendingPortrait{0, now + AUTOMATIC_PAUSE, false, {}});
            }
        }
    }

    // Any thread: apply a confirmed GET /api/v1/edit/npc/portrait/status response for an NPC.
    void on_status_confirmed(const std::string& key, const std::string& session_id, bool has_portrait,
                             const std::string& image_id, bool wants_refresh, bool registered,
                             Clock::time_point now = Clock::now()) {
        if (key.empty()) return;
        const auto norm = normalize_key(key);
        std::scoped_lock lock{mutex_};
        switch_session_locked(session_id);
        if (has_portrait) {
            store_image_locked(norm, image_id.empty() ? std::string{"present"} : image_id);
            waiting_.erase(norm);
            if (wants_refresh &&
                std::none_of(refreshes_.begin(), refreshes_.end(),
                             [&](const auto& queued) { return queued.first == norm; })) {
                refreshes_.emplace_back(norm, now + REFRESH_TIMEOUT);
            }
            return;
        }
        if (!registered) {
            if (auto it = waiting_.find(norm); it != waiting_.end()) {
                it->second.next_status_check_at = now + UNREGISTERED_RECHECK_INTERVAL;
            }
            return;
        }
        if (!images_.contains(norm)) {
            if (auto it = waiting_.find(norm); it != waiting_.end()) {
                it->second.confirmed_missing = true;
            } else if (waiting_.size() < MAX_WAITING) {
                waiting_.emplace(norm, PendingPortrait{0, now + NEWCOMER_SETTLE, true, {}});
            }
        }
        if (wants_refresh &&
            std::none_of(refreshes_.begin(), refreshes_.end(),
                         [&](const auto& queued) { return queued.first == norm; })) {
            refreshes_.emplace_back(norm, now + REFRESH_TIMEOUT);
        }
    }

    // Server kept an existing non-media portrait under its row lock: always schedule a status read
    // to cache its path, even if the actor already has a cached image in this session.
    void recheck_after_kept(const std::string& key, Clock::time_point now = Clock::now()) {
        if (key.empty()) return;
        const auto norm = normalize_key(key);
        std::scoped_lock lock{mutex_};
        next_automatic_ = now + AUTOMATIC_PAUSE;
        refresh_stale_retries_.erase(norm);
        if (auto it = waiting_.find(norm); it != waiting_.end()) {
            it->second.confirmed_missing = false;
            it->second.next_status_check_at = now;
            it->second.force_status_recheck = true;
        } else if (waiting_.size() < MAX_WAITING) {
            waiting_.emplace(norm, PendingPortrait{0, now + AUTOMATIC_PAUSE, false, {}, {}, now, true});
        }
    }

    // Game thread: prioritize replacing an NPC's portrait next (manual refresh).
    void request_refresh(const std::string& key, Clock::time_point now = Clock::now()) {
        if (key.empty()) return;
        const auto norm = normalize_key(key);
        std::scoped_lock lock{mutex_};
        refresh_stale_retries_.erase(norm);
        if (std::none_of(refreshes_.begin(), refreshes_.end(),
                         [&](const auto& queued) { return queued.first == norm; })) {
            refreshes_.emplace_back(norm, now + REFRESH_TIMEOUT);
        }
    }

    // Any thread: known portrait ID for key in the current session, or empty.
    [[nodiscard]] std::string image_for(const std::string& key) const {
        if (key.empty()) return {};
        const auto norm = normalize_key(key);
        std::scoped_lock lock{mutex_};
        const auto found = images_.find(norm);
        return found != images_.end() ? found->second : std::string{};
    }

    // Game thread: LooksMenu closed or player appearance changed — invalidate cached player portrait.
    void on_face_changed(Clock::time_point now = Clock::now()) noexcept {
        std::scoped_lock lock{mutex_};
        face_changed_ = true;
        face_settled_at_ = now + FACE_CHANGE_SETTLE;
    }

    [[nodiscard]] bool face_changed() const noexcept {
        std::scoped_lock lock{mutex_};
        return face_changed_;
    }

    // Game thread: returns true once after on_face_changed() has settled (or immediately when settle_wait=false).
    [[nodiscard]] bool consume_face_changed(Clock::time_point now = Clock::now(), bool require_settle = false) noexcept {
        std::scoped_lock lock{mutex_};
        if (!face_changed_) return false;
        if (require_settle && now < face_settled_at_) return false;
        face_changed_ = false;
        return true;
    }

    // Game thread: enroll every eligible nearby NPC (not just the crosshair target) into the
    // waiting queue, absorb completed server presence checks, and return at most one check job
    // for an unchecked actor so we can verify whether it lacks a portrait on the server.
    // Does not require MenuPanels/dialogue scene lockstep (CHIM 4 AutoPortraits parity).
    [[nodiscard]] std::shared_ptr<Check> observe(const core::RuntimeSnapshot& snapshot, Clock::time_point now,
                                                 const core::CancellationToken& session) {
        std::scoped_lock lock{mutex_};
        if (!enabled_ || snapshot.player().in_combat() || session.is_cancelled() ||
            snapshot.generation() != session.generation() ||
            snapshot.variant() != core::RuntimeVariant::flat) {
            return {};
        }

        // Absorb completed server check before scheduling another.
        if (check_) {
            if (check_->present.load(std::memory_order_acquire)) {
                auto id = check_->stored_image_id();
                store_image_locked(check_->key, id.empty() ? std::string{"present"} : std::move(id));
                waiting_.erase(check_->key);
                if (check_->refresh.load(std::memory_order_acquire) &&
                    std::none_of(refreshes_.begin(), refreshes_.end(),
                                 [&](const auto& queued) { return queued.first == check_->key; })) {
                    refreshes_.emplace_back(check_->key, now + REFRESH_TIMEOUT);
                }
                cancel_locked();
            } else if (check_->missing.load(std::memory_order_acquire)) {
                if (auto it = waiting_.find(check_->key); it != waiting_.end()) {
                    it->second.confirmed_missing = true;
                    it->second.force_status_recheck = false;
                }
                if (check_->refresh.load(std::memory_order_acquire) &&
                    std::none_of(refreshes_.begin(), refreshes_.end(),
                                 [&](const auto& queued) { return queued.first == check_->key; })) {
                    refreshes_.emplace_back(check_->key, now + REFRESH_TIMEOUT);
                }
                cancel_locked();
            } else if (check_->unregistered.load(std::memory_order_acquire)) {
                if (auto it = waiting_.find(check_->key); it != waiting_.end()) {
                    // Defer unregistered NPCs longer without burning render attempts.
                    it->second.force_status_recheck = false;
                    it->second.next_status_check_at = now + UNREGISTERED_RECHECK_INTERVAL;
                }
                cancel_locked();
            } else if (check_->failed.load(std::memory_order_acquire) || now >= check_->deadline) {
                cancel_locked();
            }
        }

        // Enroll all eligible nearby placed NPCs within MAX_DISTANCE (e.g. Marcy Long in Sanctuary).
        const auto& player_pos = snapshot.player_pose().position();
        for (const auto& actor : snapshot.actors()) {
            if (!eligible(actor) || actor.playthrough_id() != snapshot.player().playthrough_id()) continue;
            if (targeting::distance(player_pos, actor.position()) > MAX_DISTANCE) continue;
            const auto key = actor_key(actor);
            if (images_.contains(key) && !waiting_.contains(key)) continue;
            Actor id{actor.form_id(), actor.base_form_id(), actor.origin_plugin(), actor.base_origin_plugin(), {}};
            auto it = waiting_.find(key);
            if (it == waiting_.end()) {
                if (waiting_.size() >= MAX_WAITING) continue;
                waiting_.emplace(key, PendingPortrait{0, now + NEWCOMER_SETTLE, false, std::move(id), actor.name()});
            } else {
                if (it->second.actor != id) {
                    it->second.actor = std::move(id);
                }
                if (!actor.name().empty()) {
                    it->second.actor_name = actor.name();
                }
            }
        }

        // Only one server status check runs at a time.
        if (check_) return {};

        // Pick one nearby actor in waiting_ whose portrait status hasn't been checked with the server yet.
        // Prefer the crosshair target if unchecked, otherwise the nearest unchecked waiting actor.
        const core::ActorSnapshot* to_check = nullptr;
        double best_dist = MAX_DISTANCE + 1.0;
        for (const auto& actor : snapshot.actors()) {
            if (!eligible(actor) || actor.playthrough_id() != snapshot.player().playthrough_id()) continue;
            const double dist = targeting::distance(player_pos, actor.position());
            if (dist > MAX_DISTANCE) continue;
            const auto key = actor_key(actor);
            const auto it = waiting_.find(key);
            const bool check_due = it != waiting_.end() &&
                (it->second.force_status_recheck ||
                 (!it->second.confirmed_missing && it->second.attempts < MAX_ATTEMPTS)) &&
                (it->second.next_status_check_at == Clock::time_point{} || now >= it->second.next_status_check_at);
            if (!check_due) {
                continue;
            }
            const bool picked = snapshot.picked_actor_form_id() == actor.form_id();
            if (picked || dist < best_dist) {
                to_check = &actor;
                best_dist = picked ? -1.0 : dist;
            }
        }
        if (!to_check) return {};

        const auto key = actor_key(*to_check);
        waiting_[key].next_status_check_at = now + RECHECK_INTERVAL;
        source_.emplace(session);
        check_ = std::make_shared<Check>();
        check_->key = key;
        check_->actor_name = to_check->name();
        check_->actor = Actor{to_check->form_id(), to_check->base_form_id(),
                              to_check->origin_plugin(), to_check->base_origin_plugin(), {}};
        if (snapshot.world() && snapshot.world()->scene) {
            check_->scene = *snapshot.world()->scene;
        }
        check_->playthrough = snapshot.player().playthrough_id();
        check_->deadline = now + std::chrono::seconds{8};
        return check_;
    }

    // Game thread: select the next NPC to render via Afterglow (IsolatedPortrait).
    // Manual refreshes run first; automatic candidates scan up to BATCH_SIZE round-robin entries
    // and prefer standing idle actors over seated/moving/busy ones.
    [[nodiscard]] std::optional<Candidate> next_render_candidate(
        const core::RuntimeSnapshot& snapshot, Clock::time_point now, const core::CancellationToken& session,
        bool afterglow_installed) {
        std::scoped_lock lock{mutex_};
        if (!afterglow_installed || snapshot.player().in_combat() || session.is_cancelled() ||
            snapshot.generation() != session.generation() ||
            snapshot.variant() != core::RuntimeVariant::flat) {
            return std::nullopt;
        }
        if (now < next_check_) return std::nullopt;
        next_check_ = now + CHECK_INTERVAL;

        const auto& player_pos = snapshot.player_pose().position();
        const auto find_live = [&](const std::string& key) -> const core::ActorSnapshot* {
            for (const auto& actor : snapshot.actors()) {
                if (actor.playthrough_id() != snapshot.player().playthrough_id()) continue;
                if (actor_key(actor) != key) continue;
                if (!eligible(actor) || targeting::distance(player_pos, actor.position()) > MAX_DISTANCE) return nullptr;
                return &actor;
            }
            return nullptr;
        };

        // Drop timed-out manual refreshes, then serve the oldest ready manual refresh first.
        while (!refreshes_.empty() && refreshes_.front().second < now) {
            refreshes_.pop_front();
        }
        if (!refreshes_.empty()) {
            const auto key = refreshes_.front().first;
            if (const auto* live = find_live(key)) {
                refreshes_.pop_front();
                return Candidate{key, live->name(),
                                 Actor{live->form_id(), live->base_form_id(),
                                       live->origin_plugin(), live->base_origin_plugin(), {}}, true};
            }
            return std::nullopt;
        }

        if (!enabled_ || now < next_automatic_ || waiting_.empty()) return std::nullopt;

        std::vector<std::string> batch;
        auto entry = waiting_.upper_bound(last_checked_);
        const auto count = std::min(BATCH_SIZE, waiting_.size());
        for (std::size_t index = 0; index < count; ++index) {
            if (entry == waiting_.end()) entry = waiting_.begin();
            last_checked_ = entry->first;
            if (entry->second.confirmed_missing && entry->second.attempts < MAX_ATTEMPTS && now >= entry->second.ready_at) {
                batch.push_back(last_checked_);
            }
            ++entry;
        }
        if (batch.empty()) return std::nullopt;

        // Prefer standing idle actors first.
        const auto standing = std::find_if(batch.begin(), batch.end(), [&](const std::string& key) {
            const auto* live = find_live(key);
            return live && is_standing_idle(*live);
        });
        if (standing != batch.end()) {
            std::iter_swap(batch.begin(), standing);
        }

        for (const auto& key : batch) {
            if (const auto* live = find_live(key)) {
                return Candidate{key, live->name(),
                                 Actor{live->form_id(), live->base_form_id(),
                                       live->origin_plugin(), live->base_origin_plugin(), {}}, false};
            }
        }
        return std::nullopt;
    }

    // Record the outcome of an Afterglow automatic or refresh headshot attempt.
    // When retry_without_penalty is true (e.g. a menu transition invalidated Afterglow's generation
    // mid-render), do not consume one of MAX_ATTEMPTS and retry promptly once gameplay resumes.
    void finish_render(const std::string& key, bool succeeded, std::string image_id = {},
                       Clock::time_point now = Clock::now(), bool retry_without_penalty = false,
                       bool was_refresh = false) {
        const auto norm = normalize_key(key);
        std::scoped_lock lock{mutex_};
        if (succeeded) {
            next_automatic_ = now + AUTOMATIC_PAUSE;
            store_image_locked(norm, image_id.empty() ? std::string{"stored"} : std::move(image_id));
            waiting_.erase(norm);
            refresh_stale_retries_.erase(norm);
        } else if (retry_without_penalty) {
            constexpr auto STALE_RETRY_DELAY = std::chrono::seconds{3};
            next_automatic_ = now + STALE_RETRY_DELAY;
            if (auto it = waiting_.find(norm); it != waiting_.end()) {
                it->second.ready_at = now + STALE_RETRY_DELAY;
            }
            if (was_refresh) {
                auto& retries = refresh_stale_retries_[norm];
                if (retries < MAX_REFRESH_STALE_RETRIES &&
                    std::none_of(refreshes_.begin(), refreshes_.end(),
                                 [&](const auto& queued) { return queued.first == norm; })) {
                    ++retries;
                    refreshes_.emplace_back(norm, now + REFRESH_TIMEOUT);
                    next_check_ = std::max(next_check_, now + STALE_RETRY_DELAY);
                } else if (retries >= MAX_REFRESH_STALE_RETRIES) {
                    refresh_stale_retries_.erase(norm);
                }
            }
        } else {
            next_automatic_ = now + AUTOMATIC_PAUSE;
            refresh_stale_retries_.erase(norm);
            if (auto it = waiting_.find(norm); it != waiting_.end()) {
                ++it->second.attempts;
                it->second.ready_at = now + AUTOMATIC_PAUSE;
            }
        }
    }

    // Never authorize raw world window screenshots for automatic portraits.
    [[nodiscard]] bool ready(Clock::time_point) const noexcept { return false; }
    [[nodiscard]] bool matches(const core::RuntimeSnapshot&, Clock::time_point) const noexcept { return false; }

    [[nodiscard]] core::CancellationToken token() const noexcept {
        std::scoped_lock lock{mutex_};
        return source_ ? source_->token() : core::CancellationToken{};
    }

    [[nodiscard]] std::size_t waiting_count() const noexcept {
        std::scoped_lock lock{mutex_};
        return waiting_.size();
    }

    [[nodiscard]] static bool is_standing_idle(const core::ActorSnapshot& actor) noexcept {
        return (actor.posture() == "normal" || actor.posture() == "standing" || actor.posture() == "unknown") &&
               !actor.weapon_drawn() && !actor.in_combat() && !actor.sneaking() &&
               std::abs(actor.movement_speed()) <= 0.1;
    }

private:
    struct PendingPortrait final {
        int attempts{};
        Clock::time_point ready_at{};
        bool confirmed_missing{};
        Actor actor;
        std::string actor_name;
        Clock::time_point next_status_check_at{};
        bool force_status_recheck{};
    };

    void switch_session_locked(const std::string& session_id) {
        if (session_id.empty()) return;
        if (session_id_.empty()) {
            session_id_ = session_id;
            return;
        }
        if (session_id != session_id_) {
            session_id_ = session_id;
            images_.clear();
            waiting_.clear();
            last_checked_.clear();
            refreshes_.clear();
            refresh_stale_retries_.clear();
            cancel_locked();
        }
    }

    void store_image_locked(const std::string& key, std::string id) {
        if (id.empty()) return;
        if (auto it = images_.find(key); it != images_.end()) {
            // Never overwrite a real media/<sha256> or profile/... ID with a placeholder sentinel.
            if (is_placeholder_id(id) && !is_placeholder_id(it->second)) return;
        }
        images_[key] = std::move(id);
    }

    void cancel_locked() noexcept {
        if (source_) source_->cancel();
        source_.reset();
        check_.reset();
    }

    // Skip player, transient 0xFF identities, hostiles, combatants, and actors unavailable for a portrait.
    static bool eligible(const core::ActorSnapshot& actor) {
        return actor.form_id() != 0 && actor.form_id() != 0x14 && !core::runtime_form_id(actor.form_id()) &&
               actor.base_form_id() != 0 && !actor.origin_plugin().empty() &&
               !actor.in_combat() && !actor.hostile_to_player() && targeting::dialogue_actor_available(actor);
    }

    mutable std::mutex mutex_;
    bool enabled_{};
    std::string session_id_;
    std::unordered_map<std::string, std::string> images_;
    std::map<std::string, PendingPortrait> waiting_;
    std::string last_checked_;
    Clock::time_point next_automatic_{};
    Clock::time_point next_check_{};
    std::deque<std::pair<std::string, Clock::time_point>> refreshes_;
    std::unordered_map<std::string, int> refresh_stale_retries_;
    std::optional<core::CancellationSource> source_;
    std::shared_ptr<Check> check_;
    bool face_changed_{};
    Clock::time_point face_settled_at_{};
};

}  // namespace synth::client
