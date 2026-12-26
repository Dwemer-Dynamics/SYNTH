cmake_minimum_required(VERSION 3.25)

project(SYNTH VERSION 1.0.0 LANGUAGES CXX)

include(CTest)
include("${CMAKE_CURRENT_SOURCE_DIR}/cmake/DependencyPins.cmake")

set(CMAKE_CXX_STANDARD 23)
set(CMAKE_CXX_STANDARD_REQUIRED ON)
set(CMAKE_CXX_EXTENSIONS OFF)

option(SYNTH_BUILD_CORE_TESTS "Build engine-free native tests" ON)
option(SYNTH_BUILD_VR "Build the independent SYNTHVR plugin lane" OFF)
option(SYNTH_FETCH_VR_DEPENDENCIES "Fetch the pinned CommonLibF4VR source" OFF)
set(SYNTH_COMMONLIBF4VR_SOURCE_DIR "" CACHE PATH "Existing pinned CommonLibF4VR checkout")

# Build information: the git commit and its date in a generated header (cmake/BuildInfo.cmake).
# It is written once now, so the header exists for the first build, and refreshed before every build.
find_package(Git QUIET)
set(SYNTH_BUILD_INFO_DIR "${CMAKE_CURRENT_BINARY_DIR}/generated")
set(SYNTH_BUILD_INFO_FILE "${SYNTH_BUILD_INFO_DIR}/synth_build_info.h")
set(_synth_build_info_args
  "-DSYNTH_SOURCE_DIR=${CMAKE_CURRENT_SOURCE_DIR}"
  "-DSYNTH_BUILD_INFO_FILE=${SYNTH_BUILD_INFO_FILE}"
  "-DSYNTH_GIT_EXECUTABLE=${GIT_EXECUTABLE}")
execute_process(COMMAND "${CMAKE_COMMAND}" ${_synth_build_info_args}
  -P "${CMAKE_CURRENT_SOURCE_DIR}/cmake/BuildInfo.cmake")
add_custom_target(synth_build_info
  COMMAND "${CMAKE_COMMAND}" ${_synth_build_info_args} -P "${CMAKE_CURRENT_SOURCE_DIR}/cmake/BuildInfo.cmake"
  BYPRODUCTS "${SYNTH_BUILD_INFO_FILE}"
  COMMENT "Refreshing the SYNTH build information header"
  VERBATIM)

# Embedded default SYNTH.ini: built into synth_core (both SYNTH.dll and SYNTHVR.dll) so the plugin
# writes F4SE/Plugins/SYNTH.ini on first start instead of shipping it in the release archive.
set(SYNTH_DEFAULT_INI_SOURCE "${CMAKE_CURRENT_SOURCE_DIR}/Data/F4SE/Plugins/SYNTH.ini")
set(SYNTH_DEFAULT_INI_HEADER "${SYNTH_BUILD_INFO_DIR}/synth_default_ini_text.h")
set_property(DIRECTORY APPEND PROPERTY CMAKE_CONFIGURE_DEPENDS "${SYNTH_DEFAULT_INI_SOURCE}")
set(_synth_default_ini_args
  "-DSYNTH_DEFAULT_INI_SOURCE=${SYNTH_DEFAULT_INI_SOURCE}"
  "-DSYNTH_DEFAULT_INI_HEADER=${SYNTH_DEFAULT_INI_HEADER}")
execute_process(COMMAND "${CMAKE_COMMAND}" ${_synth_default_ini_args}
  -P "${CMAKE_CURRENT_SOURCE_DIR}/cmake/DefaultIni.cmake")
add_custom_target(synth_default_ini
  COMMAND "${CMAKE_COMMAND}" ${_synth_default_ini_args} -P "${CMAKE_CURRENT_SOURCE_DIR}/cmake/DefaultIni.cmake"
  BYPRODUCTS "${SYNTH_DEFAULT_INI_HEADER}"
  COMMENT "Refreshing the embedded default SYNTH.ini header"
  VERBATIM)

# synth_core: the engine-free code, compiled once into a static library that the tests and the
# plugin link. Every .cpp under these folders is picked up without editing this file; they must
# not include game headers.
set(_synth_core_folders core features net protocol)
set(_synth_core_globs "")
foreach(_synth_core_folder IN LISTS _synth_core_folders)
  list(APPEND _synth_core_globs "${CMAKE_CURRENT_SOURCE_DIR}/src/${_synth_core_folder}/*.cpp")
endforeach()
file(GLOB_RECURSE _synth_core_sources CONFIGURE_DEPENDS ${_synth_core_globs})
if(SYNTH_BUILD_VR)
  # Flat-only diary audio playback stays completely out of the VR static library & SYNTHVR.dll.
  list(FILTER _synth_core_sources EXCLUDE REGEX ".*/features/diary/DiaryAudioPlayer\\.cpp$")
endif()
add_library(synth_core STATIC ${_synth_core_sources})
add_dependencies(synth_core synth_build_info synth_default_ini)
target_include_directories(synth_core
  PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/src"
  PRIVATE "${SYNTH_BUILD_INFO_DIR}")
target_compile_features(synth_core PUBLIC cxx_std_23)
if(MSVC)
  target_compile_options(synth_core PRIVATE /W4 /permissive- /EHsc)
else()
  target_compile_options(synth_core PRIVATE -Wall -Wextra -Wpedantic)
endif()

if(SYNTH_BUILD_CORE_TESTS)
  set(_synth_test_suites
    native
    interact-creator
    wait-recovery
    transport
    json
    fake-server
    config
    diagnostics
    tasks
    lifecycle
    context
    targeting
    actions
    input
    audio
    presentation
    media-fetch
    radio
    adapters
    bgl-encounters
    bgl-map-tiles
    bgl-nav-graph)
  set(_synth_test_sources
    "tests/native/native_tests.cpp"
    "tests/native/interact_creator_tests.cpp"
    "tests/native/wait_recovery_tests.cpp"
    "tests/transport/transport_tests.cpp"
    "tests/json/json_tests.cpp"
    "tests/fake_server/fake_server_tests.cpp"
    "tests/config/config_tests.cpp"
    "tests/diagnostics/diagnostics_tests.cpp"
    "tests/tasks/task_lanes_tests.cpp"
    "tests/lifecycle/lifecycle_tests.cpp"
    "tests/context/context_tests.cpp"
    "tests/targeting/targeting_tests.cpp"
    "tests/actions/actions_tests.cpp"
    "tests/input/input_tests.cpp"
    "tests/audio/audio_tests.cpp"
    "tests/presentation/presentation_tests.cpp"
    "tests/media_fetch/media_fetch_tests.cpp"
    "tests/radio/radio_tests.cpp"
    "tests/adapters/adapters_tests.cpp"
    "tests/unit/bgl_encounters_test.cpp"
    "tests/unit/bgl_map_tiles_test.cpp"
    "tests/unit/bgl_nav_graph_test.cpp")

  set(_synth_protocol_native_source "${CMAKE_CURRENT_SOURCE_DIR}/tests/protocol_native/protocol_native_tests.cpp")
  if(EXISTS "${_synth_protocol_native_source}")
    list(APPEND _synth_test_suites protocol-native)
    list(APPEND _synth_test_sources "${_synth_protocol_native_source}")
  endif()

  # Wire golden-byte gate (R01): every v2 fixture through the production encoders and decoders.
  list(APPEND _synth_test_suites wire-golden)
  list(APPEND _synth_test_sources "tests/wire_golden/wire_golden_tests.cpp")

  find_package(Threads REQUIRED)
  list(LENGTH _synth_test_suites _synth_test_suite_count)
  math(EXPR _synth_test_suite_last "${_synth_test_suite_count} - 1")
  foreach(_synth_test_index RANGE ${_synth_test_suite_last})
    list(GET _synth_test_suites ${_synth_test_index} _synth_test_suite)
    list(GET _synth_test_sources ${_synth_test_index} _synth_test_source)
    set(_synth_test_target "synth-${_synth_test_suite}-tests")

    add_executable("${_synth_test_target}" "${_synth_test_source}")
    if(WIN32 AND _synth_test_suite STREQUAL "fake-server")
      target_sources("${_synth_test_target}" PRIVATE "src/audio/FillerVoice.cpp")
    endif()
    target_link_libraries("${_synth_test_target}" PRIVATE synth_core)
    if(_synth_test_suite STREQUAL "native" OR
       _synth_test_suite STREQUAL "tasks" OR
       _synth_test_suite STREQUAL "lifecycle" OR
       _synth_test_suite STREQUAL "radio" OR
       _synth_test_suite STREQUAL "adapters")
      target_link_libraries("${_synth_test_target}" PRIVATE Threads::Threads)
    endif()
    if(MSVC)
      target_compile_options("${_synth_test_target}" PRIVATE /W4 /permissive- /EHsc /bigobj)
      # The session suites keep every case in one main(), whose optimized frame outgrows the 1 MiB default stack.
      target_link_options("${_synth_test_target}" PRIVATE /STACK:8388608)
    else()
      target_compile_options("${_synth_test_target}" PRIVATE -Wall -Wextra -Wpedantic)
    endif()
    if(_synth_test_suite STREQUAL "protocol-native" OR _synth_test_suite STREQUAL "wire-golden")
      add_test(NAME "${_synth_test_target}" COMMAND "${_synth_test_target}" "${CMAKE_CURRENT_SOURCE_DIR}")
    else()
      add_test(NAME "${_synth_test_target}" COMMAND "${_synth_test_target}")
    endif()
    set_tests_properties("${_synth_test_target}" PROPERTIES WORKING_DIRECTORY "${CMAKE_CURRENT_SOURCE_DIR}")
  endforeach()

  if(WIN32)
    # Exercise the production playback header with deterministic fake device APIs.
    add_executable(synth-native-playback-tests "tests/audio/native_playback_tests.cpp" "src/audio/FillerVoice.cpp")
    target_include_directories(synth-native-playback-tests BEFORE PRIVATE "${CMAKE_CURRENT_SOURCE_DIR}/tests/audio/fake_windows")
    target_link_libraries(synth-native-playback-tests PRIVATE synth_core)
    if(MSVC)
      target_compile_options(synth-native-playback-tests PRIVATE /W4 /permissive- /EHsc)
    endif()
    add_test(NAME synth-native-playback-tests COMMAND synth-native-playback-tests)
    set_tests_properties(synth-native-playback-tests PROPERTIES WORKING_DIRECTORY "${CMAKE_CURRENT_SOURCE_DIR}")
  endif()

  # Offline acceptance checks for first-start SYNTH.ini generation and override precedence.
  add_executable(synth-default-ini-accept "tools/default_ini_accept.cpp")
  target_link_libraries(synth-default-ini-accept PRIVATE synth_core)
  if(MSVC)
    target_compile_options(synth-default-ini-accept PRIVATE /W4 /permissive- /EHsc)
  else()
    target_compile_options(synth-default-ini-accept PRIVATE -Wall -Wextra -Wpedantic)
  endif()
  add_test(NAME synth-default-ini-accept COMMAND synth-default-ini-accept)
  set_tests_properties(synth-default-ini-accept PROPERTIES WORKING_DIRECTORY "${CMAKE_CURRENT_SOURCE_DIR}")
endif()

if(SYNTH_BUILD_VR)
  if(NOT WIN32 OR NOT CMAKE_SIZEOF_VOID_P EQUAL 8)
    message(FATAL_ERROR "SYNTHVR.dll requires a Windows x64 toolchain")
  endif()

  set(_synth_vr_entry "${CMAKE_CURRENT_SOURCE_DIR}/src/vr/plugin_entry.cpp")
  if(NOT EXISTS "${_synth_vr_entry}")
    message(FATAL_ERROR
      "SYNTHVR lane requested, but src/vr/plugin_entry.cpp does not exist. "
      "No DLL will be fabricated; implement the VR entry point first.")
  endif()

  if(NOT CMAKE_TOOLCHAIN_FILE)
    message(FATAL_ERROR
      "SYNTHVR requires vcpkg integration. Configure with "
      "-DCMAKE_TOOLCHAIN_FILE=<vcpkg-root>/scripts/buildsystems/vcpkg.cmake "
      "-DVCPKG_TARGET_TRIPLET=x64-windows-static-md and install "
      "rsm-mmio:x64-windows-static-md and spdlog:x64-windows-static-md.")
  endif()

  find_package(mmio CONFIG QUIET)
  find_package(spdlog CONFIG QUIET)
  if(NOT TARGET mmio::mmio OR NOT TARGET spdlog::spdlog)
    message(FATAL_ERROR
      "SYNTHVR requires the vcpkg packages rsm-mmio:x64-windows-static-md and "
      "spdlog:x64-windows-static-md so the shipped DLL does not import "
      "spdlog.dll or fmt.dll. Install them with "
      "vcpkg install rsm-mmio:x64-windows-static-md spdlog:x64-windows-static-md, "
      "then configure with the vcpkg CMAKE_TOOLCHAIN_FILE.")
  endif()

  # These options must be set before CommonLibF4VR is fetched or added so its
  # configure step cannot retain the flat/NG defaults or enable dependency tests.
  set(ENABLE_FALLOUT_F4 OFF CACHE BOOL "Build flat Fallout 4 support" FORCE)
  set(ENABLE_FALLOUT_NG OFF CACHE BOOL "Build next-gen Fallout 4 support" FORCE)
  set(ENABLE_FALLOUT_VR ON CACHE BOOL "Build Fallout 4 VR support" FORCE)
  set(BUILD_TESTS OFF CACHE BOOL "Build dependency tests" FORCE)

  if(SYNTH_COMMONLIBF4VR_SOURCE_DIR)
    get_filename_component(_synth_commonlibf4vr "${SYNTH_COMMONLIBF4VR_SOURCE_DIR}" ABSOLUTE)
  elseif(SYNTH_FETCH_VR_DEPENDENCIES)
    include(FetchContent)
    FetchContent_Declare(commonlibf4vr
      GIT_REPOSITORY "${SYNTH_COMMONLIBF4VR_REPOSITORY}"
      GIT_TAG "${SYNTH_COMMONLIBF4VR_REVISION}"
      GIT_SHALLOW FALSE
      GIT_SUBMODULES_RECURSE TRUE)
    FetchContent_MakeAvailable(commonlibf4vr)
    set(_synth_commonlibf4vr "${commonlibf4vr_SOURCE_DIR}")
  else()
    message(FATAL_ERROR
      "SYNTHVR requires the pinned CommonLibF4VR source. Set "
      "SYNTH_COMMONLIBF4VR_SOURCE_DIR or enable SYNTH_FETCH_VR_DEPENDENCIES. "
      "F4SEVR 0.6.21 and VR Address Library v1.14.0 are required external runtime installs, not vendored inputs.")
  endif()

  if(NOT TARGET CommonLibF4)
    if(NOT EXISTS "${_synth_commonlibf4vr}/CommonLibF4/CMakeLists.txt")
      message(FATAL_ERROR
        "SYNTH_COMMONLIBF4VR_SOURCE_DIR must name the pinned CommonLibF4VR repository root; "
        "CommonLibF4/CMakeLists.txt was not found under ${_synth_commonlibf4vr}.")
    endif()
    add_subdirectory("${_synth_commonlibf4vr}/CommonLibF4" "_deps/commonlibf4vr-build" EXCLUDE_FROM_ALL)
  endif()

  add_library(SYNTHVR SHARED
    "${_synth_vr_entry}"
    "src/audio/FillerVoice.cpp"
    "${CMAKE_CURRENT_SOURCE_DIR}/src/fallout/adapter_descriptor.hpp"
    "${CMAKE_CURRENT_SOURCE_DIR}/src/fallout/adapter_lifecycle.hpp"
    "${CMAKE_CURRENT_SOURCE_DIR}/src/fallout/commonlib_actions.hpp"
    "${CMAKE_CURRENT_SOURCE_DIR}/src/fallout/commonlib_capture.hpp"
    "${CMAKE_CURRENT_SOURCE_DIR}/src/client/plugin_session.hpp"
    "${CMAKE_CURRENT_SOURCE_DIR}/src/fallout/detail/runtime_base.hpp"
    "src/fallout/vr/VrDashboard.h"
    "src/fallout/vr/VrDashboard.cpp"
    "${CMAKE_CURRENT_SOURCE_DIR}/src/fallout/vr/vr_fallout_runtime.hpp"
    "${CMAKE_CURRENT_SOURCE_DIR}/src/ui/settings_catalog.hpp"
    "${CMAKE_CURRENT_SOURCE_DIR}/src/ui/settings_store.hpp")
  target_sources(SYNTHVR PRIVATE
    src/fallout/vr/VrObservationQueue.h src/fallout/vr/VrObservationQueue.cpp
    src/fallout/vr/VrObservations.h src/fallout/vr/VrObservations.cpp
    src/fallout/vr/VrWorldEvents.h src/fallout/vr/VrWorldEvents.cpp
    src/fallout/vr/VrDetailEvents.h src/fallout/vr/VrDetailEvents.cpp
    src/fallout/vr/VrPerceptionScan.h src/fallout/vr/VrPerceptionScan.cpp
    src/fallout/vr/VrLocationCatalog.h src/fallout/vr/VrLocationCatalog.cpp
    src/fallout/vr/VrDrunkStumble.h src/fallout/vr/VrDrunkStumble.cpp
    src/fallout/vr/VrObjectNpcHooks.h src/fallout/vr/VrObjectNpcHooks.cpp)
  target_sources(SYNTHVR PRIVATE src/fallout/vr/VrEquipment.h src/fallout/vr/VrEquipment.cpp
    src/fallout/vr/VrExchange.h src/fallout/vr/VrExchange.cpp)
  target_sources(SYNTHVR PRIVATE src/fallout/vr/VrInput.h src/fallout/vr/VrInput.cpp)
  target_sources(SYNTHVR PRIVATE src/fallout/vr/VrOpenVr.h src/fallout/vr/VrHaptics.h src/fallout/vr/VrHaptics.cpp
    src/fallout/vr/VrWrist.h src/fallout/vr/VrWrist.cpp src/fallout/vr/WristFace.h
    src/fallout/vr/VrSubtitles.h src/fallout/vr/VrSubtitles.cpp)
  target_sources(SYNTHVR PRIVATE src/fallout/vr/VrFrik.h src/fallout/vr/VrFrik.cpp
    src/fallout/vr/VrGestures.h src/fallout/vr/VrGestures.cpp)
  target_sources(SYNTHVR PRIVATE src/fallout/vr/VrContextSources.h src/fallout/vr/VrContextSources.cpp)
  target_sources(SYNTHVR PRIVATE src/fallout/vr/VrStatus.h src/fallout/vr/VrStatus.cpp)
  target_link_libraries(SYNTHVR PRIVATE synth_core CommonLibF4::CommonLibF4 winhttp xaudio2 winmm
    shell32 windowscodecs ole32 oleaut32 gdi32 bcrypt)
  target_link_libraries(SYNTHVR PRIVATE gdiplus)
  target_compile_definitions(SYNTHVR PRIVATE SYNTH_WITH_F4SEVR=1 WIN32_LEAN_AND_MEAN NOMINMAX
    _WIN32_WINNT=0x0A00 WINVER=0x0A00)
  if(MSVC)
    # The shared session templates exceed the standard COFF section limit.
    target_compile_options(SYNTHVR PRIVATE /bigobj)
  endif()
  # src/PCH.h picks the CommonLibF4VR headers from SYNTH_WITH_F4SEVR.
  target_precompile_headers(SYNTHVR PRIVATE "${CMAKE_CURRENT_SOURCE_DIR}/src/PCH.h")
  set_target_properties(SYNTHVR PROPERTIES PREFIX "" OUTPUT_NAME "SYNTHVR")
endif()

# Papyrus: compiles papyrus/Source/SYNTHNative.psc with the pinned Caprica compiler through
# scripts/build_papyrus.py, which checks the compiler hash and compiles twice for reproducibility.
# Game script imports are never distributed, so both paths are local cache variables; without them
# the papyrus target does nothing.
set(SYNTH_PAPYRUS_COMPILER "" CACHE FILEPATH "Pinned Caprica.exe (v0.1.5) used by the papyrus target")
set(SYNTH_PAPYRUS_IMPORTS "" CACHE PATH "Folder of Fallout 4 .pex imports for the papyrus target (ScriptObject.pex and friends)")
set(SYNTH_PAPYRUS_OUTPUT_DIR "${CMAKE_CURRENT_BINARY_DIR}/papyrus")
find_package(Python3 QUIET COMPONENTS Interpreter)
if(SYNTH_PAPYRUS_COMPILER AND SYNTH_PAPYRUS_IMPORTS AND Python3_Interpreter_FOUND)
  add_custom_target(papyrus
    COMMAND "${Python3_EXECUTABLE}" "${CMAKE_CURRENT_SOURCE_DIR}/scripts/build_papyrus.py"
      --compiler "${SYNTH_PAPYRUS_COMPILER}" --imports "${SYNTH_PAPYRUS_IMPORTS}"
      --output "${SYNTH_PAPYRUS_OUTPUT_DIR}"
    WORKING_DIRECTORY "${CMAKE_CURRENT_SOURCE_DIR}"
    COMMENT "Compiling the SYNTH Papyrus scripts into ${SYNTH_PAPYRUS_OUTPUT_DIR}"
    VERBATIM)
else()
  add_custom_target(papyrus
    COMMAND "${CMAKE_COMMAND}" -E echo
      "papyrus: set SYNTH_PAPYRUS_COMPILER and SYNTH_PAPYRUS_IMPORTS (and have Python 3) to compile the SYNTH Papyrus scripts."
    VERBATIM)
endif()

# Deploy: copies SYNTHVR.dll, its PDB and the compiled Papyrus scripts to an
# MO2 mod folder (cmake/Deploy.cmake). Off by default: nothing is deployed until SYNTH_DEPLOY_DIR
# names a folder. Run it with: cmake --build <dir> --config <config> --target deploy
set(SYNTH_DEPLOY_DIR "" CACHE PATH "MO2 mod folder the deploy target copies the plugin into (empty: deploy off)")
option(SYNTH_DEPLOY_ON_BUILD "Deploy on every build, not only with --target deploy" OFF)
if(TARGET SYNTHVR)
  if(SYNTH_DEPLOY_DIR)
    set(_synth_deploy_in_all "")
    if(SYNTH_DEPLOY_ON_BUILD)
      set(_synth_deploy_in_all ALL)
    endif()
    add_custom_target(deploy ${_synth_deploy_in_all}
      COMMAND "${CMAKE_COMMAND}"
        "-DSYNTH_SOURCE_DIR=${CMAKE_CURRENT_SOURCE_DIR}"
        "-DSYNTH_DEPLOY_DIR=${SYNTH_DEPLOY_DIR}"
        "-DSYNTH_PLUGIN_FILE=$<TARGET_FILE:SYNTHVR>"
        "-DSYNTH_SYMBOL_FILE=$<TARGET_PDB_FILE:SYNTHVR>"
        "-DSYNTH_PAPYRUS_OUTPUT_DIR=${SYNTH_PAPYRUS_OUTPUT_DIR}"
        -P "${CMAKE_CURRENT_SOURCE_DIR}/cmake/Deploy.cmake"
      COMMENT "Deploying SYNTHVR to ${SYNTH_DEPLOY_DIR}"
      VERBATIM)
    add_dependencies(deploy SYNTHVR papyrus)
  else()
    add_custom_target(deploy
      COMMAND "${CMAKE_COMMAND}" -E echo
        "deploy is off: set SYNTH_DEPLOY_DIR to an MO2 mod folder to deploy SYNTHVR."
      VERBATIM)
  endif()
endif()
