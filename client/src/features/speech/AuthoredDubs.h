#pragma once

#include "core/event_witness.hpp"

#include <filesystem>

namespace synth::client {

// A trusted author declares one unique, intentionally unvoiced response per INFO.
// No asset search, elapsed-time heuristic or provider fallback.
class AuthoredDubs final {
public:
    using Samples = std::vector<std::int16_t>;

    // Session coordinator only. One bad or duplicate row disables the whole pack.
    void load(const std::filesystem::path& argRoot, std::uint64_t argGeneration) noexcept;

    [[nodiscard]] bool enabled() const noexcept { return !entries.empty(); }
    enum class Change { stop, keep, start };
    struct Decision { Change change{Change::stop}; const Samples* samples{}; };

    // Consume even denied starts. Loss of evidence stops playback and requires a new transition.
    [[nodiscard]] Decision observe(std::uint64_t argGeneration, const core::DialogueLine* argLine,
                                   bool argAbsent, std::string_view argVoice, bool argAllowed);

private:
    struct Entry {
        std::uint32_t info, speaker;
        std::string plugin, speakerPlugin, voice, text;
        Samples samples;
    };
    std::vector<Entry> entries;
    core::DialogueResidencyTracker tracker;
};

}  // namespace synth::client
