// The documented default SYNTH.ini, built into synth_core (both SYNTH.dll and SYNTHVR.dll) from
// Data/F4SE/Plugins/SYNTH.ini. Release archives ship no SYNTH.ini, so reinstalling or updating in a
// mod manager never replaces the player's settings. SYNTH writes the file on first start instead,
// and adds settings introduced by later versions without changing any existing value.

#pragma once

#include <cstddef>
#include <filesystem>
#include <string>
#include <string_view>
#include <vector>

namespace synth::config {

enum class DefaultIniStatus : unsigned char {
    unchanged,
    created,
    updated,
    skipped_check_failed,
    skipped_read_failed,
    write_failed,
};

struct DefaultIniResult {
    DefaultIniStatus status{DefaultIniStatus::unchanged};
    std::size_t bytes{};
    std::vector<std::string> added;
    std::string detail;
};

// Creates SYNTH.ini when it is missing and adds missing settings to an existing one.
class DefaultIni {
public:
    // The repository's Data/F4SE/Plugins/SYNTH.ini, with LF line ends.
    [[nodiscard]] static std::string_view text() noexcept;

    // Writes the default file at argPath when nothing is there (CRLF line ends for Windows editors).
    // For an existing file, adds every setting of the default file it lacks, with its comment, at the
    // end of its section; values already present are never changed. Nothing is written when the path
    // cannot be inspected or read (for example, a directory or an unreadable file).
    static DefaultIniResult ensure(const std::filesystem::path& argPath);

    // argText with each key of argDefaults that it lacks added, with the comment lines above that
    // key, at the end of the key's section (a whole missing section goes at the end). Names compare
    // without case. Every added "Section.Key" is appended to argAdded. Existing lines are kept byte
    // for byte; added lines use argText's line ends (CRLF for an empty text).
    [[nodiscard]] static std::string addMissingKeys(
        std::string_view argText,
        std::string_view argDefaults,
        std::vector<std::string>& argAdded);
};

}  // namespace synth::config
