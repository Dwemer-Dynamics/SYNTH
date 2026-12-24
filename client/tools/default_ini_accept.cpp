// Offline acceptance checks for the built-in default SYNTH.ini: first-start creation, preserving
// existing values without overwriting them, adding newly introduced keys, refusing unreadable paths,
// and verifying SYNTH_custom.ini (plus VR MCM) override precedence. Links only synth_core.

#include "core/DefaultIni.h"
#include "core/config.hpp"
#include "features/settings/McmSettings.h"

#include <filesystem>
#include <fstream>
#include <iostream>
#include <iterator>
#include <string>
#include <vector>

namespace {

int failures = 0;

void expect(bool argPassed, const char* argName) {
    if (!argPassed) {
        std::cerr << "FAIL " << argName << '\n';
        ++failures;
    }
}

std::string readFile(const std::filesystem::path& argPath) {
    std::ifstream in(argPath, std::ios::binary);
    return {std::istreambuf_iterator<char>(in), std::istreambuf_iterator<char>()};
}

void writeFile(const std::filesystem::path& argPath, const std::string& argText) {
    std::filesystem::create_directories(argPath.parent_path());
    std::ofstream(argPath, std::ios::binary | std::ios::trunc) << argText;
}

constexpr auto SAMPLE_DEFAULTS =
    "; SYNTH settings.\n"
    "[Server]\n"
    "; Server address.\n"
    "BaseUrl=http://127.0.0.1:8087/synth/\n"
    "; Remote example.\n"
    ";AllowRemote=true\n"
    "\n"
    "[AutoActivate]\n"
    "; 0 = Auto, 1 = Manual (default), 2 = Off.\n"
    "ChildrenMode=1\n"
    "Enabled=true\n"
    "\n"
    "[NewSection]\n"
    "; A later setting.\n"
    "Thing=1\n";

}  // namespace

int main() {
    using synth::config::ChildActivationMode;
    using synth::config::DefaultIni;
    using synth::config::DefaultIniStatus;

    std::vector<std::string> added;

    // 1. Existing values in any case are kept byte-for-byte; missing keys and sections are added.
    const std::string player =
        "[Server]\r\nBaseUrl=https://synth.lan:8087/synth/\r\n\r\n[autoactivate]\r\n childrenmode = 2\r\n";
    expect(
        DefaultIni::addMissingKeys(player, SAMPLE_DEFAULTS, added) ==
            "[Server]\r\nBaseUrl=https://synth.lan:8087/synth/\r\n\r\n[autoactivate]\r\n childrenmode = 2\r\n"
            "Enabled=true\r\n\r\n[NewSection]\r\n; A later setting.\r\nThing=1\r\n",
        "missing keys added with CRLF, existing values kept");
    expect(added == std::vector<std::string>{"AutoActivate.Enabled", "NewSection.Thing"},
           "added keys reported");

    // 2. A commented-out key counts as missing and is inserted before the section's trailing blank line.
    added.clear();
    const std::string lf = "[AutoActivate]\n;ChildrenMode=0\nEnabled=false\n\n[NewSection]\nThing=2\n";
    expect(
        DefaultIni::addMissingKeys(lf, SAMPLE_DEFAULTS, added) ==
            "[AutoActivate]\n;ChildrenMode=0\nEnabled=false\n; 0 = Auto, 1 = Manual (default), 2 = Off.\n"
            "ChildrenMode=1\n\n[NewSection]\nThing=2\n\n[Server]\n; Server address.\n"
            "BaseUrl=http://127.0.0.1:8087/synth/\n; Remote example.\n;AllowRemote=true\n",
        "commented key treated as missing, new section copied whole, LF kept");
    expect(added == std::vector<std::string>{"Server.BaseUrl", "AutoActivate.ChildrenMode"},
           "added keys in default file order");

    // 3. The embedded default SYNTH.ini is complete, unchanged by addMissingKeys, and carries key defaults.
    added.clear();
    const auto full = std::string(DefaultIni::text());
    expect(!full.empty(), "embedded SYNTH.ini text is non-empty");
    expect(full.find('\r') == std::string::npos, "embedded SYNTH.ini text uses LF");
    expect(DefaultIni::addMissingKeys(full, full, added) == full && added.empty(),
           "complete default SYNTH.ini unchanged");
    expect(full.find("\nChildrenMode=1\n") != std::string::npos, "default has ChildrenMode=1 (Manual)");
    expect(full.find("\nPlaybackDropoffInteriorPercent=70\n") != std::string::npos,
           "default has PlaybackDropoffInteriorPercent=70");
    expect(full.find("\nPlaybackDropoffExteriorPercent=70\n") != std::string::npos,
           "default has PlaybackDropoffExteriorPercent=70");
    expect(full.find("\nExpressionHoldSeconds=5\n") != std::string::npos,
           "default has ExpressionHoldSeconds=5");

    // 4. An older SYNTH.ini missing one setting receives only that setting.
    added.clear();
    auto older = full;
    const auto dropoff = older.find("\nPlaybackDropoffInteriorPercent=");
    expect(dropoff != std::string::npos, "default has PlaybackDropoffInteriorPercent");
    older.erase(dropoff + 1, older.find('\n', dropoff + 1) - dropoff);
    const auto updated = DefaultIni::addMissingKeys(older, full, added);
    expect(added == std::vector<std::string>{"Audio.PlaybackDropoffInteriorPercent"},
           "only the missing dropoff setting added");
    expect(updated.size() == full.size(), "only the missing line added");

    // 5. Filesystem checks: first-start creation, no overwrite of existing values, custom override precedence,
    //    VR MCM middle-layer precedence, and unreadable-path safety.
    const auto folder = std::filesystem::temp_directory_path() / "synth_default_ini_accept";
    std::filesystem::remove_all(folder);
    const auto pluginsDir = folder / "Data/F4SE/Plugins";
    const auto iniPath = pluginsDir / "SYNTH.ini";
    const auto customPath = pluginsDir / "SYNTH_custom.ini";
    const auto mcmPath = folder / "Data/MCM/Settings/SYNTH.ini";

    // (a) Missing SYNTH.ini is created with CRLF and parses with all expected defaults.
    const auto createResult = DefaultIni::ensure(iniPath);
    expect(createResult.status == DefaultIniStatus::created, "missing SYNTH.ini created");
    expect(std::filesystem::is_regular_file(iniPath), "SYNTH.ini exists after first start");
    const auto created = readFile(iniPath);
    expect(created.find("\r\n[Server]\r\n") != std::string::npos && created.find("\n\n") == std::string::npos,
           "created SYNTH.ini uses CRLF");
    std::string expectedCrlf;
    for (const auto character : full) {
        expectedCrlf += character == '\n' ? std::string("\r\n") : std::string(1, character);
    }
    expect(created == expectedCrlf, "created SYNTH.ini matches embedded default");
    const auto parsedDefaults = synth::config::load(iniPath);
    expect(parsedDefaults.server.base_url == "http://127.0.0.1:8087/synth/", "default BaseUrl parsed");
    expect(parsedDefaults.activation.children_mode == ChildActivationMode::manual, "default ChildrenMode is Manual (1)");
    expect(parsedDefaults.audio.interior_dropoff_percent == 70, "default interior dropoff is 70");
    expect(parsedDefaults.audio.exterior_dropoff_percent == 70, "default exterior dropoff is 70");

    // (b) Second start on a complete file changes nothing.
    const auto secondResult = DefaultIni::ensure(iniPath);
    expect(secondResult.status == DefaultIniStatus::unchanged, "complete file unchanged on second start");
    expect(readFile(iniPath) == created, "complete file bytes untouched");

    // (c) Existing SYNTH.ini with custom edits is NOT overwritten; only missing keys are added.
    writeFile(iniPath, "[Server]\r\nBaseUrl=http://127.0.0.1:8085/synth/\r\n[AutoActivate]\r\nChildrenMode=2\r\n");
    const auto mergeResult = DefaultIni::ensure(iniPath);
    expect(mergeResult.status == DefaultIniStatus::updated, "partial existing SYNTH.ini updated with missing keys");
    const auto merged = readFile(iniPath);
    expect(merged.starts_with("[Server]\r\nBaseUrl=http://127.0.0.1:8085/synth/\r\n"),
           "existing BaseUrl preserved byte-for-byte");
    expect(merged.find("\nBaseUrl=http://127.0.0.1:8087") == std::string::npos,
           "default BaseUrl not duplicated");
    expect(merged.find("\r\nChildrenMode=2\r\n") != std::string::npos,
           "existing ChildrenMode preserved");
    expect(merged.find("\r\nPlaybackDropoffInteriorPercent=70\r\n") != std::string::npos,
           "missing interior dropoff added");
    expect(merged.find("\r\nPlaybackDropoffExteriorPercent=70\r\n") != std::string::npos,
           "missing exterior dropoff added");
    const auto parsedMerged = synth::config::load(iniPath);
    expect(parsedMerged.server.base_url == "http://127.0.0.1:8085/synth/", "preserved BaseUrl loads");
    expect(parsedMerged.activation.children_mode == ChildActivationMode::off, "preserved ChildrenMode loads");
    expect(DefaultIni::ensure(iniPath).status == DefaultIniStatus::unchanged,
           "subsequent start after merge changes nothing");
    expect(readFile(iniPath) == merged, "subsequent start bytes identical");

    // (d) SYNTH_custom.ini overrides SYNTH.ini cleanly.
    std::filesystem::remove(iniPath);
    expect(DefaultIni::ensure(iniPath).status == DefaultIniStatus::created, "fresh SYNTH.ini recreated");
    writeFile(customPath,
              "[Server]\r\nBaseUrl=http://127.0.0.1:8085/synth/\r\n"
              "[AutoActivate]\r\nChildrenMode=0\r\n"
              "[Audio]\r\nPlaybackDropoffInteriorPercent=90\r\nPlaybackDropoffExteriorPercent=55\r\n");
    const auto overridden = synth::config::load(iniPath, customPath);
    expect(overridden.server.base_url == "http://127.0.0.1:8085/synth/", "SYNTH_custom.ini overrides BaseUrl");
    expect(overridden.activation.children_mode == ChildActivationMode::automatic,
           "SYNTH_custom.ini overrides ChildrenMode");
    expect(overridden.audio.interior_dropoff_percent == 90,
           "SYNTH_custom.ini overrides interior dropoff");
    expect(overridden.audio.exterior_dropoff_percent == 55,
           "SYNTH_custom.ini overrides exterior dropoff");

    // (e) VR precedence: SYNTH.ini < Data/MCM/Settings/SYNTH.ini < SYNTH_custom.ini.
    writeFile(mcmPath, "[VRHaptics]\nbEnabled=0\niStrength=80\n");
    writeFile(customPath, "[VRHaptics]\nStrength=35\n");
    const auto vrLoaded = synth::config::mcm::load(iniPath, mcmPath, customPath);
    expect(!vrLoaded.vr_haptics.enabled, "MCM VR overrides SYNTH.ini");
    expect(vrLoaded.vr_haptics.strength == 35, "SYNTH_custom.ini overrides MCM VR");

    // (f) Unreadable path (directory) is never overwritten.
    const auto unreadable = folder / "dir_as_ini.ini";
    std::filesystem::create_directories(unreadable);
    const auto skipped = DefaultIni::ensure(unreadable);
    expect(skipped.status == DefaultIniStatus::skipped_read_failed, "unreadable path skipped");
    expect(std::filesystem::is_directory(unreadable), "unreadable directory left alone");

    std::filesystem::remove_all(folder);

    if (failures != 0) {
        return 1;
    }
    std::cout << "default ini acceptance checks passed\n";
    return 0;
}
