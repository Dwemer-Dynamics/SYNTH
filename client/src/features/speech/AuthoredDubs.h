#pragma once

#include "core/event_witness.hpp"

#include <algorithm>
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
    // Whether an author's own recording exists for this line; Voice Silent Game Lines leaves those alone.
    [[nodiscard]] bool covers(const core::DialogueLine& argLine) const {
        return std::ranges::any_of(entries, [&](const Entry& entry) {
            return entry.info == argLine.topic_info_form_id && entry.plugin == argLine.topic_info_plugin &&
                entry.speaker == argLine.speaker.form_id && entry.speakerPlugin == argLine.speaker.origin_plugin;
        });
    }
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
