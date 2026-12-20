#pragma once

#if !defined(SYNTH_WITH_F4SE) || defined(SYNTH_WITH_F4SEVR)
#error "Native HUD subtitles require the independently verified flat ABI"
#endif

#include "fallout/commonlib_capture.hpp"
#include "fallout/flat/flat_vanilla_dialogue.hpp"
#include "presentation/dialogue_presentation.hpp"

namespace synth::adapters {

// Feed Fallout's own HUDSubtitleText value sink, not the notification or dialogue menu.
// 1.11.240 constructor RVA A2FE08 binds the sink at +258; update RVA A301F0
// consumes its optional value/eventReceived under the +280 spin lock. No hooks,
// engine priority-array edits, actor pointers, or arbitrary event callbacks are needed.
class FlatDialogueSubtitles final {
public:
    // Report acceptance for this frame only. Previous ownership cannot establish current HUD access.
    bool present(const presentation::DialogueCaptions::Caption& caption) {
        if (!caption && !owned_) return false;
        static const bool supported = REX::FModule::GetExecutingModule().GetFileVersion().pack() ==
                                      REL::Version{1, 11, 240, 0}.pack();
        if (!supported) return false;
        auto* ui = RE::UI::GetSingleton();
        if (!ui) return false;
        commonlib::TryReadLock menus{RE::UI::GetMenuMapRWLock()};
        if (!menus.owns_lock()) return false;
        const auto entry = ui->menuMap.find(RE::BSFixedString{RE::HUDMenu::MENU_NAME});
        if (entry == ui->menuMap.end() || !entry->second.menu) return false;
        auto* hud = static_cast<RE::HUDMenu*>(entry->second.menu.get());
        if (*reinterpret_cast<const std::uintptr_t*>(hud) != RE::HUDMenu::VTABLE[0].address() ||
            hud->hudObjects.size() > 128) return false;
        for (const auto& component : hud->hudObjects) {
            auto* object = component.get();
            if (!object || *reinterpret_cast<const std::uintptr_t*>(object) !=
                               RE::VTABLE::HUDSubtitleText[0].address()) continue;
            using Sink = RE::BSTValueEventSink<RE::HUDSubtitleDisplayEvent>;
            static_assert(sizeof(Sink) == 0x30);
            auto* sink = reinterpret_cast<Sink*>(reinterpret_cast<std::byte*>(object) + 0x258);
            if (*reinterpret_cast<const std::uintptr_t*>(sink) !=
                RE::VTABLE::BSTValueEventSink_HUDSubtitleDisplayEvent_[0].address()) return false;
            commonlib::TrySpinLock data{sink->dataLock};
            if (!data.owns_lock()) return false;
            auto& current = sink->eventDataStruct.optionalValue;
            const auto ours = current && owned_ &&
                current->speakerName == owned_->speaker.c_str() && current->subtitleText == owned_->text.c_str();
            // A native line or another mod has priority. Never clear someone else's text.
            if (current && !ours) { owned_.reset(); return false; }
            // Fallout can replace our caption with identical strings, even without playing audio.
            // Yield to its display source before accepting, replacing or clearing that value.
            if ((ours || caption) && FlatVanillaDialogue::supported()) {
                auto* manager = RE::SubtitleManager::GetSingleton();
                if (!manager) return false;
                auto& source = manager->subtitleDisplayData;
                commonlib::TrySpinLock display{source.dataLock};
                if (!display.owns_lock()) return false;
                const auto& native = source.optionalValue;
                const bool matches = ours && native && current->speakerName == native->speakerName &&
                                     current->subtitleText == native->subtitleText;
                if (matches && !source_matched_at_write_) {
                    owned_.reset();
                    return false;
                }
                // A stale source already present when we wrote the HUD is not a new takeover.
                // Once it diverges, a subsequent match belongs to the game.
                if (!matches) source_matched_at_write_ = false;
                if (caption && (!ours || owned_ != caption)) {
                    source_matched_at_write_ = native && native->speakerName == caption->speaker.c_str() &&
                                               native->subtitleText == caption->text.c_str();
                }
            }
            if (caption) {
                if (!ours || owned_ != caption) {
                    current = RE::HUDSubtitleDisplayData{
                        RE::BSFixedStringCS{caption->speaker.c_str()}, RE::BSFixedStringCS{caption->text.c_str()}};
                    sink->eventDataStruct.eventReceived = true;
                    REX::INFO("SYNTH subtitle: {}: {}", caption->speaker, caption->text);
                }
                owned_ = caption;
            } else {
                if (ours) {
                    current.reset();
                    sink->eventDataStruct.eventReceived = true;
                }
                owned_.reset();
            }
            return caption && owned_ == caption && current && current->speakerName == caption->speaker.c_str() &&
                current->subtitleText == caption->text.c_str();
        }
        return false;
    }

private:
    presentation::DialogueCaptions::Caption owned_;
    bool source_matched_at_write_{};
};

}  // namespace synth::adapters
