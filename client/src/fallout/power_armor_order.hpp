#pragma once
#include "fallout/commonlib_capture.hpp"
#include "fallout/fallout_runtime.hpp"
#if !defined(SYNTH_WITH_F4SEVR)
#include "fallout/flat/flat_picked_reference.hpp"
#include <RE/T/TESFurniture.h>
#endif
#include <algorithm>
#include <array>
#include <cmath>
#include <cstring>
#include <string>
#include <unordered_map>
#include <vector>

namespace synth::adapters::commonlib {
// Enter and Exit Power Armor orders (docs/design/COMPANION-ORDERS.md), flat and VR. The game's own Papyrus native
// Actor.SwitchToPowerArmor walks the NPC into a frame, or out of power armor when given None. The order only names the
// move: the frame is the one the player is looking at (flat), else the nearest free one in the NPC's cell. Success is
// read from the game afterwards (ActorInPowerArmor), never from the queued call. Game thread only.
class PowerArmorOrder final {
    using Status=runtime::RuntimeActionStatus;
    using Name=runtime::RuntimeActionName;
    static constexpr float kFrameRadius=1500.0F;
    static constexpr double kPickRadius=3000.0;
    // Fallout4.esm FurnitureTypePowerArmor: every power armor frame furniture carries it.
    static constexpr std::uint32_t kFrameKeyword=0x03430B;
    // The player's own base form: a frame it owns is taken only when the player looks at it.
    static constexpr std::uint32_t kPlayerBase=0x000007;
    static constexpr std::size_t kMaxPending=8;
    struct Pending { Name name{}; std::uint32_t frame{}; core::SnapshotClock::time_point deadline{}; };
    inline static std::unordered_map<std::string,Pending> pending_;
#if defined(SYNTH_WITH_F4SEVR)
    inline static int mapped_{-1};
    // Verified VR Address Library IDs: 1176757 PowerArmor::ActorInPowerArmor, 1323437 TESObjectREFR::GetOwner.
    static bool mapped() {
        if (mapped_<0) {
            const REL::Offset2ID mappings{};
            constexpr std::array<std::uint64_t,2> ids{1176757u,1323437u};
            mapped_=std::ranges::all_of(ids,[&](std::uint64_t id) {
                return std::ranges::any_of(mappings,[id](const auto& entry){return entry.id==id && entry.offset!=0;});
            })?1:0;
            if (!mapped_) spdlog::warn("SYNTHVR power armor orders unavailable: the VR address data lacks one of their IDs");
        }
        return mapped_==1;
    }
#endif
    static double distance(const RE::TESObjectREFR& a,const RE::TESObjectREFR& b) {
        const auto p=point(a.GetPosition()),q=point(b.GetPosition());
        const auto dx=p.x-q.x,dy=p.y-q.y,dz=p.z-q.z;
        return std::sqrt(dx*dx+dy*dy+dz*dz);
    }
    static bool same_area(const RE::TESObjectREFR& a,const RE::TESObjectREFR& b) {
        const auto* x=a.GetParentCell();const auto* y=b.GetParentCell();
        return x && y && (x==y || (!x->IsInterior() && !y->IsInterior() && x->worldSpace && x->worldSpace==y->worldSpace));
    }
    // A frame standing in the world that no other order picked and nobody else owns. A frame the player owns counts only
    // when the player picked it.
    static bool usable(RE::TESObjectREFR& ref,RE::BGSKeyword& keyword,bool picked) {
        auto* base=ref.GetObjectReference();
        auto* furniture=base?base->As<RE::TESFurniture>():nullptr;
        if (!furniture || !furniture->HasKeyword(&keyword) || ref.IsDeleted() || ref.IsDisabled() || !ref.GetParentCell()) return false;
        for (const auto& entry:pending_) if (entry.second.frame==ref.GetFormID()) return false;
        const auto* owner=ref.GetOwner();
        return !owner || (picked && owner->GetFormID()==kPlayerBase);
    }
    static RE::TESObjectREFR* choose_frame(RE::Actor& actor) {
        auto* data=RE::TESDataHandler::GetSingleton();
        auto* keyword=data?data->LookupForm<RE::BGSKeyword>(kFrameKeyword,"Fallout4.esm"):nullptr;
        if (!keyword) return nullptr;
#if !defined(SYNTH_WITH_F4SEVR)
        // The frame under the player's crosshair, when the player looks at one near the NPC.
        if (const auto raw=FlatPickedReference::read(); raw && *raw!=0) {
            RE::ObjectRefHandle handle;
            static_assert(sizeof(handle)==sizeof(std::uint32_t));
            std::memcpy(static_cast<void*>(&handle),&*raw,sizeof(handle));
            const auto picked=handle.get();
            if (picked && usable(*picked,*keyword,true) && same_area(actor,*picked) && distance(actor,*picked)<=kPickRadius)
                return picked.get();
        }
#endif
        RE::TESObjectREFR* best{};double best_distance{};
        const auto consider=[&](RE::TESObjectREFR* ref) {
            if (!ref || ref->GetParentCell()!=actor.GetParentCell() || !usable(*ref,*keyword,false)) return;
            const auto gap=distance(actor,*ref);
            if (std::isfinite(gap) && gap<=kFrameRadius && (!best || gap<best_distance)) { best=ref;best_distance=gap; }
        };
#if defined(SYNTH_WITH_F4SEVR)
        auto* cell=actor.GetParentCell();
        if (!cell) return nullptr;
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
        tes->ForEachReferenceInRange(&actor,kFrameRadius,[&](RE::TESObjectREFR* ref) {
            consider(ref);
            return RE::BSContainer::ForEachResult::kContinue;
        });
#endif
        return best;
    }
    // Queues Actor.SwitchToPowerArmor on the NPC's own script object; a null frame asks it to leave its power armor.
    static bool switch_to(RE::Actor& actor,RE::TESObjectREFR* frame) {
        auto* game=RE::GameVM::GetSingleton();const auto vm=game?game->GetVM():nullptr;
        if (!vm) return false;
        const auto& handles=vm->GetObjectHandlePolicy();
        const auto handle=handles.GetHandleForObject(RE::BSScript::GetVMTypeID<RE::Actor>(),
            const_cast<const void*>(static_cast<const volatile void*>(&actor)));
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        return handle!=handles.EmptyHandle() && vm->DispatchMethodCall(handle,"Actor","SwitchToPowerArmor",callback,frame);
    }
    static void log(std::string_view what,std::uint32_t actor,std::uint32_t frame) {
#if defined(SYNTH_WITH_F4SEVR)
        spdlog::info("SYNTHVR power armor order: {} actor={:08X} frame={:08X}",what,actor,frame);
#else
        REX::INFO("SYNTH power armor order: {} actor={:08X} frame={:08X}",what,actor,frame);
#endif
    }
    static runtime::RuntimeActionResult received(const runtime::RuntimeActionRequest& request,bool inside,std::uint32_t frame) {
        runtime::RuntimeActionResult result{Status::succeeded,inside?"in_power_armor: the NPC got into the frame":
            "out_of_power_armor: the NPC left its power armor"};
        runtime::RuntimeOrderObservation observed;
        observed.generation=request.cancellation.generation();
        observed.actor=request.actor;
        observed.action_id=request.action_id;
        observed.name=request.name;
        observed.in_power_armor=inside;
        observed.frame_form=inside?frame:0;
        result.order=std::move(observed);
        return result;
    }

public:
    static void clear() noexcept { pending_.clear(); }

    // First call picks the frame and queues the move; later polls succeed once the game shows the NPC in (or out of)
    // power armor, and time out with the order's deadline.
    static runtime::RuntimeActionResult apply(RE::Actor& actor,const runtime::RuntimeActionRequest& request) {
        const bool enter=request.name==Name::enter_power_armor;
        const auto now=core::SnapshotClock::now();
        std::erase_if(pending_,[&](const auto& entry){return now>=entry.second.deadline;});
        if (const auto found=pending_.find(request.action_id); found!=pending_.end()) {
            if (request.cancellation.is_cancelled()) { pending_.erase(found);return {Status::unavailable,"the power armor order was cancelled"}; }
            const bool inside=RE::PowerArmor::ActorInPowerArmor(actor);
            if (inside==enter) {
                const auto frame=found->second.frame;
                pending_.erase(found);
                log(enter?"entered":"exited",actor.GetFormID(),frame);
                return received(request,inside,frame);
            }
            if (now>=request.deadline || actor.IsDead(false) || actor.IsDisabled() || actor.IsInCombat()) {
                pending_.erase(found);
                return {Status::timed_out,enter?"frame_unreached: the NPC did not get into the frame in time":
                    "still_in_power_armor: the NPC did not leave its power armor in time"};
            }
            return {Status::unavailable,"the NPC is moving; awaiting the game's power armor state",{},{},true};
        }
#if defined(SYNTH_WITH_F4SEVR)
        if (!mapped()) return {Status::unsupported_runtime,"power armor orders are unavailable on this VR build"};
#endif
        if (request.cancellation.is_cancelled() || menu_mode_active()) return {Status::unavailable,"the power armor order paused by a menu or cancelled"};
        if (now>=request.deadline) return {Status::timed_out,"the power armor order expired before it ran"};
        if (actor.IsDead(false) || actor.IsDeleted() || actor.IsDisabled() || !actor.Get3D() || actor.IsInCombat() ||
            actor.boolFlags.any(RE::Actor::BOOL_FLAGS::kScenePackage))
            return {Status::rejected,"npc_busy: the NPC cannot change power armor now (combat, a scene or not loaded)"};
        const bool inside=RE::PowerArmor::ActorInPowerArmor(actor);
        if (enter && inside) return {Status::rejected,"already_in_power_armor: the NPC is already in power armor"};
        if (!enter && !inside) return {Status::rejected,"not_in_power_armor: the NPC is not in power armor"};
        if (pending_.size()>=kMaxPending) return {Status::unavailable,"too many power armor orders are running"};
        auto* frame=enter?choose_frame(actor):nullptr;
        if (enter && !frame) return {Status::rejected,"no_frame: no free power armor frame is near the NPC"};
        if (!switch_to(actor,frame)) return {Status::failed,"the game did not queue the power armor move"};
        pending_.emplace(request.action_id,Pending{request.name,frame?frame->GetFormID():0,request.deadline});
        log(enter?"queued enter":"queued exit",actor.GetFormID(),frame?frame->GetFormID():0);
        return {Status::unavailable,"the power armor move was queued; awaiting the game's state",{},{},true};
    }
};

}  // namespace synth::adapters::commonlib
