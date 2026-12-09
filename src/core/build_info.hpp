#pragma once

#include <string_view>

namespace synth::core {

// The git commit this build was made from and that commit's date (YYYY-MM-DD). Both come from the
// header the build generates: cmake/BuildInfo.cmake for CMake, xmake.lua for xmake. A build from a
// tree without git reports "unknown" for both.
[[nodiscard]] std::string_view build_commit() noexcept;
[[nodiscard]] std::string_view build_commit_date() noexcept;

} // namespace synth::core
