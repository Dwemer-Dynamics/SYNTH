// Deterministic engine-free C++23 unit tests for WaitPositionGuard deceleration anchoring
// and post-anchor hold escape radius (P7B live playtest Wait Here / conversation hold fix).

#include "fallout/wait_recovery.hpp"

#include <chrono>
#include <iostream>
#include <limits>
#include <stdexcept>

namespace {

using namespace std::chrono_literals;
using synth::core::SnapshotClock;
using synth::runtime::WaitAnchorEvent;
using synth::runtime::WaitHoldClock;
using synth::runtime::WaitPhysicalProof;
using synth::runtime::WaitPositionGuard;
using synth::runtime::WaitSettleClock;

int g_checks = 0;

void check(bool condition, const char* message) {
    ++g_checks;
    if (!condition) {
        throw std::runtime_error(message);
    }
}

WaitPhysicalProof make_owned_proof(double distance, double speed) {
    return WaitPhysicalProof{
        true,          // actor_available
        true,          // target_owned
        true,          // package_owned
        false,         // aliases_clear
        false,         // restrained
        true,          // same_cell
        distance,      // distance
        speed,         // speed
        true,          // package_observed
        0x09000900U,   // owned_package
    };
}

// 1. Live playtest repro (Marcy Long): walking NPC (speed=71.6, distance=81.1 over 1-2s while
//    package_owned=true, target_owned=true) must NOT trigger interrupted()/escaped, must re-anchor
//    once speed <= 5.0, and must settle cleanly.
void test_walking_npc_decelerates_anchors_and_settles() {
    const auto t0 = SnapshotClock::now();
    WaitPositionGuard guard;
    WaitSettleClock settle;

    // Pending phase while ApplyByFormIds runs on Papyrus VM: walking 60.9u is not an interruption.
    auto pending = make_owned_proof(60.9, 71.6);
    pending.target_owned = false;
    pending.package_owned = false;
    pending.owned_package = 0;
    check(!guard.interrupted(pending, t0), "pending walk before package ownership must not interrupt");
    check(guard.observe_active_package(pending, true, t0) == WaitAnchorEvent::none,
          "pending walk without owned package must not start deceleration or anchor");
    check(!guard.decelerating() && !guard.anchored(), "guard must remain pending before ownership");

    // Owned Wait package 09000900 activates while Marcy is still walking (speed=71.6, pending displacement 60.9).
    const auto t1 = t0 + 250ms;
    const auto active_moving = make_owned_proof(60.9, 71.6);
    check(guard.observe_active_package(active_moving, true, t1) == WaitAnchorEvent::deceleration_started,
          "active owned package on moving actor must enter deceleration instead of anchoring");
    check(guard.decelerating(), "guard must report decelerating state while actor slows down");
    check(!guard.anchored(), "guard must NOT finalize anchored while speed > 5.0");

    // 1.034s later (exact live log failure point): Marcy has coasted distance=81.1 at speed=71.6.
    const auto t2 = t1 + 1034ms;
    const auto coasting_1 = make_owned_proof(81.1, 71.6);
    check(!guard.interrupted(coasting_1, t2), "coasting at distance=81.1, speed=71.6 must NOT interrupt as escaped");
    check(guard.observe_active_package(coasting_1, true, t2) == WaitAnchorEvent::none,
          "still-moving actor must not lock final anchor yet");
    check(guard.decelerating() && !guard.anchored(), "guard must remain decelerating while speed > 5.0");

    // 1.75s after package start: still slowing down (distance=112.0, speed=18.5).
    const auto t3 = t1 + 1750ms;
    const auto coasting_2 = make_owned_proof(112.0, 18.5);
    check(!guard.interrupted(coasting_2, t3), "continued deceleration within leash and grace window must not interrupt");
    check(guard.observe_active_package(coasting_2, true, t3) == WaitAnchorEvent::none,
          "actor at speed=18.5 must not lock final anchor yet");

    // 2.0s after package start: Marcy finishes decelerating (distance=118.4, speed=3.2 <= 5.0).
    const auto t4 = t1 + 2000ms;
    const auto stopped_at_coast = make_owned_proof(118.4, 3.2);
    check(!guard.interrupted(stopped_at_coast, t4), "decelerated actor within leash must not interrupt");
    check(guard.observe_active_package(stopped_at_coast, true, t4) == WaitAnchorEvent::anchored,
          "decelerated actor with speed <= 5.0 must lock final anchor");
    check(guard.anchored() && !guard.decelerating(), "guard must transition from decelerating to anchored");

    // Caller copies actor's stopped position into lease.position -> proof distance resets to 0.0.
    const auto anchored_proof = make_owned_proof(0.0, 0.0);
    check(!settle.observe(anchored_proof, t4, WaitPhysicalProof::kHoldEscapeRadius),
          "first stopped sample must arm the 100ms settle timer");
    check(!settle.observe(anchored_proof, t4 + 99ms, WaitPhysicalProof::kHoldEscapeRadius),
          "settle clock must honor the full 100ms window");
    check(settle.observe(anchored_proof, t4 + 100ms, WaitPhysicalProof::kHoldEscapeRadius),
          "stopped anchored actor must settle cleanly after 100ms");

    // Once anchored, subsequent calls must never silently re-anchor.
    check(guard.observe_active_package(make_owned_proof(250.0, 0.0), true, t4 + 200ms) == WaitAnchorEvent::none,
          "anchored guard must never silently re-anchor");
}

// 2. Post-anchor idle micro-shift (distance=96.0, speed=0.0) remains held;
//    true escape (distance=250.0 or !same_cell or !actor_available) triggers interrupted().
void test_post_anchor_micro_shift_vs_true_escape() {
    const auto t0 = SnapshotClock::now();
    WaitPositionGuard guard;

    // Actor already stopped on first active observation (even after large delayed-Apply walk).
    const auto stopped_initial = make_owned_proof(420.0, 0.0);
    check(guard.observe_active_package(stopped_initial, true, t0) == WaitAnchorEvent::anchored,
          "already-stopped actor must anchor immediately on first active package observation");
    check(guard.anchored() && !guard.decelerating(), "immediately anchored actor must not be decelerating");

    // Idle micro-shift within 192u (e.g. distance=96.0 and boundary 192.0) remains held.
    const auto micro_shift = make_owned_proof(96.0, 0.0);
    check(!guard.interrupted(micro_shift, t0 + 1s), "post-anchor micro-shift at 96u must NOT interrupt");
    check(micro_shift.stationary(WaitPhysicalProof::kHoldEscapeRadius),
          "96u stopped actor must satisfy 192u stationary proof");
    check(micro_shift.held(WaitPhysicalProof::kHoldEscapeRadius),
          "96u stopped actor must satisfy 192u held proof");

    const auto boundary = make_owned_proof(192.0, 5.0);
    check(!guard.interrupted(boundary, t0 + 2s), "actor at exact 192u escape boundary must remain held");
    check(boundary.held(WaitPhysicalProof::kHoldEscapeRadius),
          "actor at exact 192u / speed 5.0 boundary must satisfy held proof");

    // True escape beyond 192u (both just past boundary and 250u) must interrupt.
    const auto just_escaped = make_owned_proof(192.1, 0.0);
    check(guard.interrupted(just_escaped, t0 + 3s), "distance 192.1u past anchor must trigger interrupted");
    check(!just_escaped.stationary(WaitPhysicalProof::kHoldEscapeRadius),
          "distance 192.1u must fail stationary proof");

    const auto far_escaped = make_owned_proof(250.0, 0.0);
    check(guard.interrupted(far_escaped, t0 + 3s), "distance 250u past anchor must trigger interrupted");
    check(!far_escaped.held(WaitPhysicalProof::kHoldEscapeRadius), "distance 250u must fail held proof");

    // Cell change, actor unavailability, and invalid distances must always interrupt.
    auto wrong_cell = make_owned_proof(0.0, 0.0);
    wrong_cell.same_cell = false;
    check(guard.interrupted(wrong_cell, t0 + 3s), "cell change must trigger interrupted");

    auto unavailable = make_owned_proof(0.0, 0.0);
    unavailable.actor_available = false;
    check(guard.interrupted(unavailable, t0 + 3s), "unavailable actor must trigger interrupted");

    auto nan_distance = make_owned_proof(std::numeric_limits<double>::quiet_NaN(), 0.0);
    check(guard.interrupted(nan_distance, t0 + 3s), "NaN distance must trigger interrupted");

    auto neg_distance = make_owned_proof(-1.0, 0.0);
    check(guard.interrupted(neg_distance, t0 + 3s), "negative distance must trigger interrupted");
}

// 3. Unbounded runaway while decelerating (distance > 384.0) or failure to stop within the
//    bounded deceleration grace window (5s) must trigger interrupted().
void test_deceleration_runaway_timeout_and_pause() {
    const auto t0 = SnapshotClock::now();

    // Case A: Runaway past 384u settling leash during deceleration.
    {
        WaitPositionGuard guard;
        check(guard.observe_active_package(make_owned_proof(10.0, 80.0), true, t0) ==
                  WaitAnchorEvent::deceleration_started,
              "moving actor must start deceleration");
        check(!guard.interrupted(make_owned_proof(384.0, 80.0), t0 + 1s),
              "distance right at 384u leash must remain allowed while decelerating");
        check(guard.interrupted(make_owned_proof(384.1, 80.0), t0 + 1s),
              "runaway beyond 384u settling leash must trigger interrupted");
        check(guard.observe_active_package(make_owned_proof(385.0, 0.0), true, t0 + 1s) == WaitAnchorEvent::none,
              "actor past 384u leash must not lock anchor");
    }

    // Case B: Actor never decelerates within the 5s grace window.
    {
        WaitPositionGuard guard;
        check(guard.observe_active_package(make_owned_proof(10.0, 60.0), true, t0) ==
                  WaitAnchorEvent::deceleration_started,
              "moving actor must start deceleration");
        check(!guard.interrupted(make_owned_proof(120.0, 40.0), t0 + 4999ms),
              "decelerating actor before 5s deadline must not time out early");
        check(guard.interrupted(make_owned_proof(120.0, 40.0), t0 + 5000ms),
              "actor still moving at 5s deceleration deadline must trigger interrupted");
        check(guard.interrupted(make_owned_proof(120.0, 0.0), t0 + 5001ms),
              "actor strictly past 5s deceleration deadline must trigger interrupted");
        check(guard.observe_active_package(make_owned_proof(120.0, 0.0), true, t0 + 5001ms) == WaitAnchorEvent::none,
              "actor past 5s deceleration deadline must not lock anchor");
    }

    // Case C: Actor stops right at the 5s deadline -> allowed to anchor cleanly.
    {
        WaitPositionGuard guard;
        check(guard.observe_active_package(make_owned_proof(10.0, 60.0), true, t0) ==
                  WaitAnchorEvent::deceleration_started,
              "moving actor must start deceleration");
        const auto stopped_at_deadline = make_owned_proof(150.0, 4.5);
        check(!guard.interrupted(stopped_at_deadline, t0 + 5000ms),
              "actor that finished stopping at exact 5s deadline must not be interrupted");
        check(guard.observe_active_package(stopped_at_deadline, true, t0 + 5000ms) == WaitAnchorEvent::anchored,
              "actor stopped at exact 5s deadline must lock final anchor");
    }

    // Case D: Menu pause extends the deceleration grace window just like WaitHoldClock.
    {
        WaitPositionGuard guard;
        WaitHoldClock hold;
        check(guard.observe_active_package(make_owned_proof(10.0, 70.0), true, t0) ==
                  WaitAnchorEvent::deceleration_started,
              "moving actor must start deceleration before pause");
        guard.pause(10s);
        check(!guard.interrupted(make_owned_proof(90.0, 50.0), t0 + 14s),
              "10s menu pause must preserve the 5s unpaused deceleration window");
        check(guard.observe_active_package(make_owned_proof(95.0, 0.0), true, t0 + 14s) == WaitAnchorEvent::anchored,
              "actor stopping within unpaused grace window must anchor");
        hold.start(t0 + 14s);
        check(!hold.expired(t0 + 103s) && hold.expired(t0 + 104s),
              "WaitHoldClock must still grant a full 90s hold after deceleration");
    }

    // Case E: Cancelled / expired owner cannot start deceleration or lock anchor.
    {
        WaitPositionGuard guard;
        check(guard.observe_active_package(make_owned_proof(0.0, 70.0), false, t0) == WaitAnchorEvent::none,
              "inactive owner must not start deceleration");
        check(!guard.decelerating() && !guard.anchored(), "inactive owner must leave guard pending");
    }

    // Case F: NaN or negative speed must never satisfy stopped() or lock an anchor.
    {
        WaitPositionGuard guard;
        const auto nan_speed = make_owned_proof(10.0, std::numeric_limits<double>::quiet_NaN());
        check(!nan_speed.stopped(), "NaN speed must not satisfy stopped()");
        check(guard.observe_active_package(nan_speed, true, t0) == WaitAnchorEvent::deceleration_started,
              "NaN speed must enter deceleration rather than locking anchor");
        check(!guard.anchored(), "NaN speed must not lock anchor");
        const auto neg_speed = make_owned_proof(12.0, -1.0);
        check(!neg_speed.stopped(), "negative speed must not satisfy stopped()");
        check(guard.observe_active_package(neg_speed, true, t0 + 1s) == WaitAnchorEvent::none,
              "negative speed must not lock anchor");
        check(guard.interrupted(nan_speed, t0 + 5000ms),
              "NaN speed at deceleration deadline must trigger interrupted");
        check(guard.interrupted(neg_speed, t0 + 5000ms),
              "negative speed at deceleration deadline must trigger interrupted");
    }
}

} // namespace

int main() {
    try {
        test_walking_npc_decelerates_anchors_and_settles();
        test_post_anchor_micro_shift_vs_true_escape();
        test_deceleration_runaway_timeout_and_pause();
        std::cout << "wait_recovery_tests passed (" << g_checks << " checks)\n";
        return 0;
    } catch (const std::exception& ex) {
        std::cerr << "wait_recovery_tests failed: " << ex.what() << "\n";
        return 1;
    }
}
