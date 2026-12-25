#pragma once
#include "fallout/commonlib_capture.hpp"
#include "fallout/fallout_runtime.hpp"
#include "fallout/flat/flat_wait_package.hpp"
#include "fallout/social_task.hpp"
#include "fallout/flat/flat_order_action.hpp"
#include "fallout/flat/flat_conversation_approach.hpp"
#include "fallout/commonlib_settlements.hpp"
#include <RE/B/BGSRefAliasInstanceData.h>
#include <RE/E/ExtraAliasInstanceArray.h>
#include <RE/B/BSFurnitureMarker.h>
#include <RE/T/TESFurniture.h>
#include <algorithm>
#include <bit>
#include <cmath>
#include <mutex>
#include <random>
#include <stdexcept>

namespace synth::adapters::commonlib {
// Come Closer, Move To, Surrender, Return Home, Sleep, Make Follower, Pick Up Item, Take Held Item and Go To Place: one owned SYNTHWait Papyrus
// call each (Go To Place reuses Return Home's walk to a marker). The daily routine (NpcScheduleBook) sends sleep and
// Go To Place through here too. Schedule position samples never dispatch a script.
// The VM sees only a random ticket and form IDs; the pump polls the script's answer and then the game's own state, and
// reports success only for what it observed. Like FlatAttackAction, one action is in flight at a time.
class FlatNpcAction final {
    struct Job { std::string ticket, action; core::CancellationToken cancellation;
        core::SnapshotClock::time_point deadline; bool done{}, success{}, consumed{}; std::int32_t outcome{}; };
    // Fallout4.esm WorkshopItemKeyword: a settler's link to the workbench of the settlement it lives at.
    static constexpr std::uint32_t kWorkshopItemKeyword = 0x00054BA6;
    inline static std::mutex mutex_;
    inline static std::optional<Job> job_;
    // A furniture marker whose allowed animations include lying down marks a bed.
    static constexpr std::uint32_t kLayAnimation = 0x2;
    static constexpr float kBedRadius = 2048.0F;
    // Within this many units of a place's marker the NPC is at the place and is not sent again.
    static constexpr double kPlaceRadius = 1024.0;
    // Move To reaches only an NPC this close to the mover, as the client checked in the captured scene.
    static constexpr double kMoveToRadius = 1024.0;
    // Take Held Item: how long the player has to let go of the item, and how near the player the released item must lie.
    // No engine call forces a release (no confirmed address); the action only waits.
    static constexpr auto kReleaseWait = std::chrono::seconds{8};
    static constexpr double kHeldItemRange = 512.0;
    // The Take Held Item action still waiting for the release, and when its wait ends.
    inline static std::optional<std::pair<std::string,core::SnapshotClock::time_point>> release_;

    static bool current(std::monostate,std::string_view ticket) {
        std::scoped_lock lock{mutex_};
        return job_ && job_->ticket==ticket && !job_->done && !job_->cancellation.is_cancelled() &&
            core::SnapshotClock::now()<job_->deadline;
    }
    static void finished(std::monostate,std::string_view ticket,bool success) {
        std::scoped_lock lock{mutex_};
        if (job_ && job_->ticket==ticket && !job_->cancellation.is_cancelled() &&
            core::SnapshotClock::now()<job_->deadline) { job_->done=true;job_->success=success; }
    }
    // Send To Settlement's answer: 0 moved, else why the game refused (SYNTHWait SendToSettlementByFormIds).
    static void finished_move(std::monostate,std::string_view ticket,std::int32_t outcome) {
        std::scoped_lock lock{mutex_};
        if (job_ && job_->ticket==ticket && !job_->cancellation.is_cancelled() &&
            core::SnapshotClock::now()<job_->deadline) { job_->done=true;job_->success=outcome==0;job_->outcome=outcome; }
    }
    static const char* move_refusal(std::int32_t outcome) {
        switch (outcome) {
        case 2: return "not_a_settler: the game does not let this NPC live at a settlement";
        case 3: return "not_movable: the game does not let this settler move";
        case 4: return "not_owned: the player does not own that settlement";
        case 5: return "already_there: the NPC already lives at that settlement";
        default: return "blocked: the NPC is busy, in combat or gone";
        }
    }
    // Send To Settlement's settlement: the request's BGSLocation, only when the named plugin defines it.
    static RE::BGSLocation* request_location(const runtime::RuntimeActionRequest& request) {
        auto* location=request.form!=0 ? RE::TESForm::GetFormByID<RE::BGSLocation>(request.form) : nullptr;
        const auto* file=location ? location->GetFile(0) : nullptr;
        const auto fold=[](unsigned char c){return c>='A'&&c<='Z'?c+('a'-'A'):c;};
        return file && std::ranges::equal(file->GetFilename(),request.form_plugin,[&](unsigned char a,unsigned char b){return fold(a)==fold(b);})
            ? location : nullptr;
    }
    // The workbench of the settlement the NPC lives at, by the link WorkshopParent sets.
    static RE::TESObjectREFR* home_workbench(RE::Actor& actor) {
        auto* keyword=RE::TESForm::GetFormByID<RE::BGSKeyword>(kWorkshopItemKeyword);
        return keyword ? actor.GetLinkedRef(keyword) : nullptr;
    }
    static bool same_area(const RE::TESObjectREFR& a,const RE::TESObjectREFR& b) {
        const auto* x=a.GetParentCell();const auto* y=b.GetParentCell();
        return x && y && (x==y || (!x->IsInterior() && !y->IsInterior() && x->worldSpace && x->worldSpace==y->worldSpace));
    }
    static double distance(const RE::TESObjectREFR& a,const RE::TESObjectREFR& b) {
        const auto p=point(a.GetPosition()),q=point(b.GetPosition());
        const auto dx=p.x-q.x,dy=p.y-q.y,dz=p.z-q.z;
        return std::sqrt(dx*dx+dy*dy+dz*dz);
    }
    static bool teammate(const RE::Actor& actor) { return (actor.niFlags.flags & (1u<<26))!=0; }
    static bool sleeping(RE::Actor& actor) {
        const auto state=actor.DoGetSitSleepState();
        return state==RE::SIT_SLEEP_STATE::kWantToSleep || state==RE::SIT_SLEEP_STATE::kWaitingForSleepAnim ||
            state==RE::SIT_SLEEP_STATE::kIsSleeping;
    }
    // The nearest enabled bed in the NPC's cell; the script checks that no one is using it.
    static RE::TESObjectREFR* nearest_bed(RE::Actor& actor) {
        auto* tes=RE::TES::GetSingleton();
        if (!tes) return nullptr;
        RE::TESObjectREFR* best{};double best_distance{};
        tes->ForEachReferenceInRange(&actor,kBedRadius,[&](RE::TESObjectREFR* ref) {
            auto* base=ref?ref->GetObjectReference():nullptr;
            auto* furniture=base?base->As<RE::TESFurniture>():nullptr;
            if (!furniture || ref->IsDeleted() || ref->IsDisabled() || ref->GetParentCell()!=actor.GetParentCell())
                return RE::BSContainer::ForEachResult::kContinue;
            bool bed=false;
            for (const auto& marker:furniture->markersArray) bed=bed || (marker.allowedAnimations & kLayAnimation)!=0;
            const auto gap=bed?distance(actor,*ref):0.0;
            if (bed && std::isfinite(gap) && (!best || gap<best_distance)) { best=ref;best_distance=gap; }
            return RE::BSContainer::ForEachResult::kContinue;
        });
        return best;
    }
    static RE::TESObjectREFR* home_marker(RE::Actor& actor) {
        auto* location=actor.GetEditorLocation();
        if (!location) return nullptr;
        const auto marker=location->worldLocMarker.get();
        return marker && !marker->IsDeleted() ? marker.get() : nullptr;
    }
    // The world marker of a remembered place: the request's BGSLocation, only when the named plugin defines it.
    static RE::TESObjectREFR* place_marker(const runtime::RuntimeActionRequest& request) {
        auto* location=request.form!=0 ? RE::TESForm::GetFormByID<RE::BGSLocation>(request.form) : nullptr;
        const auto* file=location ? location->GetFile(0) : nullptr;
        const auto fold=[](unsigned char c){return c>='A'&&c<='Z'?c+('a'-'A'):c;};
        if (!file || !std::ranges::equal(file->GetFilename(),request.form_plugin,[&](unsigned char a,unsigned char b){return fold(a)==fold(b);}))
            return nullptr;
        const auto marker=location->worldLocMarker.get();
        return marker && !marker->IsDeleted() ? marker.get() : nullptr;
    }
    // Close enough to count as being at a place: in the same area and within the radius of its marker.
    static bool near(const RE::TESObjectREFR& actor,const RE::TESObjectREFR& marker,double radius) {
        return same_area(actor,marker) && distance(actor,marker)<=radius;
    }
    // Go To Place: the NPC is at the place's marker now.
    static bool arrived(const RE::Actor& actor,const runtime::RuntimeActionRequest& request) {
        auto* marker=request.name==runtime::RuntimeActionName::go_to_place ? place_marker(request) : nullptr;
        return marker && near(actor,*marker,kPlaceRadius);
    }
    // Hands the action to its SYNTHWait function under a fresh ticket; the pump reads the script's answer later.
    static runtime::RuntimeActionResult dispatch(RE::Actor& actor,const runtime::RuntimeActionRequest& request,
        const char* function,std::uint32_t object) {
        using Status=runtime::RuntimeActionStatus;
        std::string ticket;
        {
            std::scoped_lock lock{mutex_};
            std::random_device entropy;for(int i=0;i<4;++i)ticket+=std::to_string(entropy())+"-";
            job_=Job{ticket,request.action_id,request.cancellation,request.deadline};
        }
        auto* game=RE::GameVM::GetSingleton();const auto vm=game?game->GetVM():nullptr;
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        const auto subject=std::bit_cast<std::int32_t>(actor.GetFormID());
        const bool queued=vm && (object==0 ? vm->DispatchStaticCall("SYNTHWait",function,callback,ticket,subject)
            : vm->DispatchStaticCall("SYNTHWait",function,callback,ticket,subject,std::bit_cast<std::int32_t>(object)));
        if (!queued) {
            std::scoped_lock lock{mutex_};
            job_.reset();
            return {Status::failed,"NPC action script dispatch rejected; check SYNTHWait.pex"};
        }
        return {Status::unavailable,"NPC action dispatched; awaiting the game's result",{},{},true};
    }
    // The game state that shows the action took place, read after the script answered.
    static std::optional<std::string> observed(RE::Actor& actor,const runtime::RuntimeActionRequest& request) {
        auto* player=RE::PlayerCharacter::GetSingleton();
        switch (request.name) {
        case runtime::RuntimeActionName::come_closer:
            if (player && same_area(actor,*player) && distance(actor,*player)<=400.0) return "the NPC walked up to the player";
            return std::nullopt;
        case runtime::RuntimeActionName::move_to: {
            auto* target=RE::TESForm::GetFormByID<RE::Actor>(request.form);
            if (target && same_area(actor,*target) && distance(actor,*target)<=400.0) return "arrived: the NPC walked up to the target";
            return std::nullopt;
        }
        case runtime::RuntimeActionName::surrender:
            if (!actor.IsInCombat()) return "the NPC stopped fighting and will no longer start a fight";
            return std::nullopt;
        case runtime::RuntimeActionName::return_home:
            return "the NPC set off for its home marker; arrival is not observed";
        case runtime::RuntimeActionName::go_to_place:
            if (arrived(actor,request)) return "the NPC is at the place";
            return "the NPC set off for the place; arrival is not observed";
        case runtime::RuntimeActionName::go_through:
            return "the NPC headed through the load door";
        case runtime::RuntimeActionName::send_to_settlement: {
            auto* location=request_location(request);
            auto* workbench=location ? SettlementScan::workbench_of(*location) : nullptr;
            if (workbench && home_workbench(actor)==workbench)
                return "moved: the NPC now lives at the settlement and travels there on its own";
            return std::nullopt;
        }
        case runtime::RuntimeActionName::sleep:
            if (sleeping(actor)) return "the NPC is lying down in a bed";
            return std::nullopt;
        case runtime::RuntimeActionName::make_follower:
            if (teammate(actor)) return "the NPC is now the player's companion";
            return std::nullopt;
        case runtime::RuntimeActionName::pickup_item: {
            auto* item=RE::TESForm::GetFormByID<RE::TESObjectREFR>(request.form);
            if (!item || item->IsDeleted() || !item->GetParentCell()) return "the item left the world for the NPC's inventory";
            return std::nullopt;
        }
        case runtime::RuntimeActionName::take_held_item: {
            auto* item=RE::TESForm::GetFormByID<RE::TESObjectREFR>(request.form);
            if (!item || item->IsDeleted() || !item->GetParentCell()) return "item_transferred: the item left the world for the NPC's inventory";
            return std::nullopt;
        }
        default:
            return std::nullopt;
        }
    }
    // Only the game thread owns the lease. VM callbacks see a ticket and a revocable token.
    struct ScheduleCall {
        std::string ticket;
        core::CancellationToken token;
        core::SnapshotClock::time_point deadline;
        bool install{}, done{}, success{}, revoked{};
    };
    inline static std::optional<ScheduleCall> schedule_call_;
    inline static std::optional<runtime::RuntimeActionRequest> route_;
    inline static bool clean_{}, installed_{}, recovery_{};
    inline static core::SnapshotClock::time_point retry_{}, check_package_{}, next_schedule_tick_{};
    inline static std::uint32_t draining_actor_{};

    static bool current_schedule(std::monostate, std::string_view ticket) {
        std::scoped_lock lock{mutex_};
        return schedule_call_ && schedule_call_->ticket == ticket && !schedule_call_->done &&
            !schedule_call_->revoked && core::SnapshotClock::now() < schedule_call_->deadline &&
            (!schedule_call_->install || !schedule_call_->token.is_cancelled());
    }
    static void finished_schedule(std::monostate, std::string_view ticket, bool success) {
        std::scoped_lock lock{mutex_};
        if (!schedule_call_ || schedule_call_->ticket != ticket) {
            recovery_ = true;
            return;
        }
        schedule_call_->done = true;
        schedule_call_->success = success && !schedule_call_->revoked && core::SnapshotClock::now() < schedule_call_->deadline;
    }

public:
    // Reject foreign and unreadable aliases, including quest ownership gained during a trip.
    static bool free_for_schedule(RE::Actor& actor, RE::TESQuest* allowed = nullptr) {
        if (!allowed && (draining_actor_ == actor.GetFormID() || (route_ && route_->actor.form_id == actor.GetFormID()))) return false;
        if (teammate(actor) || actor.talkingToPlayer || !FlatOrderAction::available_for_schedule(actor.GetFormID()) ||
            !FlatConversationApproach::actions_ready() || FlatWaitPackage::explicit_wait_owned(actor.GetFormID())) return false;
        const auto kind = FlatConversationApproach::package_type(actor);
        if (!kind || *kind == static_cast<int>(RE::PTYPE::kDialogue) || *kind == static_cast<int>(RE::PTYPE::kInGameDialogue) ||
            *kind == static_cast<int>(RE::PTYPE::kFollow) || *kind == static_cast<int>(RE::PTYPE::kEscore) ||
            *kind == static_cast<int>(RE::PTYPE::kAccompany)) return false;
        const auto& extra = actor.extraList;
        if (!extra) return true;
        const TryReadLock lock{extra->extraRWLock};
        if (!lock.owns_lock()) return false;
        auto* aliases = static_cast<RE::ExtraAliasInstanceArray*>(extra->extraData.GetByType(RE::ExtraAliasInstanceArray::TYPE));
        if (!aliases) return !extra->extraData.HasType(RE::ExtraAliasInstanceArray::TYPE);
        const TryReadLock aliasLock{aliases->aliasArrayLock};
        return aliasLock.owns_lock() && aliases->aliasArray.size() <= 1 &&
            std::ranges::all_of(aliases->aliasArray, [allowed](const auto& item) { return allowed && item.quest == allowed; });
    }

private:
    // Verify both participants and the unused actor alias after Papyrus has returned.
    static bool schedule_aliases(RE::TESQuest& quest, const runtime::RuntimeActionRequest* request) {
        std::array<std::uint32_t, 3> expected{};
        if (request) {
            expected[request->schedule_activity ? 2 : 0] = request->actor.form_id;
            expected[1] = request->schedule_marker;
        }
        for (std::uint32_t i = 0; i < expected.size(); ++i) {
            RE::ObjectRefHandle handle;
            if (quest.GetAliasedRef(&handle, i) != &handle) return false;
            if (!expected[i]) {
                if (handle) return false;
            } else {
                const auto ref = handle.get();
                if (!ref || ref->GetFormID() != expected[i]) return false;
            }
        }
        return true;
    }

    static bool eligible_route(RE::Actor& actor, const runtime::RuntimeActionRequest& request, RE::TESQuest* allowed) {
        auto* marker = place_marker(request);
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || &actor == player || !marker || marker->GetFormID() != request.schedule_marker ||
            actor.Get3D() || marker->Get3D() || marker->IsDisabled() || actor.IsDisabled() || actor.IsDeleted() ||
            actor.IsDead(false) || actor.IsInCombat() || actor.GetHostileToActor(player) || actor.lifeState != 0 ||
            actor.knockState != 0 || actor.inSyncAnim || actor.boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage) ||
            !same_area(actor, *marker) || !free_for_schedule(actor, allowed)) return false;
        const auto gap = distance(actor, *marker);
        return std::isfinite(gap) && gap <= 1440 * kPlaceRadius && (gap <= kPlaceRadius) == request.schedule_activity;
    }

public:
    static void cancel_route() {
        if (route_) draining_actor_ = route_->actor.form_id;
        route_.reset();
        std::scoped_lock lock{mutex_};
        if (schedule_call_ && schedule_call_->install) schedule_call_->revoked = true;
    }

    // Drain the previous VM writer before resetting the three private aliases or issuing another lease.
    static void tick_schedule(core::SnapshotClock::time_point now, core::RuntimeGeneration generation) {
        if (now < next_schedule_tick_) return;
        next_schedule_tick_ = now + std::chrono::milliseconds{250};
        auto* data = RE::TESDataHandler::GetSingleton();
        auto* owner = data ? data->LookupForm<RE::TESQuest>(0xB50, "SYNTH.esp") : nullptr;
        // A stale completion can leave aliases behind. Let the current writer finish before checking ownership.
        bool reconcile = false;
        {
            std::scoped_lock lock{mutex_};
            if (recovery_ && !schedule_call_) {
                recovery_ = clean_ = false;
                reconcile = true;
            }
        }
        if (route_) {
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(route_->actor.form_id);
            bool sameSave = false;
            try {
                sameSave = route_->actor.playthrough_id == playthrough_id();
            } catch (const std::runtime_error&) {
                // A transition can retire the save context before the next world-ready frame.
            }
            if (!sameSave || !owner || !actor || route_->cancellation.is_cancelled() || route_->cancellation.generation() != generation ||
                menu_mode_active() || (!installed_ && now >= route_->deadline) ||
                !runtime::social_plugin_equal(origin_plugin(*actor), route_->actor.origin_plugin) ||
                !eligible_route(*actor, *route_, owner)) cancel_route();
            else if (reconcile && !installed_ && !schedule_aliases(*owner, nullptr)) cancel_route();
            else if (installed_ && (reconcile || now >= check_package_)) {
                auto* package = data->LookupForm<RE::TESPackage>(route_->schedule_activity ? 0xB52 : 0xB51, "SYNTH.esp");
                if (!package || FlatWaitPackage::active_package_id(*actor) != package->GetFormID() ||
                    !schedule_aliases(*owner, &*route_)) cancel_route();
                check_package_ = now + std::chrono::seconds{1};
            }
        }
        bool resetReturned = false;
        {
            std::scoped_lock lock{mutex_};
            if (schedule_call_) {
                if (!schedule_call_->done) return;
                clean_ = !schedule_call_->install && schedule_call_->success;
                resetReturned = clean_;
                installed_ = schedule_call_->install && schedule_call_->success;
                check_package_ = now + std::chrono::seconds{5};
                if (!schedule_call_->success) {
                    if (route_) draining_actor_ = route_->actor.form_id;
                    route_.reset();
                    retry_ = now + std::chrono::seconds{1};
                }
                schedule_call_.reset();
            }
        }
        if (resetReturned && (!owner || !schedule_aliases(*owner, nullptr))) {
            clean_ = false;
            retry_ = now + std::chrono::seconds{1};
        }
        if (!owner || menu_mode_active() || now < retry_) return;
        if (clean_ && draining_actor_) {
            auto* previous = RE::TESForm::GetFormByID<RE::Actor>(draining_actor_);
            if (previous && previous->currentProcess) {
                const auto active = FlatWaitPackage::active_package_id(*previous);
                if (!active) return;
                for (auto id : {0xB51U, 0xB52U}) {
                    auto* package = data->LookupForm<RE::TESPackage>(id, "SYNTH.esp");
                    if (package && *active == package->GetFormID()) return;
                }
            }
            draining_actor_ = 0;
        }
        if (route_ ? installed_ : clean_) return;
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        if (!vm) return;
        std::random_device entropy;
        std::string ticket;
        for (int i = 0; i < 4; ++i) ticket += std::to_string(entropy()) + "-";
        {
            std::scoped_lock lock{mutex_};
            schedule_call_ = ScheduleCall{ticket, route_ ? route_->cancellation : core::CancellationToken{},
                now + std::chrono::seconds{5}, route_.has_value()};
            clean_ = false;
        }
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        if (!vm->DispatchStaticCall("SYNTHWait", "ScheduleByFormIds", callback, ticket,
            std::bit_cast<std::int32_t>(owner->GetFormID()), std::bit_cast<std::int32_t>(route_ ? route_->actor.form_id : 0U),
            std::bit_cast<std::int32_t>(route_ ? route_->schedule_marker : 0U), route_ && route_->schedule_activity))
            finished_schedule({}, ticket, false);
    }

    static bool bind(RE::BSScript::IVirtualMachine& vm) {
        bool ok=vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait","CurrentNpcAction",current,false));
        ok &= vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait","FinishedNpcAction",finished,false));
        ok &= vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait","FinishedSettlementMove",finished_move,false));
        ok &= vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait","CurrentSchedule",current_schedule,false));
        ok &= vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait","FinishedSchedule",finished_schedule,false));
        return ok;
    }
    static void retire() {
        std::scoped_lock lock{mutex_};
        job_.reset();
        schedule_call_.reset();
        route_.reset();
        clean_ = installed_ = false;
        draining_actor_ = 0;
        retry_ = next_schedule_tick_ = {};
    }
    // Whole game days passed (GameDaysPassed, the day of the server's gamets) and the minute of the game day (GameHour),
    // for the daily routine and a meeting's once_day; nothing until a game runs.
    static std::optional<std::pair<std::uint32_t,std::uint16_t>> game_clock() noexcept {
        const auto* calendar=RE::Calendar::GetSingleton();
        if (!calendar || !calendar->gameHour || !calendar->gameDaysPassed) return std::nullopt;
        const auto hour=calendar->gameHour->GetValue();
        const auto days=calendar->gameDaysPassed->GetValue();
        if (!std::isfinite(hour) || hour<0.0F || hour>=24.0F || !std::isfinite(days) || days<0.0F || days>=4.0e6F) return std::nullopt;
        return std::pair{static_cast<std::uint32_t>(days),static_cast<std::uint16_t>(std::min(1439,static_cast<int>(hour*60.0F)))};
    }
    static bool has_pending(std::string_view action_id) {
        if (action_id.empty()) return false;
        std::scoped_lock lock{mutex_};
        return job_ && !job_->consumed && job_->action == action_id;
    }
    static runtime::RuntimeActionResult apply(RE::Actor& actor,const runtime::RuntimeActionRequest& request) {
        using Status=runtime::RuntimeActionStatus;
        using Name=runtime::RuntimeActionName;
        auto* player=RE::PlayerCharacter::GetSingleton();
        if (!player || &actor==player || request.action_id.empty() || request.cancellation.is_cancelled())
            return {Status::rejected,"the NPC action has no live owner"};
        if (core::SnapshotClock::now()>=request.deadline) return {Status::timed_out,"the NPC action expired before it ran"};
        {
            std::scoped_lock lock{mutex_};
            if (!request.observe_place && job_ && job_->action==request.action_id) {
                if (job_->cancellation.is_cancelled() || core::SnapshotClock::now()>=job_->deadline)
                    return {Status::timed_out,"the NPC action was started but its result was not observed in time"};
                if (job_->done && !job_->success) {
                    job_->consumed=true;
                    return {Status::rejected,request.name==Name::send_to_settlement ? move_refusal(job_->outcome) : "the game refused the NPC action"};
                }
                if (job_->done) {
                    if (auto seen=observed(actor,request)) {
                        job_->consumed=true;
                        runtime::RuntimeActionResult result{Status::succeeded,std::move(*seen)};
                        result.at_place=arrived(actor,request);
                        return result;
                    }
                }
                return {Status::unavailable,"NPC action dispatched; awaiting the game's result",{},{},true};
            }
            if (!request.observe_place && job_ && !job_->consumed && !job_->cancellation.is_cancelled() && core::SnapshotClock::now()<job_->deadline)
                return {Status::unavailable,"another NPC action is still pending"};
        }
        // A new action only: a pending one is judged by its result above, even mid-animation.
        if (menu_mode_active()) return {Status::unavailable,"a menu is open"};
        if (request.schedule_marker) {
            auto* data = RE::TESDataHandler::GetSingleton();
            if (!clean_ || draining_actor_ || route_ || !data || !data->LookupForm<RE::TESPackage>(request.schedule_activity ? 0xB52 : 0xB51, "SYNTH.esp") ||
                request.name != Name::go_to_place || request.observe_place || !request.action_id.starts_with("schedule:route:") ||
                !eligible_route(actor, request, nullptr))
                return {Status::unavailable, "schedule package unavailable"};
            route_ = request;
            return {Status::succeeded, "schedule lease queued; movement unconfirmed"};
        }
        if (!request.observe_place && request.action_id.starts_with("schedule:") && !free_for_schedule(actor))
            return {Status::unavailable, "the NPC has another owner"};
        const bool loaded=actor.Get3D()!=nullptr;
        if (actor.IsDead(false) || actor.IsDeleted() || actor.IsDisabled() || (loaded && !actor.currentProcess) ||
            (!loaded && !request.observe_place) ||
            actor.lifeState!=0 || actor.knockState!=0 || actor.inSyncAnim ||
            actor.boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage))
            return {Status::unavailable,"the NPC is unavailable, restrained or in a scene"};
        const bool fighting=actor.IsInCombat() || actor.GetHostileToActor(player);
        if (request.name==Name::surrender ? !actor.IsInCombat() : fighting)
            return {Status::rejected,request.name==Name::surrender ? "the NPC is not fighting" : "the NPC is in combat or hostile"};
        if (request.name!=Name::surrender && request.name!=Name::pickup_item && request.name!=Name::take_held_item &&
            FlatWaitPackage::explicit_wait_owned(actor.GetFormID()) && !FlatWaitPackage::schedule_owner(request))
            return {Status::rejected,"the NPC is waiting for the player; release the wait first"};
        // A daily routine (NpcScheduleBook) never pulls a companion away from the player.
        if (request.action_id.starts_with("schedule:") && teammate(actor))
            return {Status::rejected,"the NPC travels with the player and keeps no routine"};
        // Sample only the resolved reference pair. An unloaded actor cannot be moved or credited beside a loaded marker.
        if (request.observe_place) {
            if (request.name!=Name::go_to_place || !request.action_id.starts_with("schedule:"))
                return {Status::rejected,"invalid schedule sample"};
            auto* marker=place_marker(request);
            if (!marker || marker->IsDisabled() || !marker->GetFormID() || (!loaded && marker->Get3D()))
                return {Status::unavailable,"no eligible schedule marker"};
            runtime::RuntimeActionResult result{Status::succeeded,"sampled schedule position"};
            result.at_place=near(actor,*marker,kPlaceRadius);
            result.observed_marker=marker->GetFormID();
            result.schedule_loaded=loaded;
            result.schedule_draining=draining_actor_==actor.GetFormID() || (route_ && route_->actor.form_id==actor.GetFormID());
            if (loaded && result.at_place && FlatWaitPackage::schedule_owner(request))
                result.schedule_held=FlatWaitPackage::wait_observation(actor.GetFormID(),&request).value_or(false);
            // Straight-line estimate only. Never infer a path across interiors or worldspaces.
            if (!loaded && !result.at_place && same_area(actor,*marker)) {
                const auto remaining=distance(actor,*marker)-kPlaceRadius;
                if (std::isfinite(remaining) && remaining>0 && remaining<=1440*kPlaceRadius)
                    result.schedule_leg=runtime::RuntimeActionResult::ScheduleLeg{
                        point(actor.GetPosition()),point(marker->GetPosition()),kPlaceRadius};
            }
            return result;
        }
        const char* function{};
        std::uint32_t object{};
        switch (request.name) {
        case Name::come_closer:
            if (!same_area(actor,*player)) return {Status::unavailable,"the NPC and the player are not in the same area"};
            if (distance(actor,*player)<=200.0) return {Status::succeeded,"the NPC is already next to the player"};
            function="ComeCloserByFormId";
            break;
        case Name::move_to: {
            auto* target=RE::TESForm::GetFormByID<RE::Actor>(request.form);
            if (!target || target==player || target==&actor || target->IsDead(false) || target->IsDeleted() || target->IsDisabled() ||
                !target->Get3D())
                return {Status::unavailable,"target_unavailable: the target is gone, dead or not loaded"};
            if (target->GetHostileToActor(player)) return {Status::rejected,"target_unavailable: the target is hostile"};
            if (!same_area(actor,*target) || distance(actor,*target)>kMoveToRadius)
                return {Status::unavailable,"out_of_reach: the target is not near the NPC"};
            if (distance(actor,*target)<=200.0) return {Status::succeeded,"arrived: the NPC is already next to the target"};
            function="MoveToActorByFormIds";object=target->GetFormID();
            break;
        }
        case Name::surrender:
            function="SurrenderByFormId";
            break;
        case Name::return_home: {
            auto* marker=home_marker(actor);
            if (!marker) return {Status::rejected,"the NPC has no home marker the game can walk to"};
            function="ReturnHomeByFormIds";object=marker->GetFormID();
            break;
        }
        case Name::go_to_place: {
            auto* marker=place_marker(request);
            if (!marker) return {Status::rejected,"the place has no marker the game can walk to"};
            if (near(actor,*marker,kPlaceRadius)) {
                runtime::RuntimeActionResult result{Status::succeeded,"the NPC is already at the place"};
                result.at_place=true;
                return result;
            }
            // The same owned walk as Return Home: success is setting off.
            function="ReturnHomeByFormIds";object=marker->GetFormID();
            break;
        }
        case Name::go_through: {
            auto* far_door=RE::TESForm::GetFormByID<RE::TESObjectREFR>(request.form);
            if (!far_door || far_door->IsDeleted() || far_door->IsDisabled())
                return {Status::rejected,"entrance_unavailable: linked load door is unavailable"};
            // Walk to/through the load door via its linked far-door ObjectReference.
            function="ReturnHomeByFormIds";object=far_door->GetFormID();
            break;
        }
        case Name::sleep: {
            if (sleeping(actor)) return {Status::succeeded,"the NPC is already asleep"};
            if (actor.DoGetSitSleepState()!=RE::SIT_SLEEP_STATE::kNormal) return {Status::unavailable,"the NPC is sitting or getting up"};
            // A routine's sleep at a place waits until the NPC is there, so it never takes a stranger's bed on the way.
            if (request.form!=0) {
                auto* marker=place_marker(request);
                if (!marker) return {Status::rejected,"the place has no marker the game can walk to"};
                if (!near(actor,*marker,kBedRadius)) return {Status::unavailable,"the NPC is not at its sleeping place yet"};
            }
            auto* bed=nearest_bed(actor);
            if (!bed) return {Status::rejected,"there is no bed near the NPC"};
            function="SleepByFormIds";object=bed->GetFormID();
            break;
        }
        case Name::send_to_settlement: {
            // Only a settlement the player owns now; the script checks the settler rules and moves it the vanilla way.
            auto* location=request_location(request);
            auto* workbench=location ? SettlementScan::workbench_of(*location) : nullptr;
            if (!workbench || workbench->IsDeleted()) return {Status::rejected,"not_a_settlement: that place has no workshop"};
            auto* ownership=RE::TESForm::GetFormByID<RE::ActorValueInfo>(SettlementScan::player_ownership);
            if (!ownership || !(workbench->GetActorValue(*ownership)>0.0F))
                return {Status::rejected,"not_owned: the player does not own that settlement"};
            if (home_workbench(actor)==workbench) return {Status::rejected,"already_there: the NPC already lives at that settlement"};
            function="SendToSettlementByFormIds";object=workbench->GetFormID();
            break;
        }
        case Name::make_follower:
            if (teammate(actor)) return {Status::succeeded,"the NPC already travels with the player"};
            function="MakeFollowerByFormId";
            break;
        case Name::pickup_item: {
            auto* item=RE::TESForm::GetFormByID<RE::TESObjectREFR>(request.form);
            if (!item || item->IsDeleted() || item->IsDisabled() || !item->GetParentCell() || !item->GetObjectReference())
                return {Status::unavailable,"the item is no longer in the world"};
            if (!same_area(actor,*item) || distance(actor,*item)>2048.0)
                return {Status::unavailable,"the item is out of the NPC's reach"};
            function="PickupByFormIds";object=item->GetFormID();
            break;
        }
        case Name::take_held_item: {
            // Only the reference captured for this turn. While the player still holds it, wait for the release.
            auto* item=RE::TESForm::GetFormByID<RE::TESObjectREFR>(request.form);
            if (!item || item->IsDeleted() || item->IsDisabled() || !item->GetParentCell() || !item->GetObjectReference())
                return {Status::rejected,"rejected: the item is no longer in the world"};
            const auto grabbed=player->grabbedObject.get();
            if (grabbed && grabbed.get()==item) {
                const auto now=core::SnapshotClock::now();
                std::scoped_lock lock{mutex_};
                if (!release_ || release_->first!=request.action_id) release_.emplace(request.action_id,now+kReleaseWait);
                if (now>=release_->second) { release_.reset();return {Status::rejected,"not_released: the player kept holding the item"}; }
                return {Status::unavailable,"waiting for the player to let go of the item",{},{},true};
            }
            {
                std::scoped_lock lock{mutex_};
                if (release_ && release_->first==request.action_id) release_.reset();
            }
            if (item->IsCrimeToActivate()) return {Status::rejected,"rejected: the item belongs to someone"};
            if (!same_area(*player,*item) || distance(*player,*item)>kHeldItemRange)
                return {Status::rejected,"too_far: the item is not near the player"};
            if (!same_area(actor,*item) || distance(actor,*item)>2048.0)
                return {Status::rejected,"too_far: the item is out of the NPC's reach"};
            function="PickupByFormIds";object=item->GetFormID();
            break;
        }
        default:
            return {Status::unsupported_runtime,"not an NPC action"};
        }
        return dispatch(actor,request,function,object);
    }
};
} // namespace synth::adapters::commonlib
