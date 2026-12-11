// First source of the synth_core static library. Engine-free code in src/core, src/features,
// src/net and src/protocol is compiled into synth_core; both build systems pick up new .cpp files
// in those folders without being edited. Only this file includes the generated header, so a new commit
// recompiles one file.

#include "core/build_info.hpp"

#include "synth_build_info.h"

namespace synth::core {

std::string_view build_commit() noexcept { return SYNTH_BUILD_COMMIT; }

std::string_view build_commit_date() noexcept { return SYNTH_BUILD_COMMIT_DATE; }

} // namespace synth::core
