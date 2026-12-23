#pragma once

#if !defined(SYNTH_WITH_F4SE) || defined(SYNTH_WITH_F4SEVR)
#error "Silent game line detection requires the independently audited flat 1.11.240 ABI"
#endif

#include "fallout/flat/flat_speech_exclusion.hpp"

#include <RE/B/BSInputEventUser.h>
#include <RE/B/ButtonEvent.h>
#include <RE/D/DialogueItem.h>
#include <RE/D/DialogueResponse.h>
#include <RE/T/TESTopic.h>
#include <RE/T/TESTopicInfo.h>

#include <algorithm>
#include <array>
#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <cstring>
#include <optional>
#include <string>
#include <string_view>

namespace synth::adapters {

// Voice Silent Game Lines: tells a game line without a voice file from a voiced one, and holds new dialogue menu presses
// while SYNTH speaks for such a line. Flat 1.11.240 only; every function is byte-checked before its first call and a
// mismatch leaves the feature off. Fallout builds the voice path itself (shared responses, speaker overrides and race
// voices included); this only looks whether that file exists, loose or in an archive. Game thread only.
class FlatSilentLines final {
public:
    using Clock = std::chrono::steady_clock;

    // Whether the line on screen has no voice; empty while that is not certain yet. `shown` is the subtitle with control
    // characters already turned into spaces. Files are looked up once per line.
    [[nodiscard]] static std::optional<bool> silent(RE::Actor& actor, RE::TESTopicInfo& info, std::string_view shown, Clock::time_point now) {
        if (!supported()) return false;
        const auto speaker = actor.GetFormID(), form = info.GetFormID();
        if (speaker != speaker_ || form != info_ || shown != text_) {
            speaker_ = speaker;
            info_ = form;
            text_.assign(shown);
            since_ = now;
            missing_ = voice_file_missing(actor, info, shown);
        }
        const bool heard = FlatSpeechExclusion::native_dialogue_playing(actor);
        if (!missing_) {
            // A line that is heard and whose file was found proves that the lookup works in this install.
            if (heard) proven_ = true;
            return false;
        }
        // With a proven lookup the sound is the end of this NPC's previous line; otherwise it is this one.
        if (heard) return proven_ ? std::nullopt : std::optional{false};
        if (proven_) return true;
        return now - since_ >= std::chrono::milliseconds{200} && FlatSpeechExclusion::permits_dub(actor) &&
            FlatRechatExclusion::permits_dub(actor) ? std::optional{true} : std::nullopt;
    }

    // Hold Next Choice: while renewed every pump, a new press never reaches the dialogue menu. Releases and keys already
    // held still do. A pump that stops renewing it lets go by itself.
    static void hold_choice(bool hold, Clock::time_point now) {
        hold_until_.store(hold && install_hold() ? (now + std::chrono::milliseconds{500}).time_since_epoch().count() : 0,
                          std::memory_order_release);
    }

private:
    using ButtonHandler = void (*)(RE::BSInputEventUser*, const RE::ButtonEvent*);
    using Bytes = std::array<unsigned char, 32>;

    static constexpr std::uintptr_t item_construct_rva = 0xBAD960, item_destroy_rva = 0xBADBC0;
    static constexpr std::uintptr_t stream_open_rva = 0x16B9C40, stream_close_rva = 0x16B9F30;
    static constexpr std::uintptr_t button_rva = 0x1043720;

    [[nodiscard]] static std::uintptr_t base() { return REX::FModule::GetExecutingModule().GetBaseAddress(); }
    [[nodiscard]] static bool same(std::uintptr_t rva, const Bytes& expected) {
        return std::memcmp(reinterpret_cast<const void*>(base() + rva), expected.data(), expected.size()) == 0;
    }

    [[nodiscard]] static bool supported() {
        if (attempted_) return verified_;
        attempted_ = true;
        if (REX::FModule::GetExecutingModule().GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack()) return false;
        constexpr Bytes item_construct{
            0x48,0x89,0x5C,0x24,0x20,0x55,0x57,0x41,0x55,0x41,0x56,0x41,0x57,0x48,0x83,0xEC,
            0x40,0x49,0x8B,0xE9,0x49,0x8B,0xF8,0x4C,0x8B,0xF2,0x48,0x8B,0xD9,0xE8,0x4E,0xC2};
        constexpr Bytes item_destroy{
            0x48,0x89,0x74,0x24,0x20,0x41,0x56,0x48,0x83,0xEC,0x20,0x8B,0x41,0x10,0x48,0x8B,
            0xF1,0x48,0x8B,0x11,0x48,0x89,0x5C,0x24,0x30,0x33,0xDB,0x85,0xC0,0x48,0x89,0x6C};
        constexpr Bytes stream_open{
            0x48,0x89,0x5C,0x24,0x08,0x48,0x89,0x6C,0x24,0x10,0x48,0x89,0x74,0x24,0x18,0x57,
            0x41,0x56,0x41,0x57,0x48,0x83,0xEC,0x20,0x49,0x8B,0xD9,0x41,0x0F,0xB6,0xF8,0x48};
        constexpr Bytes stream_close{
            0x40,0x53,0x48,0x83,0xEC,0x20,0x48,0x8B,0x51,0x18,0x48,0x8D,0x05,0x0F,0xA5,0xFC,
            0x00,0x48,0x89,0x01,0x48,0x8B,0xD9,0x48,0x85,0xD2,0x0F,0x84,0x97,0x00,0x00,0x00};
        if (!same(item_construct_rva, item_construct) || !same(item_destroy_rva, item_destroy) ||
            !same(stream_open_rva, stream_open) || !same(stream_close_rva, stream_close) ||
            !FlatSpeechExclusion::dialogue_check_available()) {
            REX::WARN("SYNTH silent game lines unavailable: dialogue response ABI differs from the audited 1.11.240 build");
            return false;
        }
        verified_ = true;
        return true;
    }

    // True only when Fallout names a voice file for the shown response and that file exists in no format it plays. A
    // response with a sound of its own, no path or no certain match counts as voiced.
    [[nodiscard]] static bool voice_file_missing(RE::Actor& actor, RE::TESTopicInfo& info, std::string_view shown) {
        static_assert(offsetof(RE::DialogueItem, responses) == 0 && offsetof(RE::DialogueResponse, voice) == 0x18 &&
                      offsetof(RE::DialogueResponse, voiceSound) == 0x30 && offsetof(RE::TESTopic, ownerQuest) == 0x40);
        auto* topic = info.parentTopic;
        if (!topic || topic->GetFormType() != RE::ENUM_FORM_ID::kDIAL || !topic->ownerQuest) return false;
        using Construct = void* (*)(void*, RE::TESQuest*, RE::TESTopic*, RE::TESTopicInfo*, RE::TESObjectREFR*);
        using Destroy = void (*)(void*);
        alignas(16) std::array<std::byte, sizeof(RE::DialogueItem)> storage{};
        reinterpret_cast<Construct>(base() + item_construct_rva)(storage.data(), topic->ownerQuest, topic, &info, &actor);
        const auto& responses = reinterpret_cast<const RE::DialogueItem*>(storage.data())->responses;
        const RE::DialogueResponse* match{};
        for (const auto* response : responses) {
            if (!response || !response->text.c_str()) continue;
            const std::string_view text{response->text.c_str()};
            if (std::equal(text.begin(), text.end(), shown.begin(), shown.end(),
                    [](unsigned char a, unsigned char b) { return (a < 0x20 ? ' ' : a) == b; })) {
                match = response;
                break;
            }
        }
        // Names filled in at runtime make a subtitle differ from its response; a single response needs no match.
        if (!match && responses.size() == 1) match = responses[0];
        std::string path;
        if (match && !match->voiceSound && match->voice.c_str()) path = match->voice.c_str();
        reinterpret_cast<Destroy>(base() + item_destroy_rva)(storage.data());

        if (path.size() > 5 && _strnicmp(path.c_str(), "Data", 4) == 0 && (path[4] == '\\' || path[4] == '/')) path.erase(0, 5);
        const auto dot = path.rfind('.');
        if (path.size() > 512 || dot == std::string::npos) return false;
        path.resize(dot);
        return std::ranges::none_of(std::array{".fuz", ".xwm", ".wav"},
                                    [&path](const char* extension) { return exists(path + extension); });
    }

    // Opens and closes the file through Fallout's own resource loader, which knows loose files and archives.
    [[nodiscard]] static bool exists(const std::string& file) {
        using Open = void* (*)(void*, const char*, bool, void*, bool);
        using Close = void (*)(void*);
        alignas(16) std::array<std::byte, 0x40> stream{};
        reinterpret_cast<Open>(base() + stream_open_rva)(stream.data(), file.c_str(), false, nullptr, false);
        void* opened{};
        std::memcpy(&opened, stream.data() + 0x10, sizeof(opened));
        reinterpret_cast<Close>(base() + stream_close_rva)(stream.data());
        return opened != nullptr;
    }

    // Installed on the first hold only. A handler another mod already replaced is left alone.
    [[nodiscard]] static bool install_hold() {
        if (hold_attempted_) return original_button_ != nullptr;
        hold_attempted_ = true;
        constexpr Bytes button{
            0x48,0x89,0x5C,0x24,0x10,0x57,0x48,0x83,0xEC,0x20,0x48,0x8B,0xDA,0x48,0x8B,0xF9,
            0xE8,0xCB,0x65,0xAD,0x00,0x83,0x7B,0x24,0x02,0x0F,0x84,0x31,0x01,0x00,0x00,0x0F};
        if (!supported()) return false;
        REL::Relocation<std::uintptr_t> table{RE::VTABLE::DialogueMenu[1]};
        const auto entry = reinterpret_cast<const std::uintptr_t*>(table.address())[8];
        if (entry != base() + button_rva || !same(button_rva, button)) {
            REX::WARN("SYNTH Hold Next Choice unavailable: the dialogue menu's button handler differs from Fallout 4 1.11.240");
            return false;
        }
        original_button_ = reinterpret_cast<ButtonHandler>(entry);
        table.write_vfunc(8, on_button);
        return true;
    }

    static void on_button(RE::BSInputEventUser* menu, const RE::ButtonEvent* event) {
        if (event && event->QJustPressed() &&
            Clock::now().time_since_epoch().count() < hold_until_.load(std::memory_order_acquire)) return;
        original_button_(menu, event);
    }

    static inline std::atomic<Clock::rep> hold_until_{};
    static inline ButtonHandler original_button_{};
    static inline std::string text_;
    static inline std::uint32_t speaker_{}, info_{};
    static inline Clock::time_point since_{};
    static inline bool missing_{}, proven_{};
    static inline bool attempted_{}, verified_{}, hold_attempted_{};
};

} // namespace synth::adapters
