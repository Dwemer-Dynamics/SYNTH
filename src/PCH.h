// Precompiled header for the plugin DLLs: SYNTH.dll (flat, xmake.lua) and SYNTHVR.dll (VR,
// CMakeLists.txt). Each build system force-includes it into every plugin translation unit.
//
// The lane is chosen by the ABI macro the build sets: SYNTH_WITH_F4SE for the flat lane, which
// builds against libxse/CommonLibF4, and SYNTH_WITH_F4SEVR for the VR lane, which builds against
// CommonLibF4VR. Both libraries use the same header names, so the lane's include path decides which
// one is read. With neither macro set (synth_core and the engine-free tests) only the standard
// library is included, so no game header ever reaches those builds.

#pragma once

#if defined(SYNTH_WITH_F4SE) && defined(SYNTH_WITH_F4SEVR)
#error "flat and VR ABI macros are mutually exclusive"
#endif

#if defined(SYNTH_WITH_F4SE)
// Flat lane: libxse/CommonLibF4.
#include <F4SE/F4SE.h>
#include <RE/Fallout.h>
#include <spdlog/spdlog.h>
#elif defined(SYNTH_WITH_F4SEVR)
// VR lane: CommonLibF4VR.
#include <F4SE/F4SE.h>
#include <RE/Fallout.h>
#include <spdlog/spdlog.h>
#endif

// Standard library headers the plugin code already includes.
#include <algorithm>
#include <array>
#include <atomic>
#include <bit>
#include <cctype>
#include <charconv>
#include <chrono>
#include <cmath>
#include <compare>
#include <concepts>
#include <condition_variable>
#include <cstddef>
#include <cstdint>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <deque>
#include <exception>
#include <filesystem>
#include <fstream>
#include <functional>
#include <future>
#include <initializer_list>
#include <iomanip>
#include <iterator>
#include <limits>
#include <list>
#include <locale>
#include <map>
#include <memory>
#include <mutex>
#include <numbers>
#include <optional>
#include <random>
#include <ranges>
#include <regex>
#include <span>
#include <sstream>
#include <stdexcept>
#include <string>
#include <string_view>
#include <system_error>
#include <thread>
#include <tuple>
#include <type_traits>
#include <unordered_map>
#include <unordered_set>
#include <utility>
#include <variant>
#include <vector>
