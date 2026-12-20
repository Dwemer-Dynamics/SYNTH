#pragma once
#include "fallout/commonlib_capture.hpp"
#include "fallout/fallout_runtime.hpp"
#include "fallout/flat/flat_wait_package.hpp"
#include <RE/B/BSFurnitureMarker.h>
#include <RE/T/TESFurniture.h>
#include <algorithm>
#include <bit>
#include <cmath>
#include <mutex>
#include <random>

namespace synth::adapters::commonlib {
// Come Closer, Move To, Surrender, Return Home, Sleep, Make Follower, Pick Up Item, Take Held Item and Go To Place: one owned SYNTHWait Papyrus
// call each (Go To Place reuses Return Home's walk to a marker). The daily routine (NpcScheduleBook) sends sleep and
// Go To Place through here too. Schedule position samples never dispatch a script.
// The VM sees only a random ticket and form IDs; the pump polls the script's answer and then the game's own state, and
// reports success only for what it observed. Like FlatAttackAction, one action is in flight at a time.
class FlatNpcAction final {
    struct Job { std::string ticket, action; core::CancellationToken cancellation;
        core::SnapshotClock::time_point deadline; bool done{}, success{}, consumed{}; };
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
public:
    static bool bind(RE::BSScript::IVirtualMachine& vm) {
        bool ok=vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait","CurrentNpcAction",current,false));
        ok &= vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait","FinishedNpcAction",finished,false));
        return ok;
    }
    static void retire() { std::scoped_lock lock{mutex_};job_.reset(); }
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
                if (job_->done && !job_->success) { job_->consumed=true;return {Status::rejected,"the game refused the NPC action"}; }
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
        const bool loaded=actor.Get3D()!=nullptr;
        if (actor.IsDead(false) || actor.IsDeleted() || actor.IsDisabled() || (loaded && !actor.currentProcess) ||
            (!loaded && !request.observe_place) ||
            actor.lifeState!=0 || actor.knockState!=0 || actor.inSyncAnim ||
            (actor.niFlags.flags & static_cast<std::uint32_t>(RE::Actor::BOOL_FLAGS::kScenePackage))!=0)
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
