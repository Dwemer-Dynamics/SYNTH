// Flat Fallout 4 adapter for starting the off-thread Background Life navmesh graph builder at kGameDataReady.
// Strictly excluded from SYNTHVR (SYNTH_WITH_F4SEVR).
#pragma once

namespace synth::adapters::commonlib {

// Game thread (kGameDataReady): captures the loaded plugin list as plain data and launches BglNavGraph off-thread.
void start_bgl_nav_graph() noexcept;

}  // namespace synth::adapters::commonlib
