// Automatic item descriptions: copies the game's own text and stats of one base item for synth.item.describe.v1.
// Game thread only; nothing but copied values leaves. Only declared base-form members are read (no instance data), and
// the description text uses TESDescription::GetDescription on flat only: VR has no verified address for it, so VR sends
// the stats without game text.
#pragma once

#include "core/item_text.hpp"

#include <F4SE/F4SE.h>
#include <RE/Fallout.h>

#include <cstdint>
#include <optional>
#include <string>
#include <string_view>

namespace synth::adapters::commonlib {

namespace item_text_detail {

[[nodiscard]] inline std::string full_name(const RE::TESForm& form) {
    return core::bound_reading_title(std::string{RE::TESFullName::GetFullName(form)});
}

template <class Form>
[[nodiscard]] inline std::string description_of([[maybe_unused]] Form& form) {
#if defined(SYNTH_WITH_F4SEVR)
    return {};
#else
    RE::BSString text;
    static_cast<RE::TESDescription*>(&form)->GetDescription(text, &form);
    const std::string_view raw = text.c_str() ? std::string_view{text.c_str()} : std::string_view{};
    // An unresolved localization placeholder is not the text the player sees.
    return raw.starts_with("<ID=") ? std::string{} : core::bound_item_text(raw);
#endif
}

}  // namespace item_text_detail

// The item text of one loaded base form, or empty when it is gone, runtime-created or not an item type SYNTH describes.
[[nodiscard]] inline std::optional<core::ItemTextSnapshot> read_item_text(std::uint32_t form_id) {
    if (form_id == 0 || (form_id >> 24) == 0xFFU) return std::nullopt;
    auto* form = RE::TESForm::GetFormByID(form_id);
    if (!form) return std::nullopt;
    core::ItemTextSnapshot item;
    item.name = item_text_detail::full_name(*form);
    switch (form->GetFormType()) {
        case RE::ENUM_FORM_ID::kWEAP: {
            auto* weapon = RE::TESForm::GetFormByID<RE::TESObjectWEAP>(form_id);
            if (!weapon) return std::nullopt;
            item.form_type = "weapon";
            if (weapon->weaponData.attackDamage > 0) item.damage = weapon->weaponData.attackDamage;
            if (const auto* ammo = weapon->weaponData.ammo) item.ammo = item_text_detail::full_name(*ammo);
            item.game_text = item_text_detail::description_of(*weapon);
            break;
        }
        case RE::ENUM_FORM_ID::kARMO: {
            auto* armor = RE::TESForm::GetFormByID<RE::TESObjectARMO>(form_id);
            if (!armor) return std::nullopt;
            item.form_type = "armor";
            if (armor->armorData.rating > 0) item.armor_rating = armor->armorData.rating;
            item.game_text = item_text_detail::description_of(*armor);
            break;
        }
        case RE::ENUM_FORM_ID::kALCH: {
            auto* aid = RE::TESForm::GetFormByID<RE::AlchemyItem>(form_id);
            if (!aid) return std::nullopt;
            item.form_type = "aid";
            // Same bounds the inventory capture applies to this list before walking it (commonlib_capture.hpp).
            const bool effects_readable = aid->listOfEffects.size() <= 128 &&
                                          (aid->listOfEffects.empty() || aid->listOfEffects.data() != nullptr);
            for (const auto* effect : aid->listOfEffects) {
                if (!effects_readable) break;
                if (item.effects.size() == core::item_effect_limit) break;
                if (!effect || !effect->effectSetting) continue;
                core::ItemTextEffect entry{item_text_detail::full_name(*effect->effectSetting),
                                           core::bound_item_stat(effect->data.magnitude, 1'000'000.0), std::nullopt};
                if (effect->data.duration > 0 && effect->data.duration <= 1'000'000)
                    entry.duration = static_cast<std::uint32_t>(effect->data.duration);
                if (!entry.name.empty()) item.effects.push_back(std::move(entry));
            }
            item.game_text = item_text_detail::description_of(*aid);
            break;
        }
        case RE::ENUM_FORM_ID::kBOOK: {
            auto* book = RE::TESForm::GetFormByID<RE::TESObjectBOOK>(form_id);
            if (!book) return std::nullopt;
            item.form_type = "book";
            item.game_text = item_text_detail::description_of(*book);
            break;
        }
        case RE::ENUM_FORM_ID::kMISC: item.form_type = "misc"; break;
        case RE::ENUM_FORM_ID::kAMMO: item.form_type = "ammo"; break;
        case RE::ENUM_FORM_ID::kKEYM: item.form_type = "key"; break;
        case RE::ENUM_FORM_ID::kINGR: item.form_type = "ingredient"; break;
        case RE::ENUM_FORM_ID::kNOTE: item.form_type = "note"; break;
        default: return std::nullopt;
    }
    if (item.name.empty()) return std::nullopt;
    return item;
}

}  // namespace synth::adapters::commonlib
