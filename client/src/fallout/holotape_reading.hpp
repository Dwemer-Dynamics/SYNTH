#pragma once

#include <RE/Fallout.h>

#include <algorithm>
#include <cstddef>
#include <cstdint>
#include <string>
#include <string_view>
#include <vector>

namespace synth::adapters {

// Holotapes for reading events, shared by the flat and VR lanes. Everything here reads forms the game already loaded;
// nothing plays, pauses or replays audio, and nothing reads from disk.
namespace holotape_reading {

// Collected text stops growing past this; core::bound_reading_text then cuts it to the wire limit and flags the cut.
inline constexpr std::size_t transcript_bytes = 16000;
inline constexpr std::size_t scene_actions_limit = 256;
inline constexpr std::size_t responses_limit = 16;

// Appends one game string as its own line. An unresolved localization placeholder is not text anyone heard or saw.
inline void append_line(std::string& out, std::string_view part) {
    if (part.empty() || part.starts_with("<ID=") || out.size() >= transcript_bytes) return;
    if (!out.empty()) out += '\n';
    out.append(part.substr(0, transcript_bytes - out.size()));
}

// The words a holotape carries in its forms, or empty. A terminal holotape gives its screen text. A scene holotape gives
// the subtitles of its dialogue actions in phase order, only from topics with exactly one response record, so a line
// that depends on conditions (which variant played) is left out rather than guessed. Sound-only voice tapes and
// program tapes (the Pip-Boy games) have no text and give nothing.
[[nodiscard]] inline std::string transcript(RE::BGSNote& note) {
    std::string out;
    if (note.type == RE::BGSNote::NOTE_TYPE::kTerminal) {
        const auto* terminal = note.GetNoteTerminal();
        if (!terminal) return out;
        append_line(out, std::string_view{terminal->headerTextOverride});
        append_line(out, std::string_view{terminal->welcomeText});
        for (const auto& body : terminal->bodyTextItems) append_line(out, std::string_view{body.itemText});
        return out;
    }
    if (note.type != RE::BGSNote::NOTE_TYPE::kScene) return out;
    auto* scene = note.GetNoteScene();
    if (!scene) return out;
    struct Line { std::uint16_t phase; RE::TESTopic* topic; };
    std::vector<Line> lines;
    for (auto* action : scene->actions) {
        if (lines.size() >= scene_actions_limit) break;
        // Dialogue actions only (type 0 in both CommonLibF4 and CommonLibF4VR); packages, timers and the rest say nothing.
        if (!action || static_cast<std::uint32_t>(action->GetActionType()) != 0u) continue;
        auto* topic = static_cast<RE::BGSSceneActionDialogue*>(action)->topic;
        if (topic) lines.push_back({action->startPhase, topic});
    }
    std::ranges::stable_sort(lines, {}, &Line::phase);
    for (const auto& line : lines) {
        const auto* topic = line.topic;
        if (topic->numTopicInfos != 1 || !topic->topicInfos || !topic->topicInfos[0]) continue;
        std::size_t count = 0;
        for (auto* response = topic->topicInfos[0]->responses.head; response && count < responses_limit;
             response = response->pNext, ++count)
            append_line(out, std::string_view{response->responseText});
        if (out.size() >= transcript_bytes) break;
    }
    return out;
}

// Game pump only. Notices the holotape the player starts: the player's current holotape changing, and on flat also the
// Pip-Boy's holotape load. One start reports once even when both signals see it. While a terminal is open the terminal
// reading owns the tape. A paused tape resumed, or one already current when a save loads, is not a new start.
class PlayWatch final {
public:
    void reset() noexcept { primed_ = false; playing_ = nullptr; loading_ = nullptr; started_ = nullptr; }

    [[nodiscard]] RE::BGSNote* poll(bool terminal_open) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        RE::BGSNote* playing = player ? player->currHolotape : nullptr;
        RE::BGSNote* loading = nullptr;
#if !defined(SYNTH_WITH_F4SEVR)
        // Flat only: the VR Pip-Boy singleton has no checked VR Address Library ID here.
        if (auto* pipboy = RE::PipboyManager::GetSingleton()) loading = pipboy->holotapeToLoad;
#endif
        RE::BGSNote* started = nullptr;
        if (primed_ && !terminal_open) {
            if (loading && loading != loading_) started = loading;
            else if (playing && playing != playing_ && playing != started_) started = playing;
        }
        if (started) started_ = started;
        else if (!playing && playing_) started_ = nullptr;  // The tape stopped: the same one played again is a new start.
        primed_ = true;
        playing_ = playing;
        loading_ = loading;
        if (!started || started->GetFormType() != RE::ENUM_FORM_ID::kNOTE) return nullptr;
        return started;
    }

private:
    bool primed_{};
    RE::BGSNote* playing_{};
    RE::BGSNote* loading_{};
    RE::BGSNote* started_{};
};

}  // namespace holotape_reading

}  // namespace synth::adapters
