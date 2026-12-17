#pragma once

#include "client/menu_profile_request.hpp"

#include <atomic>
#include <chrono>
#include <memory>

namespace synth::client {

// Receipt is SynthClient::ContextReceipt. Identity of the immutable publication
// distinguishes replacements even when actor, generation and save match.
template<class Receipt>
class MenuPanels {
    using Bridge = core::MenuBridge;
    using Action = Bridge::Action;
    using Clock = core::SnapshotClock;
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Profile = MenuProfileRequest;
    using Ticket = Bridge::Ticket;

public:
    static bool matches(const Receipt& r, const core::RuntimeSnapshot& now) {
        return r && r->scene && r->generation == now.generation() && r->sequence &&
            !r->session_id.empty() && !r->context_request_id.empty() && !r->playthrough_id.empty() &&
            r->playthrough_id != "unknown" &&
            r->playthrough_id == now.player().playthrough_id() && !r->playthrough_id.starts_with("unbound:") &&
            now.world() && now.world()->scene == r->scene && r->scene->valid(now.world()->interior);
    }

    static bool placed(const Receipt& r, const Bridge::Actor& actor) {
        if (!r || core::runtime_form_id(actor.form) || !actor.runtime_id.empty()) return false;
        const auto form = core::runtime_form_text(actor.form);
        const auto same = [&](const auto& row) { return row.form_id == form; };
        const auto it = std::ranges::find_if(r->actors, same);
        return it != r->actors.end() && std::ranges::count_if(r->actors, same) == 1 &&
            it->origin_plugin == actor.plugin && it->base_form_id == core::runtime_form_text(actor.base) &&
            it->base_origin_plugin == actor.base_plugin && it->runtime_actor_id.empty();
    }

    // Worker owns only the response and job until release publication. The game
    // thread can revoke and settle a copy of the ticket even during a blocked POST.
    struct Work {
        Ticket ticket;
        Receipt receipt;
        core::CancellationSource cancellation;
        Clock::time_point deadline;
        std::optional<Profile::Job> job;
        bool note_ok{};
        std::optional<std::string> text;
        std::optional<ChatPanel::History> history;
        std::atomic_bool started{}, complete{};

        Work(const Ticket& t, Receipt r, core::CancellationToken parent)
            : ticket(t), receipt(std::move(r)), cancellation(parent),
              deadline(Clock::now() + std::chrono::seconds{10}) {}

        Profile::Binding binding() const {
            return {receipt->session_id, receipt->playthrough_id, receipt->context_request_id, receipt->generation,
                    receipt->sequence, *receipt->scene, ticket.actor};
        }

        template<class Latest, class Post, class Note>
        void run(Latest latest, Post post, Note post_note) noexcept {
            if (started.exchange(true)) return;
            try {
                const auto current = [&] {
                    return !cancellation.is_cancelled() && Clock::now() < deadline && latest() == receipt;
                };
                if (job) {
                    job->run([&]() -> std::optional<Profile::Binding> {
                        if (current()) return binding();
                        return {};
                    }, post);
                } else if (current() && ticket.command.action == Action::read_history) {
                    auto [status, response] = post("context/history",
                        ChatPanel::encodeHistoryRead(receipt->playthrough_id, receipt->session_id));
                    if (status == 200 && current()) history = ChatPanel::decodeHistory(response, receipt->session_id);
                } else if (current()) {
                    const auto& cmd = ticket.command;
                    const auto type = cmd.action == Action::read_note ? "scene.note.read" :
                        cmd.action == Action::save_note ? "scene.note.save" : "scene.note.clear";
                    auto [status, response] = post_note(type, cmd.text, receipt);
                    if (status == 200 && current()) note_ok = decode_note(response, cmd.action);
                }
            } catch (...) {
                // No retries, including on uncertain delivery.
            }
            complete.store(true, std::memory_order_release);
        }

    private:
        bool decode_note(std::string_view body, Action action) {
            const auto note = ChatPanel::decodeNote(body);
            if (!note || note->text.contains('\0') || (action == Action::save_note && note->text.empty()) ||
                (action == Action::clear_note && !note->text.empty())) return false;
            if (!note->text.empty()) text = note->text;
            return true;
        }
    };

    // The codec has already replaced a superseded read. Its old ticket can
    // only drop. A note mutation requires the receipt used for the visible read.
    template<class Submit>
    std::string dispatch(MenuBridgeCodec& codec, Snapshot now, const Ticket& ticket,
                         core::CancellationToken parent, Receipt receipt, Submit submit) {
        const auto action = ticket.command.action;
        const bool history = action == Action::read_history;
        const bool note = action == Action::read_note || action == Action::save_note || action == Action::clear_note;
        auto& slot = history ? history_ : note ? note_ : profile_;
        if (slot.work) abandon(codec, slot);
        const auto grant = note ? std::exchange(note_grant_, {}) : Receipt{};
        const auto refuse = [&] { return fail(codec, *now, ticket); };
        if (!matches(receipt, *now) || receipt->playthrough_id != ticket.playthrough ||
            receipt->scene != ticket.scene || parent.is_cancelled() || parent.generation() != receipt->generation ||
            (history ? false : note ? action != Action::read_note && grant != receipt : !placed(receipt, ticket.actor)))
            return refuse();
        auto work = std::make_shared<Work>(ticket, receipt, parent);
        if (!note && !history) {
            auto job = profiles_.begin(ticket, work->binding(), work->cancellation.token());
            if (!job) return refuse();
            work->job.emplace(std::move(*job));
        }
        slot = {work, now};
        try {
            if (submit(work)) return {};
        } catch (...) {}
        work->cancellation.cancel();
        slot = {};
        return refuse();
    }

    bool due() const {
        return ready(history_) || ready(note_) || ready(profile_);
    }

    // At most one response per fresh game-thread capture.
    std::string poll(MenuBridgeCodec& codec, const core::RuntimeSnapshot& now, const Receipt& latest) {
        auto& slot = ready(history_) ? history_ : ready(note_) ? note_ : profile_;
        if (!ready(slot)) return {};
        auto work = std::exchange(slot, {}).work;
        if (!work->complete.load(std::memory_order_acquire) || Clock::now() >= work->deadline ||
            work->cancellation.is_cancelled() || latest != work->receipt || !matches(latest, now)) {
            work->cancellation.cancel();
            return fail(codec, now, work->ticket);
        }
        if (work->ticket.command.action == Action::read_history)
            return codec.finish_history(now, work->ticket, std::move(work->history));
        if (work->job) return profiles_.finish(codec, now, std::move(*work->job), work->binding());
        auto reply = codec.finish_note(now, work->ticket, work->note_ok, std::move(work->text));
        if (work->note_ok && !reply.empty()) note_grant_ = latest;
        return reply;
    }

    // Called after codec.close(). Admission snapshots are solely for releasing
    // the retained write lock. Neither close nor supersession can emit data.
    void close(MenuBridgeCodec& codec) {
        if (history_.work) abandon(codec, history_);
        if (note_.work) abandon(codec, note_);
        if (profile_.work) abandon(codec, profile_);
        note_grant_.reset();
    }

private:
    struct Slot {
        std::shared_ptr<Work> work;
        Snapshot admission;
    };
    Slot history_, note_, profile_;
    Receipt note_grant_;
    Profile profiles_;

    static bool ready(const Slot& slot) {
        return slot.work && (slot.work->complete.load(std::memory_order_acquire) ||
            slot.work->cancellation.is_cancelled() || Clock::now() >= slot.work->deadline);
    }

    static std::string fail(MenuBridgeCodec& codec, const core::RuntimeSnapshot& now, const Ticket& ticket) {
        const auto action = ticket.command.action;
        if (action == Action::read_history) return codec.finish_history(now, ticket);
        if (action == Action::read_note || action == Action::save_note || action == Action::clear_note)
            return codec.finish_note(now, ticket, false);
        return codec.finish_profile(now, ticket);
    }

    static void abandon(MenuBridgeCodec& codec, Slot& slot) {
        auto old = std::exchange(slot, {});
        old.work->cancellation.cancel();
        (void)fail(codec, *old.admission, old.work->ticket);
    }
};

// A single low-priority slot independent of the note and profile tickets.
// Row order is frozen at publication. Each opening consumes each row at most once.
template<class Receipt>
class MenuPortraits {
    using Panels = MenuPanels<Receipt>;
    using Clock = core::SnapshotClock;
    using Bridge = core::MenuBridge;
    using Snapshot = core::RuntimeSnapshot;

public:
    struct Work {
        Receipt receipt;
        core::CancellationSource cancellation;
        Clock::time_point deadline{Clock::now() + std::chrono::seconds{10}};
        Bridge::Opening opening;
        std::uint32_t row;
        Bridge::Actor actor;
        std::atomic_bool started{}, complete{};
        std::string jpeg;

        Work(Receipt r, core::CancellationToken parent, Bridge::Opening page,
             std::uint32_t rid, Bridge::Actor target)
            : receipt(std::move(r)), cancellation(parent), opening(page), row(rid), actor(std::move(target)) {}

        template<class Latest, class Post>
        void run(Latest latest, Post post) noexcept {
            if (started.exchange(true)) return;
            try {
                jpeg = MenuProfileRequest::portrait({receipt->session_id, receipt->playthrough_id,
                    receipt->context_request_id, receipt->generation, receipt->sequence, *receipt->scene, actor},
                    opening, row, [&] {
                        return !cancellation.is_cancelled() && Clock::now() < deadline && latest() == receipt;
                    }, post);
            } catch (...) {
                // Optional display only. Never log image data or retry an uncertain read.
            }
            complete.store(true, std::memory_order_release);
        }
    };

    void close() {
        if (pending_) pending_->cancellation.cancel();
        pending_.reset();
        receipt_.reset();
        actors_.clear();
        next_ = 0;
        visible_ = false;
    }

    void begin(Bridge::Opening page, Receipt receipt, std::vector<Bridge::Actor> actors) {
        close();
        if (!receipt || !page.serial || page.generation != receipt->generation ||
            actors.empty() || actors.size() > 16) return;
        for (const auto& actor : actors)
            if (!Panels::placed(receipt, actor) ||
                std::ranges::count(actors, actor.form, &Bridge::Actor::form) != 1) return;
        opening_ = page;
        actors_ = std::move(actors);
        receipt_ = std::move(receipt);
    }

    bool due(const Receipt& latest) const {
        return receipt_ && (latest != receipt_ || (!pending_ && next_ < actors_.size()) ||
            (pending_ && (pending_->complete.load(std::memory_order_acquire) ||
                Clock::now() >= pending_->deadline || pending_->cancellation.is_cancelled())) ||
            ((visible_ || pending_) && Clock::now() >= check_));
    }

    // Recheck the whole frozen group on capture, including previously displayed rows.
    template<class Submit>
    std::string poll(MenuBridgeCodec& codec, const Snapshot& now, core::CancellationToken parent,
                     const Receipt& latest, Submit submit) {
        if (!receipt_) return {};
        const auto valid = [&](const Bridge::Actor& actor) {
            const auto& rows = now.actors();
            const auto it = std::ranges::find(rows, actor.form, &core::ActorSnapshot::form_id);
            return it != rows.end() && it->alive() && !it->disabled() &&
                std::ranges::count(rows, actor.form, &core::ActorSnapshot::form_id) == 1 &&
                it->playthrough_id() == receipt_->playthrough_id && it->base_form_id() == actor.base &&
                it->origin_plugin() == actor.plugin && it->base_origin_plugin() == actor.base_plugin;
        };
        if (parent.is_cancelled() || parent.generation() != opening_.generation || codec.opening() != opening_ ||
            latest != receipt_ || !Panels::matches(latest, now) || !std::ranges::all_of(actors_, valid)) {
            const bool clear = visible_ && codec.opening() == opening_;
            close();
            return clear ? codec.clear_portraits() : std::string{};
        }
        check_ = Clock::now() + std::chrono::milliseconds{500};
        if (pending_) {
            if (pending_->cancellation.is_cancelled() || Clock::now() >= pending_->deadline) {
                pending_->cancellation.cancel();
                pending_.reset();
                next_ = static_cast<std::uint32_t>(actors_.size());
                return {};
            }
            if (!pending_->complete.load(std::memory_order_acquire)) return {};
            auto work = std::exchange(pending_, {});
            if (work->jpeg.empty()) return {};
            visible_ = true;
            return codec.portrait(work->row, std::move(work->jpeg));
        }
        if (next_ >= actors_.size()) return {};
        const auto index = next_++;
        pending_ = std::make_shared<Work>(receipt_, parent, opening_, index + 1, actors_[index]);
        try {
            if (submit(pending_)) return {};
        } catch (...) {}
        pending_->cancellation.cancel();
        pending_.reset();
        next_ = static_cast<std::uint32_t>(actors_.size());
        return {};
    }

private:
    Receipt receipt_;
    Bridge::Opening opening_{};
    std::vector<Bridge::Actor> actors_;
    std::shared_ptr<Work> pending_;
    Clock::time_point check_{};
    std::uint32_t next_{};
    bool visible_{};
};
}  // namespace synth::client
