// Parse a bounded local audio pack off-thread and spend each sampled response once.
#include "features/speech/AuthoredDubs.h"
#include "protocol/json.hpp"

#include <charconv>
#include <cstring>
#include <fstream>

namespace synth::client {

void AuthoredDubs::load(const std::filesystem::path& argRoot, std::uint64_t argGeneration) noexcept {
    entries.clear();
    if (!argGeneration) return;
    try {
        const auto read = [](const std::filesystem::path& path, std::size_t limit) {
            std::ifstream file(path, std::ios::binary | std::ios::ate);
            const auto size = static_cast<std::streamoff>(file.tellg());
            if (size <= 0 || size > static_cast<std::streamoff>(limit)) throw std::runtime_error("dub size");
            std::string data(static_cast<std::size_t>(size), '\0');
            if (!file.seekg(0).read(data.data(), size)) throw std::runtime_error("dub read");
            return data;
        };
        const auto manifest = json::parse(read(argRoot / "unvoiced-v1.json", 65536), {65536, 4, 512, 64, 7});
        for (const auto& row : manifest.as_array()) {
            if (row.as_object().size() != 7) throw std::runtime_error("dub fields");
            const auto field = [&](const char* key) -> const std::string& {
                const auto* value = row.find(key);
                if (!value) throw std::runtime_error("dub field");
                return value->as_string();
            };
            const auto form = [](const std::string& hex) {
                std::uint32_t value{};
                const auto end = hex.data() + hex.size();
                const auto parsed = std::from_chars(hex.data(), end, value, 16);
                if (hex.size() != 8 || parsed.ec != std::errc{} || parsed.ptr != end ||
                    !value || value >> 24 == 0xFF) throw std::runtime_error("dub form");
                return value;
            };
            Entry entry{form(field("info")), form(field("speaker")), field("plugin"),
                field("speakerPlugin"), field("voice"), field("text"), {}};
            if (field("author") != "sole-unvoiced-response" || !entry.plugin.ends_with(".esp") ||
                entry.speakerPlugin.empty() || entry.voice.empty() || entry.text.empty() ||
                !json::detail::valid_utf8(entry.text)) throw std::runtime_error("dub declaration");
            for (const auto& previous : entries)
                if (entry.info == previous.info) throw std::runtime_error("duplicate dub");
            const auto bytes = read(argRoot / (field("info") + ".pcm"), 96000);
            if (bytes.size() % 2) throw std::runtime_error("dub PCM");
            entry.samples.resize(bytes.size() / 2);
            std::memcpy(entry.samples.data(), bytes.data(), bytes.size());
            entries.push_back(std::move(entry));
        }
        tracker.arm(argGeneration);
    } catch (...) {
        entries.clear();
    }
}

AuthoredDubs::Decision AuthoredDubs::observe(std::uint64_t argGeneration, const core::DialogueLine* argLine,
                                             bool argAbsent, std::string_view argVoice, bool argAllowed) {
    if (!enabled() || argGeneration != tracker.owner() || !argLine || !argLine->valid()) {
        if (argAbsent && argGeneration == tracker.owner()) tracker.absent(argGeneration);
        else tracker.arm(tracker.owner());
        return {};
    }
    const bool fresh = tracker.present(argGeneration, *argLine);
    if (!argAllowed) return {};
    for (const auto& entry : entries) {
        if (entry.info == argLine->topic_info_form_id && entry.plugin == argLine->topic_info_plugin &&
            entry.speaker == argLine->speaker.form_id && entry.speakerPlugin == argLine->speaker.origin_plugin &&
            entry.voice == argVoice && entry.text == argLine->text)
            return {fresh ? Change::start : Change::keep, &entry.samples};
    }
    return {};
}

}  // namespace synth::client
