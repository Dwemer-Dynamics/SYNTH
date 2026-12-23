#pragma once

#include "fallout/commonlib_capture.hpp"
#include "fallout/fallout_runtime.hpp"
#include "fallout/flat/flat_order_action.hpp"
#include "features/npcs/NpcTravel.h"
#include <spdlog/spdlog.h>
#include <algorithm>
#include <array>
#include <atomic>
#include <bit>
#include <cmath>
#include <mutex>
#include <optional>
#include <random>
#include <string>
#include <vector>

namespace synth::adapters::commonlib {

// VR Come Closer, Move To, Surrender, Return Home, Sleep, Make Follower, Pick Up Item, Go To Place and Bring NPC:
// the owned SYNTHWait Papyrus calls shipped in the VR controller script. Sleep scans cell->references under
// cell->spinLock using TESFurniture::markersArray (kLayAnimation = 0x2) and verifies Actor::DoGetSitSleepState().
// Take Held Item still stays flat-only. One action is in flight at a time; the VM sees only a random ticket and form
// IDs, and success is reported only for game state read back afterwards.
class VrNpcAction final {
    using Status = runtime::RuntimeActionStatus;
    using Name = runtime::RuntimeActionName;
    struct Job { std::string ticket, action; core::CancellationToken cancellation;
        core::SnapshotClock::time_point deadline; bool done{}, success{}, consumed{}; };
    inline static std::mutex mutex_;
    inline static std::optional<Job> job_;
    inline static bool mapped_{};
    inline static std::atomic_bool bound_{};
    inline static std::atomic_bool travel_bound_{};
    // A furniture marker whose allowed animations include lying down marks a bed.
    static constexpr std::uint32_t kLayAnimation = 0x2;
    static constexpr double kBedRadius = 2048.0;
    // Within this many units of a place's marker the NPC is at the place and is not sent again.
    static constexpr double kPlaceRadius = 1024.0;
    // Move To reaches only an NPC this close to the mover, as the client checked in the captured scene.
    static constexpr double kMoveToRadius = 1024.0;

    static bool current_travel(std::monostate, std::string_view ticket) {
        return NpcTravel::get().current(ticket);
    }
    static void finished_travel(std::monostate, std::string_view ticket, std::int32_t code, std::int32_t marker) {
        NpcTravel::get().finished(ticket, code, std::bit_cast<std::uint32_t>(marker));
    }

    static bool current(std::monostate, std::string_view ticket) {
        std::scoped_lock lock{mutex_};
        return job_ && job_->ticket == ticket && !job_->done && !job_->cancellation.is_cancelled() &&
            core::SnapshotClock::now() < job_->deadline;
    }
    static void finished(std::monostate, std::string_view ticket, bool success) {
        std::scoped_lock lock{mutex_};
        if (job_ && job_->ticket == ticket && !job_->cancellation.is_cancelled() &&
            core::SnapshotClock::now() < job_->deadline) { job_->done = true; job_->success = success; }
    }
    static bool same_area(const RE::TESObjectREFR& a, const RE::TESObjectREFR& b) {
        const auto* x = a.GetParentCell(); const auto* y = b.GetParentCell();
        return x && y && (x == y || (!x->IsInterior() && !y->IsInterior() && x->worldSpace && x->worldSpace == y->worldSpace));
    }
    static double distance(const RE::TESObjectREFR& a, const RE::TESObjectREFR& b) {
        const auto p = point(a.GetPosition()), q = point(b.GetPosition());
        const auto dx = p.x - q.x, dy = p.y - q.y, dz = p.z - q.z;
        return std::sqrt(dx * dx + dy * dy + dz * dz);
    }
    static bool teammate(const RE::Actor& actor) { return (actor.niFlags.flags & (1u << 26)) != 0; }
    static bool sleeping(RE::Actor& actor) {
        const auto state = actor.DoGetSitSleepState();
        return state == RE::SIT_SLEEP_STATE::kWantToSleep || state == RE::SIT_SLEEP_STATE::kWaitingForSleepAnim ||
            state == RE::SIT_SLEEP_STATE::kIsSleeping;
    }
    // Nearest enabled bed in the NPC's cell via cell->references under cell->spinLock.
    static RE::TESObjectREFR* nearest_bed(RE::Actor& actor) {
        auto* cell = actor.GetParentCell();
        if (!cell) return nullptr;
        std::vector<RE::NiPointer<RE::TESObjectREFR>> refs;
        {
            const TrySpinLock lock{cell->spinLock};
            if (!lock.owns_lock()) return nullptr;
            refs.reserve(std::min<std::size_t>(cell->references.size(), maximum_cell_references));
            std::size_t inspected{};
            for (const auto& ref : cell->references) {
                if (inspected++ == maximum_cell_references) break;
                if (ref != nullptr) refs.push_back(ref);
            }
        }
        RE::TESObjectREFR* best{};
        double best_distance{};
        for (const auto& ref : refs) {
            if (!ref || ref->IsDeleted() || ref->IsDisabled() || ref->GetParentCell() != cell) continue;
            auto* base = ref->GetObjectReference();
            auto* furniture = base ? base->As<RE::TESFurniture>() : nullptr;
            if (!furniture) continue;
            bool bed = false;
            for (const auto& marker : furniture->markersArray)
                bed = bed || (marker.allowedAnimations & kLayAnimation) != 0;
            if (!bed) continue;
            const auto gap = distance(actor, *ref);
            if (std::isfinite(gap) && gap <= kBedRadius && (!best || gap < best_distance)) {
                best = ref.get();
                best_distance = gap;
            }
        }
        return best;
    }
    static bool travel_held(RE::Actor& actor) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || actor.IsInCombat() || actor.GetHostileToActor(player) || teammate(actor) ||
            (actor.niFlags.flags & static_cast<std::uint32_t>(RE::Actor::BOOL_FLAGS::kScenePackage)) != 0 ||
            FlatOrderAction::wait_observation(actor.GetFormID()).value_or(false))
            return true;
        if (const auto& extra = actor.extraList) {
            const TryReadLock lock{extra->extraRWLock};
            if (!lock.owns_lock() || extra->extraData.HasType(RE::ExtraAliasInstanceArray::TYPE)) return true;
        }
        return false;
    }
    static RE::TESObjectREFR* home_marker(RE::Actor& actor) {
        auto* location = actor.GetEditorLocation();
        if (!location) return nullptr;
        const auto marker = location->worldLocMarker.get();
        return marker && !marker->IsDeleted() ? marker.get() : nullptr;
    }
    // The world marker of a remembered place: the request's BGSLocation, only when the named plugin defines it.
    static RE::TESObjectREFR* place_marker(const runtime::RuntimeActionRequest& request) {
        auto* location = request.form != 0 ? RE::TESForm::GetFormByID<RE::BGSLocation>(request.form) : nullptr;
        const auto* file = location ? location->GetFile(0) : nullptr;
        const auto fold = [](unsigned char c) { return c >= 'A' && c <= 'Z' ? c + ('a' - 'A') : c; };
        if (!file || !std::ranges::equal(file->GetFilename(), request.form_plugin,
                [&](unsigned char a, unsigned char b) { return fold(a) == fold(b); }))
            return nullptr;
        const auto marker = location->worldLocMarker.get();
        return marker && !marker->IsDeleted() ? marker.get() : nullptr;
    }
    static bool within(const RE::TESObjectREFR& actor, const RE::TESObjectREFR& marker, double radius) {
        return same_area(actor, marker) && distance(actor, marker) <= radius;
    }
    static bool arrived(const RE::Actor& actor, const runtime::RuntimeActionRequest& request) {
        auto* marker = request.name == Name::go_to_place ? place_marker(request) : nullptr;
        return marker && within(actor, *marker, kPlaceRadius);
    }
    // Hands the action to its SYNTHWait function under a fresh ticket; apply() reads the script's answer later.
    static runtime::RuntimeActionResult dispatch(RE::Actor& actor, const runtime::RuntimeActionRequest& request,
        const char* function, std::uint32_t object) {
        std::string ticket;
        {
            std::scoped_lock lock{mutex_};
            std::random_device entropy; for (int i = 0; i < 4; ++i) ticket += std::to_string(entropy()) + "-";
            job_ = Job{ticket, request.action_id, request.cancellation, request.deadline};
        }
        auto* game = RE::GameVM::GetSingleton(); const auto vm = game ? game->GetVM() : nullptr;
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        const auto subject = std::bit_cast<std::int32_t>(actor.GetFormID());
        const bool queued = vm && (object == 0 ? vm->DispatchStaticCall("SYNTHWait", function, callback, ticket, subject)
            : vm->DispatchStaticCall("SYNTHWait", function, callback, ticket, subject, std::bit_cast<std::int32_t>(object)));
        if (!queued) {
            std::scoped_lock lock{mutex_};
            job_.reset();
            return {Status::failed, "NPC action script dispatch rejected; check the VR SYNTHWait.pex"};
        }
        return {Status::unavailable, "NPC action dispatched; awaiting the game's result", {}, {}, true};
    }
    // The game state that shows the action took place, read after the script answered.
    static std::optional<std::string> observed(RE::Actor& actor, const runtime::RuntimeActionRequest& request) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        switch (request.name) {
        case Name::come_closer:
            if (player && same_area(actor, *player) && distance(actor, *player) <= 400.0) return "the NPC walked up to the player";
            return std::nullopt;
        case Name::move_to: {
            auto* target = RE::TESForm::GetFormByID<RE::Actor>(request.form);
            if (target && same_area(actor, *target) && distance(actor, *target) <= 400.0) return "arrived: the NPC walked up to the target";
            return std::nullopt;
        }
        case Name::surrender:
            if (!actor.IsInCombat()) return "the NPC stopped fighting and will no longer start a fight";
            return std::nullopt;
        case Name::return_home:
            return "the NPC set off for its home marker; arrival is not observed";
        case Name::go_to_place:
            if (arrived(actor, request)) return "the NPC is at the place";
            return "the NPC set off for the place; arrival is not observed";
        case Name::sleep:
            if (sleeping(actor)) return "the NPC is lying down in a bed";
            return std::nullopt;
        case Name::make_follower:
            if (teammate(actor)) return "the NPC is now the player's companion";
            return std::nullopt;
        case Name::pickup_item: {
            auto* item = RE::TESForm::GetFormByID<RE::TESObjectREFR>(request.form);
            if (!item || item->IsDeleted() || !item->GetParentCell()) return "the item left the world for the NPC's inventory";
            return std::nullopt;
        }
        default:
            return std::nullopt;
        }
    }

public:
    // Pinned VR player, GameVM, form map and its read lock, hostility, reference resolution, form file and UI singleton.
    static void check_mappings() {
        const REL::Offset2ID mappings{};
        mapped_ = std::ranges::all_of(std::array{303410U, 996227U, 422985U, 691815U, 1573164U, 1148686U, 967277U, 1376557U, 548587U},
            [&](auto id) { return std::ranges::any_of(mappings, [id](const auto& m) { return m.id == id && m.offset != 0; }); });
    }
    static bool bind(RE::BSScript::IVirtualMachine& vm) {
        bool ok = vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "CurrentNpcAction", current, false));
        ok &= vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "FinishedNpcAction", finished, false));
        bound_ = ok;
        bool travel_ok = vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "CurrentTravel", current_travel, false));
        travel_ok &= vm.BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHWait", "FinishedTravel", finished_travel, false));
        travel_bound_ = travel_ok;
        return ok;
    }
    static bool ready() { return mapped_ && bound_; }
    static bool travel_ready() { return mapped_ && travel_bound_; }
    static void retire() {
        std::scoped_lock lock{mutex_};
        job_.reset();
        NpcTravel::get().reset();
    }
    // Game thread: player-confirmed Bring NPC (action.bring_npc) via SYNTHWait.TravelByFormIds.
    static std::optional<NpcTravel::Start> start_travel(const NpcTravel::Request& request) {
        using Outcome = NpcTravel::Outcome;
        using Action = NpcTravel::Action;
        if (!travel_ready() || request.action == Action::PLACE) return std::nullopt;
        try {
            if (request.playthroughId != playthrough_id()) return std::nullopt;
        } catch (...) {
            return std::nullopt;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(request.formId);
        const auto fold = [](unsigned char c) { return c >= 'A' && c <= 'Z' ? c + ('a' - 'A') : c; };
        if (!actor || actor->IsDeleted() || actor == player ||
            !std::ranges::equal(origin_plugin(*actor), request.originPlugin,
                                [&](unsigned char a, unsigned char b) { return fold(a) == fold(b); }))
            return std::nullopt;
        const auto blocked = NpcTravel::Start{Outcome::BLOCKED, {}};
        if (!player || menu_mode_active() || !player->GetParentCell() || player->IsInCombat() ||
            actor->IsDisabled() || actor->IsDead(false) || !actor->GetParentCell())
            return blocked;
        auto& book = NpcTravel::get();
        const auto npc = actor->GetFormID();
        const auto marker = book.marker(npc);
        if (request.action != Action::VISIT && travel_held(*actor)) return blocked;
        if (request.action == Action::RETURN && marker == 0) return NpcTravel::Start{Outcome::NO_RETURN, {}};
        if (request.action == Action::TELEPORT && book.full(npc)) return NpcTravel::Start{Outcome::FULL, {}};
        auto ticket = book.begin(npc, request.action);
        if (!ticket) return blocked;
        auto* game = RE::GameVM::GetSingleton();
        const auto vm = game ? game->GetVM() : nullptr;
        const RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> callback;
        const std::int32_t mode = request.action == Action::VISIT ? 0 : request.action == Action::TELEPORT ? 1 : 2;
        if (!vm || !vm->DispatchStaticCall("SYNTHWait", "TravelByFormIds", callback, *ticket, mode,
                                           std::bit_cast<std::int32_t>(npc), std::bit_cast<std::int32_t>(marker))) {
            book.finished(*ticket, NpcTravel::SCRIPT_BLOCKED, 0);
            return blocked;
        }
        spdlog::info("SYNTHVR NPC move: travel {} queued for {:08X}", mode, npc);
        return NpcTravel::Start{std::nullopt, std::move(*ticket)};
    }
    static runtime::RuntimeActionResult apply(RE::Actor& actor, const runtime::RuntimeActionRequest& request) {
        if (request.name == Name::take_held_item)
            return {Status::unsupported_runtime, "this NPC action requires the flat adapter"};
        if (!ready()) return {Status::unavailable, "the VR NPC action adapter is unavailable"};
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || &actor == player || request.action_id.empty() || request.cancellation.is_cancelled())
            return {Status::rejected, "the NPC action has no live owner"};
        if (core::SnapshotClock::now() >= request.deadline) return {Status::timed_out, "the NPC action expired before it ran"};
        {
            std::scoped_lock lock{mutex_};
            if (job_ && job_->action == request.action_id) {
                if (job_->cancellation.is_cancelled() || core::SnapshotClock::now() >= job_->deadline)
                    return {Status::timed_out, "the NPC action was started but its result was not observed in time"};
                if (job_->done && !job_->success) { job_->consumed = true; return {Status::rejected, "the game refused the NPC action"}; }
                if (job_->done) {
                    if (auto seen = observed(actor, request)) {
                        job_->consumed = true;
                        runtime::RuntimeActionResult result{Status::succeeded, std::move(*seen)};
                        result.at_place = arrived(actor, request);
                        return result;
                    }
                }
                return {Status::unavailable, "NPC action dispatched; awaiting the game's result", {}, {}, true};
            }
            if (job_ && !job_->consumed && !job_->cancellation.is_cancelled() && core::SnapshotClock::now() < job_->deadline)
                return {Status::unavailable, "another NPC action is still pending"};
        }
        // A new action only: a pending one is judged by its result above, even mid-animation.
        if (menu_mode_active()) return {Status::unavailable, "a menu is open"};
        if (actor.IsDead(false) || actor.IsDeleted() || actor.IsDisabled() || !actor.Get3D() || !actor.currentProcess ||
            actor.lifeState != 0 || actor.knockState != 0 || actor.inSyncAnim ||
            (actor.niFlags.flags & static_cast<std::uint32_t>(RE::Actor::BOOL_FLAGS::kScenePackage)) != 0)
            return {Status::unavailable, "the NPC is unavailable, restrained or in a scene"};
        const bool fighting = actor.IsInCombat() || actor.GetHostileToActor(player);
        if (request.name == Name::surrender ? !actor.IsInCombat() : fighting)
            return {Status::rejected, request.name == Name::surrender ? "the NPC is not fighting" : "the NPC is in combat or hostile"};
        // A VR Wait holds the NPC in its order slot until released.
        if (request.name != Name::surrender && request.name != Name::pickup_item &&
            FlatOrderAction::wait_observation(actor.GetFormID()).value_or(false))
            return {Status::rejected, "the NPC is waiting for the player; release the wait first"};
        const char* function{};
        std::uint32_t object{};
        switch (request.name) {
        case Name::come_closer:
            if (!same_area(actor, *player)) return {Status::unavailable, "the NPC and the player are not in the same area"};
            if (distance(actor, *player) <= 200.0) return {Status::succeeded, "the NPC is already next to the player"};
            function = "ComeCloserByFormId";
            break;
        case Name::move_to: {
            auto* target = RE::TESForm::GetFormByID<RE::Actor>(request.form);
            if (!target || target == player || target == &actor || target->IsDead(false) || target->IsDeleted() || target->IsDisabled() ||
                !target->Get3D())
                return {Status::unavailable, "target_unavailable: the target is gone, dead or not loaded"};
            if (target->GetHostileToActor(player)) return {Status::rejected, "target_unavailable: the target is hostile"};
            if (!same_area(actor, *target) || distance(actor, *target) > kMoveToRadius)
                return {Status::unavailable, "out_of_reach: the target is not near the NPC"};
            if (distance(actor, *target) <= 200.0) return {Status::succeeded, "arrived: the NPC is already next to the target"};
            function = "MoveToActorByFormIds"; object = target->GetFormID();
            break;
        }
        case Name::surrender:
            function = "SurrenderByFormId";
            break;
        case Name::return_home: {
            auto* marker = home_marker(actor);
            if (!marker) return {Status::rejected, "the NPC has no home marker the game can walk to"};
            function = "ReturnHomeByFormIds"; object = marker->GetFormID();
            break;
        }
        case Name::go_to_place: {
            auto* marker = place_marker(request);
            if (!marker) return {Status::rejected, "the place has no marker the game can walk to"};
            if (within(actor, *marker, kPlaceRadius)) {
                runtime::RuntimeActionResult result{Status::succeeded, "the NPC is already at the place"};
                result.at_place = true;
                return result;
            }
            // The same owned walk as Return Home: success is setting off.
            function = "ReturnHomeByFormIds"; object = marker->GetFormID();
            break;
        }
        case Name::sleep: {
            if (sleeping(actor)) return {Status::succeeded, "the NPC is already lying down in a bed"};
            auto* bed = nearest_bed(actor);
            if (!bed) return {Status::unavailable, "there is no reachable bed in the NPC's cell"};
            function = "SleepByFormIds"; object = bed->GetFormID();
            break;
        }
        case Name::make_follower:
            if (teammate(actor)) return {Status::succeeded, "the NPC already travels with the player"};
            function = "MakeFollowerByFormId";
            break;
        case Name::pickup_item: {
            auto* item = RE::TESForm::GetFormByID<RE::TESObjectREFR>(request.form);
            if (!item || item->IsDeleted() || item->IsDisabled() || !item->GetParentCell() || !item->GetObjectReference())
                return {Status::unavailable, "the item is no longer in the world"};
            if (!same_area(actor, *item) || distance(actor, *item) > 2048.0)
                return {Status::unavailable, "the item is out of the NPC's reach"};
            function = "PickupByFormIds"; object = item->GetFormID();
            break;
        }
        default:
            return {Status::unsupported_runtime, "not an NPC action"};
        }
        return dispatch(actor, request, function, object);
    }
};

}  // namespace synth::adapters::commonlib
