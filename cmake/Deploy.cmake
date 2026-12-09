# Copies a built SYNTH plugin into a Mod Organizer 2 mod folder. The folder mirrors Fallout 4's
# Data folder, as MO2 mods do:
#
#   F4SE/Plugins/<plugin>.dll       the plugin from this build (SYNTH.dll or SYNTHVR.dll)
#   F4SE/Plugins/<plugin>.pdb       its symbols, when the build produced them
#   F4SE/Plugins/SYNTH.ini          the default settings from Data/F4SE/Plugins/SYNTH.ini; the
#                                   player's own SYNTH_custom.ini is never written
#   Scripts/*.pex                   Papyrus scripts compiled by the papyrus target, when it ran
#   Scripts/Source/User/*.psc       the sources of those compiled scripts, from papyrus/Source
#
# This is a development deploy, not a release: release archives come from
# scripts/package_release.py, which also adds SYNTH.esp, the licences and the manifests.
# Nothing in the destination is ever deleted.
#
# The CMake "deploy" target runs this script in script mode (cmake -P). The flat lane, built with
# xmake, can call it directly:
#
#   cmake -DSYNTH_SOURCE_DIR=<repo> -DSYNTH_DEPLOY_DIR=<MO2>/mods/SYNTH
#         -DSYNTH_PLUGIN_FILE=<build>/SYNTH.dll [-DSYNTH_SYMBOL_FILE=<build>/SYNTH.pdb]
#         [-DSYNTH_PAPYRUS_OUTPUT_DIR=<dir with .pex>] -P cmake/Deploy.cmake

foreach(requiredVariable SYNTH_SOURCE_DIR SYNTH_DEPLOY_DIR SYNTH_PLUGIN_FILE)
	if(NOT DEFINED ${requiredVariable} OR "${${requiredVariable}}" STREQUAL "")
		message(FATAL_ERROR "Deploy.cmake needs -D${requiredVariable}=<value>. Set SYNTH_DEPLOY_DIR to the MO2 mod folder to deploy to.")
	endif()
endforeach()

# Every check runs before anything is created or copied, so a deploy that stops leaves the
# destination exactly as it was.
cmake_path(ABSOLUTE_PATH SYNTH_DEPLOY_DIR NORMALIZE OUTPUT_VARIABLE deployDir)
cmake_path(ABSOLUTE_PATH SYNTH_SOURCE_DIR NORMALIZE OUTPUT_VARIABLE sourceDir)
cmake_path(IS_PREFIX deployDir "${sourceDir}" NORMALIZE deployDirHoldsSource)
cmake_path(IS_PREFIX sourceDir "${deployDir}" NORMALIZE deployDirInSource)
if(deployDirHoldsSource OR deployDirInSource)
	message(FATAL_ERROR "Deploy: SYNTH_DEPLOY_DIR (${deployDir}) must be outside the repository. Nothing was changed.")
endif()
if(NOT EXISTS "${SYNTH_PLUGIN_FILE}")
	message(FATAL_ERROR "Deploy: ${SYNTH_PLUGIN_FILE} was not built. Nothing was changed in ${deployDir}.")
endif()
set(defaultIni "${sourceDir}/Data/F4SE/Plugins/SYNTH.ini")
if(NOT EXISTS "${defaultIni}")
	message(FATAL_ERROR "Deploy: ${defaultIni} is missing. Nothing was changed in ${deployDir}.")
endif()

set(pluginDir "${deployDir}/F4SE/Plugins")
file(MAKE_DIRECTORY "${pluginDir}")
cmake_path(GET SYNTH_PLUGIN_FILE FILENAME pluginName)
file(COPY_FILE "${SYNTH_PLUGIN_FILE}" "${pluginDir}/${pluginName}" ONLY_IF_DIFFERENT)
if(SYNTH_SYMBOL_FILE AND EXISTS "${SYNTH_SYMBOL_FILE}")
	cmake_path(GET SYNTH_SYMBOL_FILE FILENAME symbolName)
	file(COPY_FILE "${SYNTH_SYMBOL_FILE}" "${pluginDir}/${symbolName}" ONLY_IF_DIFFERENT)
else()
	message(STATUS "Deploy: no symbol file for ${pluginName}, skipped.")
endif()

# SYNTH.ini holds the defaults and is refreshed; the player's settings live in SYNTH_custom.ini,
# which a deploy never writes.
file(COPY_FILE "${defaultIni}" "${pluginDir}/SYNTH.ini" ONLY_IF_DIFFERENT)

# Papyrus: compiled scripts when the papyrus target produced them, with their sources.
set(papyrusCompiled "")
if(SYNTH_PAPYRUS_OUTPUT_DIR)
	file(GLOB papyrusCompiled "${SYNTH_PAPYRUS_OUTPUT_DIR}/*.pex")
endif()
if(papyrusCompiled)
	file(MAKE_DIRECTORY "${deployDir}/Scripts/Source/User")
	foreach(compiledScript IN LISTS papyrusCompiled)
		cmake_path(GET compiledScript FILENAME compiledName)
		cmake_path(GET compiledScript STEM scriptName)
		file(COPY_FILE "${compiledScript}" "${deployDir}/Scripts/${compiledName}" ONLY_IF_DIFFERENT)
		if(EXISTS "${sourceDir}/papyrus/Source/${scriptName}.psc")
			file(COPY_FILE "${sourceDir}/papyrus/Source/${scriptName}.psc"
				"${deployDir}/Scripts/Source/User/${scriptName}.psc" ONLY_IF_DIFFERENT)
		endif()
	endforeach()
else()
	message(STATUS "Deploy: no compiled Papyrus scripts found, none copied. Build the papyrus target first (it needs SYNTH_PAPYRUS_COMPILER and SYNTH_PAPYRUS_IMPORTS).")
endif()

message(STATUS "Deploy: ${pluginName} deployed to ${deployDir}")
