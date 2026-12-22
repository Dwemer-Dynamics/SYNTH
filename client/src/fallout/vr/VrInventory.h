#pragma once

#include "actions/gift_menu.hpp"
#include "actions/equipment.hpp"
#include "fallout/flat/flat_order_action.hpp"
#include "fallout/vr/VrEquipment.h"
#include <format>
#include <tuple>

namespace synth::adapters::commonlib {

// Game-thread transaction. Only the short-lived ticket and primitive outcome cross into Papyrus.
class VrInventory final {
    using Clock = core::SnapshotClock;
    using Rows = std::vector<core::InventoryItemSnapshot>;
    using Name = runtime::RuntimeActionName;
    using Status = runtime::RuntimeActionStatus;
    using Result = runtime::RuntimeActionResult;
    using Request = runtime::RuntimeActionRequest;
    struct Job {
        Request request;
        std::uint64_t lifetime;
        std::uint32_t cell, sourceBase, targetBase;
        std::string summary;
        Rows source, target;
        bool shown{}, reviewed{}, approved{}, sent{}, opened{}, closed{}, stopped{};
    };
    inline static std::optional<Job> job;
    // Game thread. A confirmed sale the player approved once; its paired steps need no second approval.
    inline static std::string preapproved;
    inline static bool sampled{};
    inline static std::atomic_bool bound{}, script{};
    inline static std::mutex guard;
    struct Ticket {
        std::string key;
        core::CancellationToken owner;
        Clock::time_point deadline, claimBy;
        std::uint64_t lifetime;
        std::int32_t receipt;
        bool claimed{}, done{}, success{};
    };
    inline static std::optional<Ticket> ticket;

    static void announce(std::monostate, std::string_view key) {
        if (FlatOrderAction::inventory_bootstrap(key)) script.store(true);
    }
    static std::int32_t claim(std::monostate, std::string_view key) {
        std::scoped_lock lock{guard};
        if (!ticket || ticket->key != key || ticket->claimed || ticket->done ||
            !ticket->lifetime || ticket->lifetime != save_context_store.lifetime() ||
            ticket->owner.is_cancelled() || Clock::now() >= ticket->deadline || Clock::now() >= ticket->claimBy) return 0;
        ticket->claimed = true;
        return ticket->receipt;
    }
    static void finished(std::monostate, std::string_view key, std::int32_t receipt, bool ok) {
        std::scoped_lock lock{guard};
        if (!ticket || ticket->key != key || !ticket->claimed || ticket->done || ticket->receipt != receipt) return;
        ticket->success = ok && ticket->lifetime == save_context_store.lifetime() &&
            !ticket->owner.is_cancelled() && Clock::now() < ticket->deadline;
        ticket->done = true;
    }

public:
    // Safe from lifecycle callbacks. Leave game-thread job teardown to the pump.
    // A script already past Claim must terminate before any new writer is admitted.
    static void disarm() {
        std::scoped_lock lock{guard};
        if (ticket && (!ticket->claimed || ticket->done)) ticket.reset();
    }
private:
    static Result stop(std::string reason) {
        retire();
        return {Status::failed, std::move(reason)};
    }
    static Result waiting() {
        Result result{Status::unavailable, "waiting for VR inventory confirmation"};
        result.pending = true;
        return result;
    }
    static bool same(const Rows& a, const Rows& b) {
        return std::ranges::equal(a, b, [](const auto& x, const auto& y) {
            return x.form_id == y.form_id && x.origin_plugin == y.origin_plugin && x.form_type == y.form_type &&
                x.count == y.count && x.display_name == y.display_name && x.equipped == y.equipped;
        });
    }

    // Papyrus addresses base forms. Reject multiple stacks, quest aliases and custom instances.
    static bool simple(RE::Actor& actor, RE::TESBoundObject& object, std::uint32_t count) {
        if (!actor.inventoryList) return false;
        RE::BSTSmartPointer<RE::BGSInventoryItem::Stack> selected;
        {
            const TryReadLock lock{actor.inventoryList->rwLock};
            if (!lock.owns_lock()) return false;
            std::size_t inspected{};
            for (const auto& entry : actor.inventoryList->data) {
                if (++inspected > maximum_inventory_entries) return false;
                if (entry.object != &object) continue;
                const auto& stack = entry.stackData;
                using Flag = RE::BGSInventoryItem::Stack::Flag;
                if (selected || !stack || stack->nextStack || stack->IsEquipped() || stack->GetCount() != count ||
                    stack->flags.any(Flag::kEquipStateLocked) || stack->flags.any(Flag::kTemporary)) return false;
                selected = stack;
            }
        }
        if (!selected) return false;
        if (!selected->extra) return true;
        const TryReadLock lock{selected->extra->extraRWLock};
        return lock.owns_lock() && !selected->extra->extraData.HasType(RE::ExtraAliasInstanceArray::TYPE) &&
            !selected->extra->extraData.HasType(RE::ExtraInstanceData::TYPE);
    }

public:
    static void bind(RE::BSScript::IVirtualMachine& vm) {
        bound = vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "VrInventoryReceiptReady", announce, false)) &&
            vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "ClaimVrInventory", claim, false)) &&
            vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "FinishedVrInventory", finished, false));
    }
    static bool ready() {
        return bound && script && vr_equipment_ready && vr_inventory_ready && FlatOrderAction::verified();
    }
    static void resetSession() {
        script = false;
        preapproved.clear();
        retire();
    }
    static void retire() {
        job.reset();
        disarm();
    }
    static void cancel() {
        if (job) job->stopped = true;
        disarm();
    }
    static void finishFrame() {
        if (!std::exchange(sampled, false)) cancel();
    }
    static bool prompting() { return job && !job->approved && !job->stopped; }
    static void restartReview() {
        if (prompting()) job->shown = job->reviewed = false;
    }
    // Consume two separate dashboard holds, each starting after a neutral sample.
    static std::string prompt(bool hold, bool decline, bool& reset) {
        if (!prompting()) return {};
        auto& j = *job;
        if (!j.shown) {
            j.shown = reset = true;
            return "SYNTH | Hold dashboard to review, tap to decline | " + j.summary;
        }
        if (decline) {
            reset = true;
            cancel();
            return "SYNTH | Declined";
        }
        if (!hold) return {};
        reset = true;
        if (!std::exchange(j.reviewed, true)) return "Hold again to approve | " + j.summary;
        j.approved = true;
        return "SYNTH | Approved";
    }
    // One deliberate semantic answer (VrApproval::answer) instead of the two dashboard holds.
    static void answer(bool yes) {
        if (!prompting()) return;
        if (!yes) cancel();
        else job->shown = job->reviewed = job->approved = true;
    }
    // The steps of the sale carry its action id and are still checked like any other exchange.
    static void preapprove(std::string actionId) { preapproved = std::move(actionId); }
    // The menu observer supplies only window identity and a balanced close. It cannot create an action.
    static void frame(bool menu, std::uint32_t open, bool balancedClose) {
        sampled = true;
        if (!job) return;
        auto& j = *job;
        if (j.request.cancellation.is_cancelled() || Clock::now() >= j.request.deadline ||
            j.lifetime != save_context_store.lifetime()) { retire(); return; }
        if (menu) {
            if (!j.sent || j.request.name != Name::open_inventory || open != j.request.actor.form_id || j.closed) {
                cancel();
                return;
            }
            std::scoped_lock lock{guard};
            if (ticket && ticket->claimed) j.opened = true;
            else j.stopped = true;
        } else if (j.opened && !j.closed) {
            if (balancedClose) j.closed = true;
            else cancel();
        }
    }

    static Result apply(RE::Actor& actor, const Request& r) {
        const bool gift = r.name == Name::open_inventory;
        const bool consume = r.name == Name::consume;
        const bool debit = r.name == Name::take_caps || r.name == Name::take_item;
        const bool caps = r.name == Name::take_caps || r.name == Name::give_caps;
        if (job && (job->request.cancellation.is_cancelled() || Clock::now() >= job->request.deadline ||
                    job->lifetime != save_context_store.lifetime())) retire();
        if (job && (job->request.action_id != r.action_id || job->request.deadline != r.deadline ||
            job->request.cancellation.generation() != r.cancellation.generation() || job->request.name != r.name ||
            job->request.actor.form_id != r.actor.form_id || job->request.amount != r.amount ||
            job->request.recipient.has_value() != r.recipient.has_value() ||
            (r.recipient && job->request.recipient->form_id != r.recipient->form_id) ||
            job->request.item.has_value() != r.item.has_value() || (r.item && !same({*job->request.item}, {*r.item}))))
            return {Status::unavailable, "another VR inventory action owns the controller"};
        if (!ready() || (job && job->stopped) || r.action_id.empty() || r.action_id.size() > 128 ||
            r.cancellation.is_cancelled() || Clock::now() >= r.deadline || !world_ready_for_capture() ||
            !RE::UI::GetSingleton() || !RE::PlayerCharacter::GetSingleton() || r.actor.playthrough_id != playthrough_id() ||
            consume == r.recipient.has_value() || gift == r.item.has_value())
            return stop("VR inventory action unavailable or interrupted");
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* other = consume ? static_cast<RE::Actor*>(player) : RE::TESForm::GetFormByID<RE::Actor>(r.recipient->form_id);
        auto* cell = player->GetParentCell();
        if (!other || !cell || !cell->GetFormID() || &actor == other || (&actor == player) != debit ||
            (gift && other != player) || (!consume && (r.recipient->playthrough_id != r.actor.playthrough_id ||
                (other == player ? "Fallout4.esm" : origin_plugin(*other)) != r.recipient->origin_plugin)))
            return stop("VR inventory participants changed");
        for (auto* a : {&actor, other, static_cast<RE::Actor*>(player)}) {
            if (!a->Get3D() || !a->currentProcess || !a->GetObjectReference() || a->GetParentCell() != cell || a->IsDeleted() ||
                a->IsDead(false) || a->IsDisabled() || a->IsInCombat() || a->lifeState || a->knockState ||
                a->inSyncAnim || a->DoGetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal ||
                (a->niFlags.flags & static_cast<std::uint32_t>(RE::Actor::BOOL_FLAGS::kScenePackage)))
                return stop("VR inventory participant unavailable");
        }
        const auto sourceBase = actor.GetObjectReference()->GetFormID();
        const auto targetBase = other->GetObjectReference()->GetFormID();
        if (!sourceBase || !targetBase || (job && (job->cell != cell->GetFormID() || job->sourceBase != sourceBase ||
            job->targetBase != targetBase))) return stop("VR inventory identity changed");
        if (menu_mode_active()) return gift && job && job->sent ? waiting() : stop("VR inventory interrupted by menu");
        if (job && !job->approved) return waiting();
        if (job && job->sent) {
            bool done{}, success{};
            {
                std::scoped_lock lock{guard};
                done = ticket && ticket->done;
                success = done && ticket->success;
            }
            if (!done || (gift && success && !job->closed)) return waiting();
            if (!success) return stop("VR script did not confirm the operation");
        }
        const auto lifetime = save_context_store.lifetime();
        auto [source, quality] = inventory_snapshot(actor);
        Rows target;
        if (!consume && quality == "complete") std::tie(target, quality) = inventory_snapshot(*other);
        if (lifetime != save_context_store.lifetime() || quality != "complete" || source.size() > 32 || target.size() > 32 || r.cancellation.is_cancelled() ||
            Clock::now() >= r.deadline || menu_mode_active()) return stop("complete VR inventory evidence unavailable");
        if (job && job->sent) {
            bool verified{};
            if (gift) {
                // A balanced withdrawal alone is not a gift. Require a net loss from the player.
                const auto gave = [&](const auto& item) {
                    const auto total = [&](const Rows& rows) {
                        std::uint64_t count{};
                        for (const auto& row : rows) {
                            if (row.form_id == item.form_id && row.origin_plugin == item.origin_plugin &&
                                row.form_type == item.form_type && row.display_name == item.display_name) count += row.count;
                        }
                        return count;
                    };
                    return total(job->target) > total(target);
                };
                verified = actions::gift_menu_exchange_conserved(job->target, job->source, target, source) &&
                    std::ranges::any_of(job->target, gave);
            } else {
                auto selected = [&](Rows rows) {
                    std::erase_if(rows, [&](const auto& row) { return row.form_id != r.item->form_id; });
                    return rows;
                };
                auto rest = [&](Rows rows) {
                    std::erase_if(rows, [&](const auto& row) { return row.form_id == r.item->form_id; });
                    return rows;
                };
                verified = same(rest(job->source), rest(source)) && same(rest(job->target), rest(target)) &&
                    (consume ? actions::consumption_postcondition(selected(job->source), selected(source), *r.item) :
                    actions::transfer_postcondition(selected(job->source), selected(source), selected(job->target),
                        selected(target), *r.item, r.amount) &&
                    actions::gift_menu_exchange_conserved(job->source, job->target, source, target));
            }
            Result result{verified ? Status::succeeded : Status::failed,
                verified ? "VR inventory change verified" : "VR inventory change unconfirmed"};
            runtime::RuntimeInventoryObservation first{r.cancellation.generation(), r.actor, std::move(source), "complete", r.action_id};
            if (consume) result.inventory = std::move(first);
            else {
                runtime::RuntimeInventoryObservation second{r.cancellation.generation(), *r.recipient, std::move(target), "complete", r.action_id};
                if (gift) std::swap(first, second);
                result.transfer.emplace(runtime::RuntimeTransferObservation{std::move(first), std::move(second)});
            }
            retire();
            return result;
        }
        std::uint32_t effect{};
        if (!gift) {
            const auto& item = *r.item;
            auto* object = RE::TESForm::GetFormByID<RE::TESBoundObject>(item.form_id);
            const auto found = std::ranges::find(source, item.form_id, &core::InventoryItemSnapshot::form_id);
            if (!item.valid() || item.equipped || !r.amount || r.amount > item.count || r.amount > 1000000 ||
                !object || origin_plugin(*object) != item.origin_plugin || !object->GetPlayable(nullptr) ||
                !(object->Is(RE::ENUM_FORM_ID::kWEAP) || object->Is(RE::ENUM_FORM_ID::kARMO) ||
                  object->Is(RE::ENUM_FORM_ID::kAMMO) || object->Is(RE::ENUM_FORM_ID::kMISC) ||
                  object->Is(RE::ENUM_FORM_ID::kALCH) || object->Is(RE::ENUM_FORM_ID::kBOOK) ||
                  object->Is(RE::ENUM_FORM_ID::kKEYM)) ||
                found == source.end() || !same({*found}, {item}) || !simple(actor, *object, item.count) ||
                caps != (item.form_id == 0xF) || (caps && (item.origin_plugin != "Fallout4.esm" ||
                    !object->Is(RE::ENUM_FORM_ID::kMISC)))) return stop("VR inventory stack unavailable");
            if (consume) {
                auto* potion = object->As<RE::AlchemyItem>();
                if (r.amount != 1 || !potion || item.form_type != 0x30 || potion->listOfEffects.empty() ||
                    potion->listOfEffects.size() > 128 || !potion->listOfEffects.data() ||
                    !std::ranges::all_of(potion->listOfEffects, [](auto* entry) { return entry && entry->effectSetting; }) ||
                    !(effect = potion->listOfEffects[0]->effectSetting->GetFormID()))
                    return stop("VR consumption requires an observable effect");
            }
        }
        const auto label = [&](RE::Actor& a) {
            return &a == player ? std::string{"Player"} :
                std::format("{} [{:08X}]", bounded_label(a.GetDisplayFullName()), a.GetFormID());
        };
        const auto summary = gift ? "Exchange with " + label(actor) :
            std::format("{} {} x{} {} [{:08X}]", label(actor), consume ? "uses" : "gives", r.amount,
                r.item->display_name, r.item->form_id) +
            (consume ? "" : " to " + label(*other));
        if (summary.size() > 150 || summary.find_first_of("\r\n<>") != std::string::npos)
            return stop("VR approval cannot show the complete request");
        if (!job) {
            std::scoped_lock lock{guard};
            if (ticket && !ticket->done) return {Status::unavailable, "previous VR operation still draining"};
            ticket.reset();
            job.emplace(Job{r, lifetime, cell->GetFormID(), sourceBase, targetBase,
                summary, std::move(source), std::move(target)});
            if (!preapproved.empty() && preapproved == r.action_id) job->shown = job->reviewed = job->approved = true;
            return waiting();
        }
        if (summary != job->summary || !same(source, job->source) || !same(target, job->target) ||
            job->lifetime != save_context_store.lifetime()) return stop("VR inventory changed during approval");
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        std::random_device entropy;
        const auto key = std::format("{}-{}-{}-{}", entropy(), entropy(), entropy(), entropy());
        // Only the winning VM stack receives the nonzero receipt needed to release this writer.
        const auto receipt = std::uniform_int_distribution<std::int32_t>{1, 0x7fffffff}(entropy);
        {
            std::scoped_lock lock{guard};
            ticket.emplace(Ticket{key, r.cancellation, r.deadline, Clock::now() + std::chrono::seconds{2},
                job->lifetime, receipt});
        }
        job->sent = true;
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        const auto id = [](std::uint32_t value) { return static_cast<std::int32_t>(value); };
        if (!vm || !vm->DispatchStaticCall("SYNTHWait", "VrInventoryByFormIds", callback, key,
            id(actor.GetFormID()), id(other->GetFormID()), id(cell->GetFormID()), id(gift ? 0 : r.item->form_id),
            id(r.amount), id(effect), id(gift ? 0 : r.item->count))) return stop("VR inventory dispatch failed");
        return waiting();
    }
};

} // namespace synth::adapters::commonlib
