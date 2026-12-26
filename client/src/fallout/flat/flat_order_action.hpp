#pragma once
#include "client/order_action.hpp"
#include "fallout/commonlib_capture.hpp"
#include "fallout/fallout_runtime.hpp"
#include "fallout/seat_order.hpp"
#include "fallout/wait_recovery.hpp"
#if !defined(SYNTH_WITH_F4SEVR)
#include "fallout/flat/flat_wait_package.hpp"
#include <RE/T/TESFurniture.h>
#endif
#include <atomic>
#include <algorithm>
#include <array>
#include <bit>
#include <cmath>
#include <mutex>
#include <random>
#include <unordered_map>

namespace synth::adapters::commonlib {
// Companion orders: Follow, Stop Following, Take a Seat and Set Pace (docs/design/COMPANION-ORDERS.md). Each order fills one
// slot of SYNTH.esp's SYNTH_OrderOwnership quest through SYNTHWait.OrderByFormIds: a follow alias (Follow the player), or a
// sit alias plus the seat it sits on. Set Pace moves a held Follow order to that slot's walk, jog or run follow alias (or
// back to the default one); every new order and every release starts again at the default pace. Follow an actor fills the
// slot's follow-actor alias with the NPC and its follow-target alias with the named actor (aliases 24 and 28 + slot). One
// script call is in flight at a time; the VM sees a random ticket and form IDs only.
// Success is read from the game afterwards (active owned package, sit state), never from the script's answer alone.
// Orders do not survive a load or a new session: the first tick of a new session clears every order alias.
class FlatOrderAction final {
    using Status=runtime::RuntimeActionStatus;
    using Name=runtime::RuntimeActionName;
    // pace is a job's mode only: a slot holding a Follow order keeps Mode::follow while its pace changes.
    enum class Mode : unsigned char { none, follow, sit, release, pace, follow_actor, wait };
    static constexpr std::uint32_t kQuest=0xC00, kExtraQuest=0xE00;
    static constexpr double kFollowActorRadius=1024.0;
    static constexpr std::size_t kBaseSlots=client::kBaseOrderSlots;
#if defined(SYNTH_WITH_F4SEVR)
    static constexpr std::size_t kSlots=client::kBaseOrderSlots;
#else
    static constexpr std::size_t kSlots=client::kTotalOrderSlots;
#endif
    static constexpr float kSeatRadius=1500.0F;
    inline static float seat_search_radius_{1500.0F};
    inline static float seat_max_height_delta_{256.0F};
    inline static double seat_duration_game_hours_{6.0};
    inline static bool seat_allow_owned_{true};
    inline static bool seat_ground_fallback_{true};
    // Fallout4.esm furniture keywords: chair, bar stool and couch sit animations; sleep furniture is never a seat.
    static constexpr std::array<std::uint32_t,3> kSeatKeywords{0x030BB2,0x074EC7,0x10013D};
    static constexpr std::uint32_t kSleepKeyword=0x021B18;
    struct Command { runtime::RuntimeActionRequest request; std::optional<runtime::RuntimeActionResult> result; };
    struct Slot {
        // target: the actor a follow_actor order follows.
        std::uint32_t form{},seat{},target{};
        runtime::RuntimeActorIdentity identity;
        Mode mode{Mode::none};
        bool dirty{},applied{};
        // The Follow order's pace (0 default, 1 walk, 2 jog, 3 run); pace_change sends it as the next script call.
        std::uint8_t pace{};
        bool pace_change{};
        std::string command;
        std::uint64_t seat_started_ticks{};
        runtime::SeatOrderWatch watch{};
#if defined(SYNTH_WITH_F4SEVR)
        // Retain the Wait identity through release, including retries after a lost actor.
        std::optional<core::CancellationToken> wait_session;
        runtime::WaitSettleClock settling;
        runtime::WaitHoldClock lease;
        core::Vec3 anchor{};
        std::uint32_t cell{};
#endif
    };
    struct Observation { std::uint32_t active{}; bool owned{}; std::int32_t sit{}; };
    struct Job {
        std::string ticket;
        std::size_t slot{};
        Mode mode{Mode::none};
        bool reset{},done{},success{};
        core::SnapshotClock::time_point started;
        std::optional<Observation> observation;
        // A follow or sit call made for a waiting request: the script installs nothing once that request is over.
        std::optional<core::CancellationToken> owner;
#if defined(SYNTH_WITH_F4SEVR)
        std::optional<core::CancellationToken> wait_session;
#endif
        core::SnapshotClock::time_point deadline{core::SnapshotClock::time_point::max()};
    };
    inline static std::mutex mutex_;
    inline static std::optional<Job> job_;
    static std::array<Slot,kSlots> slots_;
    inline static std::unordered_map<std::string,Command> commands_;
    inline static bool initialized_{};
    inline static std::atomic_bool bound_{};
#if defined(SYNTH_WITH_F4SEVR)
    inline static bool mapped_{};
    // A retired stack may already have passed CurrentOrder. Only its terminal callback permits another writer.
    inline static std::string draining_ticket_;
    inline static bool bootstrap_admitted_{},wait_admitted_{};
    inline static std::size_t next_slot_{};
    inline static std::array<core::SnapshotClock::time_point,kSlots> retry_after_{};
    inline static core::SnapshotClock::time_point bootstrap_deadline_{};
    static void begin_bootstrap(core::SnapshotClock::time_point now) {
        if (bootstrap_deadline_==core::SnapshotClock::time_point{}) bootstrap_deadline_=now+std::chrono::seconds{2};
    }
#endif
    inline static core::SnapshotClock::time_point next_tick_{};

    static bool current(std::monostate,std::string_view ticket) {
        std::scoped_lock lock{mutex_};
        const auto now=core::SnapshotClock::now();
        return job_ && job_->ticket==ticket && !job_->done &&
#if defined(SYNTH_WITH_F4SEVR)
            (!job_->wait_session || !job_->wait_session->is_cancelled()) &&
#endif
            now<job_->started+std::chrono::seconds{30} &&
            (!job_->owner || (!job_->owner->is_cancelled() && now<job_->deadline));
    }
    static void finished(std::monostate,std::string_view ticket,bool success) {
        std::scoped_lock lock{mutex_};
#if defined(SYNTH_WITH_F4SEVR)
        if (!draining_ticket_.empty() && ticket==draining_ticket_) {
            draining_ticket_.clear();
            return;
        }
#endif
        if (!job_ || job_->ticket!=ticket || job_->done) return;
        const auto now=core::SnapshotClock::now();
        job_->done=true;
        job_->success=success &&
#if defined(SYNTH_WITH_F4SEVR)
            (!job_->wait_session || !job_->wait_session->is_cancelled()) &&
#endif
            now<job_->started+std::chrono::seconds{30} &&
            (!job_->owner || (!job_->owner->is_cancelled() && now<job_->deadline));
#if defined(SYNTH_WITH_F4SEVR)
        if (!job_->reset && job_->mode!=Mode::release)
            job_->success=job_->success && job_->observation && job_->observation->owned;
#endif
    }
    static void observed(std::monostate,std::string_view ticket,std::int32_t active,bool owned,std::int32_t sit) {
        std::scoped_lock lock{mutex_};
        if (job_ && job_->ticket==ticket && !job_->done) job_->observation=Observation{std::bit_cast<std::uint32_t>(active),owned,sit};
    }
    static std::uint32_t form(std::uint32_t local) {
        auto* data=RE::TESDataHandler::GetSingleton();
        auto* found=data?data->LookupForm(local,"SYNTH.esp"):nullptr;
#if defined(SYNTH_WITH_F4SEVR)
        if (!found || !found->Is((local==kQuest || local==0x801) ? RE::TESQuest::FORM_ID : RE::TESPackage::FORM_ID)) return 0;
#endif
        return found?found->GetFormID():0;
    }
    static bool same_plugin(std::string_view a,std::string_view b) {
        const auto fold=[](unsigned char c){return c>='A'&&c<='Z'?c+('a'-'A'):c;};
        return std::ranges::equal(a,b,[&](unsigned char x,unsigned char y){return fold(x)==fold(y);});
    }
    // The slot's own Follow, Sit and Follow-Actor packages (0..3 in 0xC00, 4..19 in 0xE00), or 0 when absent.
    static std::uint32_t follow_form(std::size_t index,std::uint8_t pace) {
        const auto local=client::order_follow_local_id(index,pace);
        return local!=0 ? form(local) : 0;
    }
    static std::uint32_t sit_form(std::size_t index) {
        const auto local=client::order_sit_local_id(index);
        return local!=0 ? form(local) : 0;
    }
    static std::uint32_t follow_actor_form(std::size_t index) {
        const auto local=client::order_follow_actor_local_id(index);
        return local!=0 ? form(local) : 0;
    }
    static double distance(const RE::TESObjectREFR& a,const RE::TESObjectREFR& b) {
        const auto p=point(a.GetPosition()),q=point(b.GetPosition());
        const auto dx=p.x-q.x,dy=p.y-q.y,dz=p.z-q.z;
        return std::sqrt(dx*dx+dy*dy+dz*dz);
    }
    static bool same_area(const RE::TESObjectREFR& a,const RE::TESObjectREFR& b) {
        const auto* x=a.GetParentCell();const auto* y=b.GetParentCell();
        return x && y && (x==y || (!x->IsInterior() && !y->IsInterior() && x->worldSpace && x->worldSpace==y->worldSpace));
    }
    static bool live(RE::Actor& actor) {
        return !actor.IsDead(false) && !actor.IsDeleted() && !actor.IsDisabled() && actor.Get3D() && actor.currentProcess;
    }
    // The nearest seat in the NPC's cell that this order has not tried and that has not recently failed.
    static RE::TESObjectREFR* nearest_seat(RE::Actor& actor,const std::vector<std::uint32_t>& skipped) {
        auto* data=RE::TESDataHandler::GetSingleton();
        if (!data) return nullptr;
        std::array<RE::BGSKeyword*,3> seats{};
        for (std::size_t i=0;i<seats.size();++i) seats[i]=data->LookupForm<RE::BGSKeyword>(kSeatKeywords[i],"Fallout4.esm");
        auto* sleep=data->LookupForm<RE::BGSKeyword>(kSleepKeyword,"Fallout4.esm");
        RE::TESObjectREFR* best{};double best_distance{};
        const auto consider=[&](RE::TESObjectREFR* ref) {
            auto* base=ref?ref->GetObjectReference():nullptr;
            auto* furniture=base?base->As<RE::TESFurniture>():nullptr;
            if (!furniture || furniture->markersArray.size()==0 || ref->IsDeleted() || ref->IsDisabled() ||
                !same_area(actor,*ref) || std::ranges::find(skipped,ref->GetFormID())!=skipped.end() ||
                (sleep && furniture->HasKeyword(sleep)) ||
                std::ranges::none_of(seats,[&](auto* keyword){return keyword && furniture->HasKeyword(keyword);}))
                return;
            if (std::abs(ref->GetPosition().z - actor.GetPosition().z) > seat_max_height_delta_) return;
#if !defined(SYNTH_WITH_F4SEVR)
            if (!seat_allow_owned_) {
                if (const auto* owner = ref->GetOwner(); owner && owner != actor.GetNPC() && owner != &actor) return;
            }
#endif
            const auto gap=distance(actor,*ref);
            if (std::isfinite(gap) && gap<=seat_search_radius_ && (!best || gap<best_distance)) { best=ref;best_distance=gap; }
        };
#if defined(SYNTH_WITH_F4SEVR)
        auto* cell=actor.GetParentCell();
        if (!cell || !sleep) return nullptr;
        std::vector<RE::NiPointer<RE::TESObjectREFR>> references;
        {
            const TrySpinLock lock{cell->spinLock};
            if (!lock.owns_lock()) return nullptr;
            std::size_t inspected{};
            for (const auto& ref:cell->references) {
                if (inspected++>=maximum_cell_references) break;
                if (ref) references.push_back(ref);
            }
        }
        for (const auto& ref:references) consider(ref.get());
#else
        auto* tes=RE::TES::GetSingleton();
        if (!tes) return nullptr;
        tes->ForEachReferenceInRange(&actor,seat_search_radius_,[&](RE::TESObjectREFR* ref) {
            consider(ref);
            return RE::BSContainer::ForEachResult::kContinue;
        });
#endif
        return best;
    }
    static runtime::RuntimeActionResult pending(std::string detail) { return {Status::unavailable,std::move(detail),{},{},true}; }
    // Stores the result for the slot's waiting command; the order observation is attached only to a success.
    static void complete(Slot& slot,Status status,std::string detail,std::uint32_t package=0) {
        const auto it=commands_.find(slot.command);
        slot.command.clear();
        if (it==commands_.end() || it->second.result) return;
        const auto& request=it->second.request;
        runtime::RuntimeActionResult result{status,std::move(detail)};
#if defined(SYNTH_WITH_F4SEVR)
        if (slot.wait_session) {
            if (status==Status::succeeded) {
                const bool held=request.name==Name::wait_here;
                result.wait=runtime::RuntimeWaitObservation{request.cancellation.generation(),request.actor,
                    request.action_id,request.name,held,false,package,held};
                if (!result.wait->confirms_success(request) || slot.wait_session->is_cancelled())
                    result={Status::failed,"Wait no longer belongs to this request"};
            }
            it->second.result=std::move(result);
            return;
        }
#endif
        const bool follows=request.name==Name::follow_player || request.name==Name::set_pace;
        if (status==Status::succeeded) {
            result.order=runtime::RuntimeOrderObservation{request.cancellation.generation(),request.actor,
                request.action_id,request.name,follows,request.name==Name::take_a_seat,
                request.name==Name::stop_following || request.name==Name::end_order,package,request.name==Name::take_a_seat?slot.seat:0,
                request.name==Name::set_pace?slot.pace:std::uint8_t{}};
            if (request.name==Name::follow_actor) { result.order->follows_actor=true;result.order->target_form=slot.target; }
        }
        if (status==Status::succeeded && !result.order->confirms_success(request))
            result={Status::failed,"the order's game state was not observed for this request"};
        it->second.result=std::move(result);
    }
    static void release(Slot& slot,std::string reason) {
        if (!slot.command.empty() && slot.mode!=Mode::release) complete(slot,Status::failed,std::move(reason));
        slot.mode=Mode::release;slot.dirty=true;
    }
    // Sends the NPC to the next seat, or ends the order when no seat is left to try.
    static void next_seat(Slot& slot,RE::Actor& actor,std::chrono::steady_clock::time_point now) {
        auto* seat=slot.watch.next_kind()==runtime::SeatKind::furniture?nearest_seat(actor,slot.watch.skipped(now)):nullptr;
        if (!seat) { release(slot,"there is no free seat the NPC can reach");return; }
        slot.watch.target(runtime::SeatKind::furniture,seat->GetFormID(),static_cast<float>(distance(actor,*seat)),now);
        slot.seat=seat->GetFormID();slot.dirty=true;slot.applied=false;
    }
    // An order still awaiting its game state when its request expires or is cancelled reports that and is released, so
    // the NPC does not keep following or walk off to sit after the server has given up on it. A pending release continues.
    static void expire(Slot& slot,core::SnapshotClock::time_point now) {
        const auto it=commands_.find(slot.command);
        if (it==commands_.end() || it->second.result) return;
        const auto& request=it->second.request;
        const bool expired=now>=request.deadline;
        if (!expired && !request.cancellation.is_cancelled()) return;
        if (request.name==Name::set_pace) {
            // The Follow order stays; it goes back to the default pace so its state is known.
            complete(slot,expired?Status::timed_out:Status::unavailable,expired?"pace change expired; the NPC keeps following at the default pace"
                : "pace change cancelled; the NPC keeps following at the default pace");
            slot.pace=0;slot.pace_change=false;slot.dirty=true;slot.applied=false;
            return;
        }
        const bool releasing=slot.mode==Mode::release;
        complete(slot,expired?Status::timed_out:Status::unavailable,std::string{expired?"order expired":"order cancelled"}+
            (releasing?"; SYNTH's own order is still being released":"; SYNTH's own order is being released"));
        if (!releasing) { slot.mode=Mode::release;slot.dirty=true; }
    }
#if defined(SYNTH_WITH_F4SEVR)
    // VR writes only the first four Wait slots. Never take over a legacy holder.
    static bool wait_aliases_match(const Slot* slot=nullptr) {
        auto* data=RE::TESDataHandler::GetSingleton();
        auto* quest=data ? data->LookupForm<RE::TESQuest>(0x801,"SYNTH.esp") : nullptr;
        if (!quest) return false;
        const auto first=slot ? static_cast<std::uint32_t>(slot-slots_.data()) : 0U;
        const auto end=slot ? first+1U : static_cast<std::uint32_t>(kSlots);
        {
            const TryReadLock lock{quest->aliasAccessLock};
            if (!lock.owns_lock() || quest->aliases.size()!=512) return false;
            for (auto i=first;i<end;++i) for (auto id:{i,256U+i}) {
                const auto* alias=quest->aliases[id];
                if (!alias || alias->owningQuest!=quest || alias->aliasID!=id) return false;
            }
        }
        for (auto i=first;i<end;++i) for (auto id:{i,256U+i}) {
            RE::ObjectRefHandle handle;
            if (quest->GetAliasedRef(&handle,id)!=&handle) return false;
            if (slot && slot->mode==Mode::wait && id==i) {
                const auto ref=handle.get();
                if (!ref || ref->GetFormID()!=slot->form) return false;
            } else if (handle) return false;
        }
        return true;
    }
    // Check the authored alias layout under its lock, then resolve handles outside it.
    // The VM answer alone cannot establish the actor, seat or leader of a live package.
    static bool aliases_match(const Slot* slot=nullptr) {
        auto* data=RE::TESDataHandler::GetSingleton();
        auto* quest=data ? data->LookupForm<RE::TESQuest>(kQuest,"SYNTH.esp") : nullptr;
        if (!quest) return false;
        {
            const TryReadLock lock{quest->aliasAccessLock};
            if (!lock.owns_lock() || quest->aliases.size()!=32) return false;
            for (std::uint32_t id=0;id<32;++id) {
                const auto* alias=quest->aliases[id];
                if (!alias || alias->owningQuest!=quest || alias->aliasID!=id) return false;
            }
        }
        std::array<std::uint32_t,8> expected{};
        if (slot && slot->mode==Mode::follow) expected[slot->pace ? 2+slot->pace : 0]=slot->form;
        if (slot && slot->mode==Mode::sit) { expected[1]=slot->form;expected[2]=slot->seat; }
        if (slot && slot->mode==Mode::follow_actor) { expected[6]=slot->form;expected[7]=slot->target; }
        for (std::uint32_t id=0;id<32;++id) {
            if (slot && id%kSlots!=static_cast<std::size_t>(slot-slots_.data())) continue;
            RE::ObjectRefHandle handle;
            if (quest->GetAliasedRef(&handle,id)!=&handle) return false;
            const auto wanted=expected[id/kSlots];
            if (!wanted) {
                if (handle) return false;
            } else {
                const auto ref=handle.get();
                if (!ref || ref->GetFormID()!=wanted) return false;
            }
        }
        return true;
    }
#endif
    static void finish_job(Job& job,core::SnapshotClock::time_point now) {
        if (job.reset) {
#if defined(SYNTH_WITH_F4SEVR)
            job.success=job.success && aliases_match();
            // An older order script never attests the optional Wait reset.
            wait_admitted_=job.success && job.observation && job.observation->owned && wait_aliases_match();
            // A delayed frame can consume a successful callback after the offer window has closed.
            if (job.success && now<bootstrap_deadline_ && core::SnapshotClock::now()<bootstrap_deadline_)
                bootstrap_admitted_=true;
#endif
            initialized_=job.success;
            if (!job.success) next_tick_=now+std::chrono::seconds{5};
#if defined(SYNTH_WITH_F4SEVR)
            spdlog::info("SYNTH VR order aliases reset: {}",job.success);
#else
            REX::INFO("SYNTH orders: order aliases reset {}",job.success?"confirmed":"failed; retry deferred");
#endif
            return;
        }
        auto& slot=slots_[job.slot];
        if (job.mode==Mode::pace) {
            // Only while this pace change is still the slot's waiting command; a newer order or an expiry replaced it.
            const auto it=commands_.find(slot.command);
            if (slot.mode!=Mode::follow || slot.pace_change || it==commands_.end() || it->second.request.name!=Name::set_pace) return;
            if (job.success) { slot.applied=true;return; }
            // Refused: put the Follow order back at the default pace rather than guess which alias holds the NPC.
            complete(slot,Status::failed,"the game refused the pace; the NPC keeps following at the default pace");
            slot.pace=0;slot.dirty=true;
            return;
        }
        if (job.mode!=slot.mode) return; // A newer order replaced this one; its own call follows.
        if (job.mode==Mode::release && !job.success) {
            slot.dirty=true;
#if defined(SYNTH_WITH_F4SEVR)
            retry_after_[job.slot]=now+std::chrono::seconds{2};
#else
            next_tick_=now+std::chrono::seconds{2};
#endif
            return;
        }
        if (job.success) { slot.applied=true;return; } // A release is confirmed by supervise() from the package.
#if !defined(SYNTH_WITH_F4SEVR)
        if (job.observation) REX::INFO("SYNTH orders: slot {} refused; package {:08X}, alias owned {}, sit state {}",job.slot,
            job.observation->active,job.observation->owned,job.observation->sit);
#endif
        auto* actor=RE::TESForm::GetFormByID<RE::Actor>(slot.form);
        if (job.mode==Mode::sit && actor) {
            slot.watch.mark_failed(runtime::SeatReason::seat_taken,std::chrono::steady_clock::now());
            next_seat(slot,*actor,std::chrono::steady_clock::now());
        } else release(slot,job.mode==Mode::follow_actor?"target_unavailable: the game refused the actor to follow":"the game refused the order");
    }
    // Sample the running package under its own lock. A busy lock cannot prove release.
#if defined(SYNTH_WITH_F4SEVR)
    static bool is_order_package(std::uint32_t id) {
        if (!id) return false;
        const auto first=form(0x900);
        if (first && id>=first && id-first<256) return true;
        for (std::size_t i=0;i<kSlots;++i) {
            if (id==sit_form(i) || id==follow_actor_form(i)) return true;
            for (std::uint8_t pace=0;pace<=3;++pace) if (id==follow_form(i,pace)) return true;
        }
        return false;
    }
    static std::optional<std::uint32_t> active_package_id(RE::Actor& actor,bool releasing=false) {
        auto* process=actor.currentProcess;if(!process)return {};
        std::optional<TrySpinLock> run;
        std::uint32_t once{};
        if(process->middleHigh) {
            auto& holder=process->middleHigh->runOncePackage;
            run.emplace(holder.packageLock);if(!run->owns_lock())return {};
            if (holder.package && !releasing) return holder.package->GetFormID();
            if (holder.package) once=holder.package->GetFormID();
        }
        std::uint32_t regular{};
        {
            const TrySpinLock lock{process->currentPackage.packageLock};
            if(!lock.owns_lock())return {};
            if (process->currentPackage.package) regular=process->currentPackage.package->GetFormID();
        }
        run.reset();
        return is_order_package(once) ? once : regular;
    }
#else
    static std::optional<std::uint32_t> active_package_id(RE::Actor& actor) {
        return FlatWaitPackage::active_package_id(actor);
    }
#endif
#if defined(SYNTH_WITH_F4SEVR)
    static runtime::WaitPhysicalProof wait_proof(const Slot& slot, RE::Actor& actor) {
        runtime::WaitPhysicalProof proof;
        auto* player=RE::PlayerCharacter::GetSingleton();
        proof.actor_available=player && live(actor) && actor.lifeState==0 && !actor.IsInCombat() &&
            !actor.GetHostileToActor(player) && !actor.knockState && !actor.inSyncAnim &&
            !actor.boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage) &&
            same_plugin(origin_plugin(actor),slot.identity.origin_plugin) && playthrough_id()==slot.identity.playthrough_id;
        if (!proof.actor_available) return proof;
        const auto* cell=actor.GetParentCell();
        proof.same_cell=cell && cell->GetFormID()==slot.cell;
        const auto p=point(actor.GetPosition());
        proof.distance=std::hypot(p.x-slot.anchor.x,p.y-slot.anchor.y,p.z-slot.anchor.z);
        proof.speed=actor.DoGetCurrentSpeed();
        proof.target_owned=wait_aliases_match(&slot) && aliases_match(&slot);
        const auto package=active_package_id(actor);
        proof.package_observed=package.has_value();
        proof.owned_package=package.value_or(0);
        proof.package_owned=proof.owned_package==form(0x900U+static_cast<std::uint32_t>(&slot-slots_.data()));
        return proof;
    }
#endif
    // Reads the game's state for one applied order: confirms its receipt, retries a seat, or ends the order.
    static void supervise(Slot& slot,[[maybe_unused]] core::SnapshotClock::time_point frame) {
        auto* actor=RE::TESForm::GetFormByID<RE::Actor>(slot.form);
        if (slot.mode==Mode::release) {
            // Released once the aliases are clear and no SYNTH order package is active; otherwise clear them again.
#if defined(SYNTH_WITH_F4SEVR)
            if (slot.wait_session && !wait_aliases_match(&slot)) { slot.dirty=true;return; }
            if (!aliases_match(&slot)) { slot.dirty=true;return; }
            if (slot.wait_session) {
                if (!actor || !live(*actor) || actor->lifeState!=0) {
                    // Both alias sets are clear. Reuse the slot after expiry without attesting release.
                    if (slot.command.empty()) slot={};
                    return;
                }
                if (slot.identity.playthrough_id!=playthrough_id() ||
                    !same_plugin(origin_plugin(*actor),slot.identity.origin_plugin)) return;
            } else if (!actor || !actor->currentProcess) {
                if (slot.command.empty() && (!actor || actor->IsDeleted() || actor->IsDead(false))) slot={};
                return;
            }
            const auto package=active_package_id(*actor,true);
            if (!package) return;
            if (is_order_package(*package)) { slot.dirty=true;return; }
#else
            const auto package=actor && actor->currentProcess ? active_package_id(*actor) : std::optional<std::uint32_t>{0};
            if (!package) return;
            const auto index=static_cast<std::size_t>(&slot-slots_.data());
            bool owned=*package==sit_form(index) || *package==follow_actor_form(index);
            for (std::uint8_t pace=0;pace<=3;++pace) owned=owned || *package==follow_form(index,pace);
            if (*package!=0 && owned) { slot.dirty=true;return; }
#endif
            complete(slot,Status::succeeded,"SYNTH's own order was released; any native follower role is unchanged");
            slot={};
            return;
        }
        if (!actor || actor->IsDead(false) || actor->IsDeleted() || actor->IsDisabled()) { release(slot,"the NPC is gone");return; }
#if defined(SYNTH_WITH_F4SEVR)
        if (slot.mode==Mode::wait) {
            const auto proof=wait_proof(slot,*actor);
            if (!proof.actor_available || !proof.same_cell || !std::isfinite(proof.distance) ||
                proof.distance>64 || (slot.lease.started() && !proof.held())) {
                release(slot,"Wait interrupted or ownership lost");
            } else if (!slot.lease.started() && slot.settling.observe(proof,frame)) {
                slot.lease.start(frame);
                complete(slot,Status::succeeded,"Wait verified",proof.owned_package);
            }
            return;
        }
#endif
        if (slot.mode==Mode::follow_actor) {
            auto* target=RE::TESForm::GetFormByID<RE::Actor>(slot.target);
            if (!target || target->IsDead(false) || target->IsDeleted() || target->IsDisabled()) {
                release(slot,"target_unavailable: the actor to follow is gone");
                return;
            }
        }
        if (!actor->Get3D() || !actor->currentProcess) return; // Unloaded for now; the package resumes when it loads.
        const auto package=active_package_id(*actor);
        if (!package) return;
#if defined(SYNTH_WITH_F4SEVR)
        if (!slot.command.empty() && !aliases_match(&slot)) return;
#endif
        if (slot.mode==Mode::follow) {
            const auto expected=follow_form(static_cast<std::size_t>(&slot-slots_.data()),slot.pace);
            if (!slot.command.empty() && expected!=0 && *package==expected)
                complete(slot,Status::succeeded,"the NPC is following the player under SYNTH's own package",*package);
            return;
        }
        if (slot.mode==Mode::follow_actor) {
            const auto expected=follow_actor_form(static_cast<std::size_t>(&slot-slots_.data()));
            if (!slot.command.empty() && expected!=0 && *package==expected)
                complete(slot,Status::succeeded,"the NPC is following the named actor under SYNTH's own package",*package);
            return;
        }
        auto* player=RE::PlayerCharacter::GetSingleton();
        auto* seat=RE::TESForm::GetFormByID<RE::TESObjectREFR>(slot.seat);
        const auto expected=sit_form(static_cast<std::size_t>(&slot-slots_.data()));
        const bool seated=expected!=0 && *package==expected && actor->DoGetSitSleepState()==RE::SIT_SLEEP_STATE::kIsSitting;
        runtime::SeatSample sample{!player || !same_area(*actor,*player),seat && !seat->IsDeleted() && !seat->IsDisabled(),seated,
            1,seat?static_cast<float>(distance(*actor,*seat)):0.0F};
        const auto now=std::chrono::steady_clock::now();
        const auto ticks=game_time_ticks();
        const auto max_ticks=static_cast<std::uint64_t>(std::llround(
            std::clamp(seat_duration_game_hours_,0.5,72.0)*(10'000'000.0/24.0)));
        if (slot.seat_started_ticks>0 && ticks>slot.seat_started_ticks &&
            (ticks-slot.seat_started_ticks)>=max_ticks) {
            release(slot,"seat duration elapsed");
            return;
        }
        runtime::SeatReason reason{};
        const auto step=slot.watch.check(sample,now,reason);
        if (seated && !slot.command.empty()) complete(slot,Status::succeeded,"the NPC sat down on the chosen seat",*package);
        if (step==runtime::SeatStep::retry) {
            slot.watch.mark_failed(reason,now);
            next_seat(slot,*actor,now);
        } else if (step==runtime::SeatStep::finish) release(slot,"the NPC did not reach a seat in time");
    }
    static void dispatch(Job job,std::int32_t mode,std::int32_t actor,std::int32_t seat) {
        auto* game=RE::GameVM::GetSingleton();const auto vm=game?game->GetVM():nullptr;
        std::random_device entropy;for(int i=0;i<4;++i)job.ticket+=std::to_string(entropy())+"-";
        const auto ticket=job.ticket;const bool reset=job.reset;const auto slot=static_cast<std::int32_t>(job.slot);
        { std::scoped_lock lock{mutex_};job_=std::move(job); }
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        const bool queued=vm && (reset ? vm->DispatchStaticCall("SYNTHWait","ResetOrdersByFormId",callback,ticket)
#if defined(SYNTH_WITH_F4SEVR)
            : mode==5 || mode==6 ? vm->DispatchStaticCall("SYNTHWait","VrWaitByFormIds",callback,ticket,mode,slot,actor,seat)
#endif
            : vm->DispatchStaticCall("SYNTHWait","OrderByFormIds",callback,ticket,mode,slot,actor,seat));
        if (!queued) finished({},ticket,false);
    }
public:
    static bool bind(RE::BSScript::IVirtualMachine& vm) {
        bool ok=vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait","CurrentOrder",current,false));
        ok&=vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait","FinishedOrder",finished,false));
        ok&=vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait","ObservedOrder",observed,false));
        bound_=ok;
        return ok;
    }
#if !defined(SYNTH_WITH_F4SEVR)
    static bool available_for_schedule(std::uint32_t actor) {
        return initialized_ && std::ranges::none_of(slots_, [actor](const Slot& slot) {
            return slot.form == actor || slot.target == actor;
        });
    }
    // Configure [Seat] search/duration preferences from SYNTH_mcm.ini on the game thread.
    static void configure_seat(std::uint32_t search_radius, std::uint32_t max_height_delta,
                               double duration_game_hours, bool allow_owned, bool ground_fallback) noexcept {
        seat_search_radius_ = static_cast<float>(std::clamp(search_radius, 100U, 8100U));
        seat_max_height_delta_ = static_cast<float>(std::clamp(max_height_delta, 50U, 1000U));
        seat_duration_game_hours_ = std::clamp(duration_game_hours, 0.5, 72.0);
        seat_allow_owned_ = allow_owned;
        seat_ground_fallback_ = ground_fallback;
    }

    // Release any active SYNTH companion order (Follow, Follow Actor, Sit, Pace) on actor_form_id.
    // Returns true only when an active order slot was held and queued for release.
    [[nodiscard]] static bool release_for_actor(std::uint32_t actor_form_id) {
        if (!initialized_ || actor_form_id == 0) return false;
        bool released_any = false;
        for (auto& slot : slots_) {
            if (slot.form == actor_form_id && slot.mode != Mode::none && slot.mode != Mode::release) {
                release(slot, "player_reset");
                released_any = true;
            }
        }
        return released_any;
    }

    // Release any active SYNTH order held by actor (used when travel_to or go_through replaces it).
    static void end_for_travel(std::uint32_t actor_form_id) {
        if (!initialized_ || actor_form_id == 0) return;
        for (auto& slot : slots_) {
            if (slot.form == actor_form_id && slot.mode != Mode::none && slot.mode != Mode::release) {
                release(slot, "replaced by travel");
            }
        }
    }
#endif
    // Game thread: the natives are bound and SYNTH.esp carries the base order quest and its 4 slots' packages.
    static bool ready() {
#if defined(SYNTH_WITH_F4SEVR)
        if (!mapped_ || !bound_ || !follow_actor_ready()) return false;
#endif
        if (!bound_ || form(kQuest)==0) return false;
        for (std::size_t slot=0;slot<kBaseSlots;++slot) {
            if (sit_form(slot)==0) return false;
            for (std::uint8_t pace=0;pace<=3;++pace) if (follow_form(slot,pace)==0) return false;
        }
        return true;
    }
#if !defined(SYNTH_WITH_F4SEVR)
    // True when SYNTH.esp also carries the additive 16-slot order quest (0xE00, slots 4..19).
    static bool extra_slots_ready() {
        if (form(kExtraQuest)==0) return false;
        for (std::size_t slot=kBaseSlots;slot<kSlots;++slot) {
            if (sit_form(slot)==0) return false;
            for (std::uint8_t pace=0;pace<=3;++pace) if (follow_form(slot,pace)==0) return false;
        }
        return true;
    }
#endif
    static std::size_t active_slot_count() {
#if defined(SYNTH_WITH_F4SEVR)
        return kSlots;
#else
        return extra_slots_ready() ? kSlots : kBaseSlots;
#endif
    }
    // SYNTH.esp carries every active slot's follow-actor package (an older SYNTH.esp keeps the other orders only).
    static bool follow_actor_ready() {
        const auto count=active_slot_count();
        for (std::size_t slot=0;slot<count;++slot) if (follow_actor_form(slot)==0) return false;
        return true;
    }
#if defined(SYNTH_WITH_F4SEVR)
    // Pinned VR GameVM, data handler, forms, map lock, spin try-lock hostility, alias lock, alias and reference resolution.
    static void check_mappings() {
        const REL::Offset2ID mappings{};
        mapped_=std::ranges::all_of(std::array{996227U,711558U,422985U,691815U,267930U,1148686U,1372435U,847223U,967277U},
            [&](auto id){return std::ranges::any_of(mappings,[id](const auto& m){return m.id==id && m.offset!=0;});});
    }
    static bool wait_ready() {
        if (!wait_admitted_ || !bootstrap_admitted_ || !initialized_ || !form(0x801)) return false;
        for (std::uint32_t i=0;i<kSlots;++i) if (!form(0x900+i)) return false;
        return true;
    }
    static std::optional<bool> wait_observation(std::uint32_t id) {
        if (!wait_admitted_ || !bootstrap_admitted_ || !initialized_) return {};
        for (const auto& slot:slots_) if (slot.form==id && slot.wait_session) {
            auto* actor=RE::TESForm::GetFormByID<RE::Actor>(id);
            if (actor && slot.mode==Mode::wait && slot.lease.started() && !slot.lease.expired(core::SnapshotClock::now()) &&
                !slot.wait_session->is_cancelled() && wait_proof(slot,*actor).held()) return true;
            return {};
        }
        auto* actor=RE::TESForm::GetFormByID<RE::Actor>(id);
        if (!actor || !live(*actor)) return {};
        const auto package=active_package_id(*actor,true);
        if (!package || is_order_package(*package)) return {};
        for (const auto& slot:slots_) if (!wait_aliases_match(&slot)) return {};
        return false;
    }
    // The VR-only script announces its inventory entry point during the owned reset.
    static bool inventory_bootstrap(std::string_view ticket) {
        std::scoped_lock lock{mutex_};
        return job_ && job_->reset && !job_->done && job_->ticket == ticket;
    }
    static bool verified() { return bootstrap_admitted_ && initialized_ && ready(); }
    // Give the reset callback a bounded bootstrap window. Missing scripts must never stall dialogue.
    static bool awaiting_reset(core::SnapshotClock::time_point now) {
        if (initialized_ || !ready()) return false;
        begin_bootstrap(now);
        return now<bootstrap_deadline_;
    }
#endif
    // A new session or a load forgets every order; the next tick clears the saved aliases before admitting new ones.
    static void retire() {
        std::scoped_lock lock{mutex_};
#if defined(SYNTH_WITH_F4SEVR)
        if (job_ && !job_->done) draining_ticket_=std::move(job_->ticket);
        bootstrap_deadline_={};
        bootstrap_admitted_=false;wait_admitted_=false;
        next_slot_=0;
        retry_after_={};
#endif
        job_.reset();slots_={};commands_.clear();initialized_=false;next_tick_={};
    }
    static runtime::RuntimeActionResult apply(RE::Actor& actor,const runtime::RuntimeActionRequest& request) {
        const auto now=core::SnapshotClock::now();
        const bool is_release=request.name==Name::stop_following || request.name==Name::end_order;
        if (request.action_id.empty() || request.action_id.size()>128 || request.actor.form_id!=actor.GetFormID() ||
            request.actor.playthrough_id!=playthrough_id() || !same_plugin(origin_plugin(actor),request.actor.origin_plugin) ||
            (request.name!=Name::follow_player && !is_release && request.name!=Name::take_a_seat &&
#if defined(SYNTH_WITH_F4SEVR)
             request.name!=Name::wait_here && request.name!=Name::release_wait &&
#endif
             (request.name!=Name::follow_actor || request.form==0) && (request.name!=Name::set_pace || request.pace>3)))
            return {Status::rejected,"an order requires its exact NPC and action ID"};
        if (const auto it=commands_.find(request.action_id);it!=commands_.end()) {
#if defined(SYNTH_WITH_F4SEVR)
            if ((request.name==Name::wait_here || request.name==Name::release_wait ||
                 it->second.request.name==Name::wait_here || it->second.request.name==Name::release_wait) &&
                !runtime::same_wait_request(it->second.request,request))
                return {Status::rejected,"Wait request identity changed"};
#endif
            if (it->second.result) return *it->second.result;
            return pending("order applied; awaiting the game's state");
        }
        std::erase_if(commands_,[&](const auto& entry){return entry.second.result && now>=entry.second.request.deadline;});
        if (request.cancellation.is_cancelled() || now>=request.deadline) return {Status::timed_out,"the order expired before it ran"};
        if (!ready() || (request.name==Name::follow_actor && !follow_actor_ready())) return {Status::unavailable,
            request.name==Name::set_pace ? "records_missing: enable the updated SYNTH.esp and SYNTHWait.pex for the follow pace"
            : request.name==Name::follow_actor ? "records_missing: enable the updated SYNTH.esp and SYNTHWait.pex to follow an actor"
            : "enable the updated SYNTH.esp and SYNTHWait.pex for companion orders"};
        if (menu_mode_active()) return pending("order paused by a menu");
        auto* player=RE::PlayerCharacter::GetSingleton();
        if (!player || &actor==player || !live(actor) || actor.lifeState!=0)
            return {Status::unavailable,"an order requires a live, loaded NPC"};
        if (actor.IsInCombat() || actor.GetHostileToActor(player)) return {Status::rejected,"the NPC is in combat or hostile"};
#if defined(SYNTH_WITH_F4SEVR)
        if (!is_release && (!same_area(actor,*player) || actor.knockState || actor.inSyncAnim ||
            actor.boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage)))
            return {Status::unavailable,"the NPC is unavailable for a companion order"};
#else
        if (!is_release && FlatWaitPackage::explicit_wait_owned(actor.GetFormID()))
            return {Status::rejected,"the NPC is waiting for the player; release the wait first"};
#endif
        RE::Actor* leader{};
        if (request.name==Name::follow_actor) {
            // Another live, loaded, calm actor in the NPC's cell or worldspace within 1024 units; never the player.
            leader=RE::TESForm::GetFormByID<RE::Actor>(request.form);
            if (!leader || leader==player || leader==&actor || !live(*leader) || leader->IsInCombat() || leader->GetHostileToActor(player))
                return {Status::unavailable,"target_unavailable: the actor to follow is gone, hostile or not loaded"};
            if (!same_area(actor,*leader) || !(distance(actor,*leader)<=kFollowActorRadius))
                return {Status::unavailable,"target_unavailable: the actor to follow is not near the NPC"};
        }
#if defined(SYNTH_WITH_F4SEVR)
        if (!bootstrap_admitted_) return {Status::rejected,"order reset was not verified during startup"};
#endif
        if (!initialized_) return pending("order aliases are being reset after load");
        if (commands_.size()>=64) return {Status::unavailable,"order receipt capacity reached"};
        auto slot=std::ranges::find_if(slots_,[&](const auto& value){return value.form==actor.GetFormID();});
#if defined(SYNTH_WITH_F4SEVR)
        if (slot!=slots_.end() && (!same_plugin(slot->identity.origin_plugin,request.actor.origin_plugin) ||
            slot->identity.playthrough_id!=request.actor.playthrough_id || slot->dirty || !slot->command.empty() || !slot->applied || slot->mode==Mode::release))
            return {Status::unavailable,"the previous order is still settling"};
        if (request.name==Name::wait_here || request.name==Name::release_wait) {
            const bool install=request.name==Name::wait_here;
            if (!wait_ready() || !request.wait_session || request.wait_session->is_cancelled() ||
                request.wait_session->generation()!=request.cancellation.generation() ||
                !request.cancellation.generation().valid() ||
                (install ? slot!=slots_.end() : slot==slots_.end() || slot->mode!=Mode::wait ||
                    !slot->lease.started() || slot->wait_session->is_cancelled() || !wait_aliases_match(&*slot)))
                return {Status::rejected,"Wait requires its own live session and an eligible slot"};
            if (install) {
                slot=std::ranges::find_if(slots_,[](const auto& s){return !s.form;});
                const auto active=active_package_id(actor,true);
                if (!active || is_order_package(*active) || !actor.GetParentCell() ||
                    slot==slots_.end() || !wait_aliases_match(&*slot) || !aliases_match(&*slot))
                    return {Status::unavailable,"no empty Wait slot"};
                slot->form=request.actor.form_id;
                slot->identity=request.actor;
                slot->wait_session=request.wait_session;
                slot->cell=actor.GetParentCell()->GetFormID();
                slot->anchor=point(actor.GetPosition());
            }
            slot->mode=install ? Mode::wait : Mode::release;
            slot->dirty=true;slot->applied=false;slot->command=request.action_id;
            commands_.emplace(request.action_id,Command{request,{}});
            return pending("awaiting verified Wait state");
        }
        if (slot!=slots_.end() && slot->wait_session)
            return {Status::rejected,"release the Wait first"};
#endif
        if (request.name==Name::set_pace) {
            // Only this slot's own confirmed Follow order; a sit, a release or a Follow still being applied has no pace.
            if (slot==slots_.end() || slot->mode!=Mode::follow || !slot->applied || slot->dirty || !slot->command.empty())
                return {Status::rejected,"no_follow_order: SYNTH holds no confirmed Follow order on this NPC"};
            if (slot->pace==request.pace) return {Status::rejected,"unchanged: the NPC already follows at that pace"};
            slot->pace=request.pace;slot->pace_change=true;slot->dirty=true;slot->applied=false;slot->command=request.action_id;
            commands_.emplace(request.action_id,Command{request,{}});
            return pending("pace queued; awaiting the game's state");
        }
        if (is_release && slot==slots_.end()) {
#if defined(SYNTH_WITH_F4SEVR)
            return {Status::rejected,"no_follow_order: SYNTH has no order to release on this NPC"};
#else
            runtime::RuntimeActionResult result{Status::succeeded,"SYNTH holds no order on this NPC; any native follower role is unchanged"};
            result.order=runtime::RuntimeOrderObservation{request.cancellation.generation(),request.actor,request.action_id,request.name,
                false,false,true,0,0};
            commands_.emplace(request.action_id,Command{request,result});
            return result;
#endif
        }
        const auto usable_end=slots_.begin()+static_cast<std::ptrdiff_t>(active_slot_count());
        if (slot==slots_.end()) slot=std::find_if(slots_.begin(),usable_end,[](const auto& value){return value.form==0;});
        if (slot==usable_end) return {Status::unavailable,"every order slot is in use"};
        if (!slot->command.empty()) complete(*slot,Status::failed,"a newer order replaced this one");
        RE::TESObjectREFR* seat{};
        const auto steady=std::chrono::steady_clock::now();
        if (request.name==Name::take_a_seat) {
            runtime::SeatOrderWatch fresh;fresh.begin(steady);
            seat=nearest_seat(actor,fresh.skipped(steady));
            if (!seat) return {Status::rejected,"there is no free seat near the NPC"};
        }
        if (slot->form==0) { slot->form=actor.GetFormID();slot->identity=request.actor; }
        slot->mode=request.name==Name::follow_player?Mode::follow:request.name==Name::take_a_seat?Mode::sit
            : request.name==Name::follow_actor?Mode::follow_actor:Mode::release;
        slot->seat=0;slot->target=leader?leader->GetFormID():0;slot->dirty=true;slot->applied=false;slot->command=request.action_id;
        slot->pace=0;slot->pace_change=false; // Every new order and every release starts at the default pace.
        if (seat) {
            runtime::SeatLimits limits{};
            limits.ground_fallback = seat_ground_fallback_;
            slot->watch=runtime::SeatOrderWatch{limits};slot->watch.begin(steady);
            slot->watch.target(runtime::SeatKind::furniture,seat->GetFormID(),static_cast<float>(distance(actor,*seat)),steady);
            slot->seat=seat->GetFormID();
            slot->seat_started_ticks=game_time_ticks();
        } else {
            slot->seat_started_ticks=0;
        }
        commands_.emplace(request.action_id,Command{request,{}});
        return pending("order queued; awaiting the game's state");
    }
    static void tick(core::SnapshotClock::time_point now) {
        if (now<next_tick_ || menu_mode_active()) return;
        next_tick_=now+std::chrono::milliseconds{250};
        if (!ready()) return;
#if defined(SYNTH_WITH_F4SEVR)
        begin_bootstrap(now);
#endif
        // Before an in-flight call is read, so a call that stopped for an expired request is reported as expired.
        for (auto& slot:slots_) if (slot.form!=0) expire(slot,now);
#if defined(SYNTH_WITH_F4SEVR)
        for (auto& slot:slots_) if (slot.mode==Mode::wait &&
            (slot.wait_session->is_cancelled() || slot.lease.expired(now)))
            release(slot,"Wait stopped or expired");
#endif
        std::optional<Job> done;
        {
            std::scoped_lock lock{mutex_};
#if defined(SYNTH_WITH_F4SEVR)
            if (!draining_ticket_.empty()) return;
#endif
            if (job_) {
                if (!job_->done && now<job_->started+std::chrono::seconds{30}) return;
#if defined(SYNTH_WITH_F4SEVR)
                // A timed-out stack can still be between two Papyrus instructions. Drain it before reuse.
                if (!job_->done) {
                    initialized_=false;
                    return;
                }
#endif
                done=std::move(job_);job_.reset();
            }
        }
        if (done) {
            if (!done->done) {
                initialized_=false;
#if !defined(SYNTH_WITH_F4SEVR)
                REX::WARN("SYNTH orders: script call timed out; order aliases will be reset");
#endif
            }
            else finish_job(*done,now);
            if (done->reset && !initialized_) return; // finish_job deferred the retry.
        }
        if (!initialized_) {
            for (auto& slot:slots_) if (!slot.command.empty()) complete(slot,Status::failed,"order aliases were reset");
            slots_={};
#if defined(SYNTH_WITH_F4SEVR)
            retry_after_={};
#endif
            dispatch(Job{{},0,Mode::none,true,false,false,now,{}},0,0,0);
            return;
        }
        for (auto& slot:slots_) if (slot.form!=0 && slot.applied && !slot.dirty) supervise(slot,now);
#if defined(SYNTH_WITH_F4SEVR)
        // Rotate even when a successful release is requeued by package supervision.
        auto slot=slots_.end();
        for (std::size_t offset=0;offset<kSlots;++offset) {
            const auto index=(next_slot_+offset)%kSlots;
            if (!slots_[index].form || !slots_[index].dirty || now<retry_after_[index]) continue;
            slot=slots_.begin()+index;
            next_slot_=(index+1)%kSlots;
            break;
        }
#else
        const auto slot=std::ranges::find_if(slots_,[](const auto& value){return value.form!=0 && value.dirty;});
#endif
        if (slot==slots_.end()) return;
        slot->dirty=false;
        const bool pace=slot->mode==Mode::follow && slot->pace_change;
        slot->pace_change=false;
        const auto mode=pace?3:slot->mode==Mode::follow?0:slot->mode==Mode::sit?1:slot->mode==Mode::follow_actor?4:2;
        Job job{{},static_cast<std::size_t>(slot-slots_.begin()),pace?Mode::pace:slot->mode,false,false,false,now,{}};
        if (const auto it=commands_.find(slot->command);slot->mode!=Mode::release && it!=commands_.end() && !it->second.result) {
            job.owner=it->second.request.cancellation;job.deadline=it->second.request.deadline;
        }
#if defined(SYNTH_WITH_F4SEVR)
        if (slot->wait_session) {
            if (slot->mode==Mode::wait) {
                // A different job can delay this dispatch. Recheck the exact actor before handing it to the VM.
                auto* actor=RE::TESForm::GetFormByID<RE::Actor>(slot->form);
                if (!actor || !wait_proof(*slot,*actor).actor_available || !actor->GetParentCell() ||
                    actor->GetParentCell()->GetFormID()!=slot->cell) {
                    release(*slot,"Wait actor no longer available");
                    return;
                }
                job.wait_session=slot->wait_session;
            }
            dispatch(std::move(job),slot->mode==Mode::wait?5:6,std::bit_cast<std::int32_t>(slot->form),
                std::bit_cast<std::int32_t>(slot->cell));
            return;
        }
#endif
        // Mode 3 sends the pace in the seat argument, mode 4 the actor to follow.
        dispatch(std::move(job),mode,std::bit_cast<std::int32_t>(slot->form),pace?static_cast<std::int32_t>(slot->pace)
            : std::bit_cast<std::int32_t>(slot->mode==Mode::follow_actor?slot->target:slot->seat));
    }
};
inline std::array<FlatOrderAction::Slot,FlatOrderAction::kSlots> FlatOrderAction::slots_{};
} // namespace synth::adapters::commonlib
