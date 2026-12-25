#pragma once

#include <algorithm>
#include <array>
#include <cctype>
#include <chrono>
#include <cmath>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <unordered_map>
#include <vector>

namespace synth::core {

// Pure, engine-free Power Armor telemetry normalizer and playthrough-scoped TTL cache
// (context.power_armor_detail.v1). Shared by Flat, VR, codec validation, and unit tests.
struct PowerArmorDetailLimits final {
    static constexpr std::uint32_t armor_type_power_keyword_id = 0x0004D8A1U;  // Fallout4.esm ArmorTypePower
    static constexpr std::uint32_t fusion_core_form_id = 0x00075FE4U;          // Fallout4.esm AmmoFusionCore
    static constexpr std::uint32_t frame_armor_form_id = 0x0003E577U;          // Fallout4.esm Armor_Power_Frame
    static constexpr std::uint32_t frame_armor_alt_form_id = 0x001909D1U;      // Fallout4.esm Armor_Power_Frame_NoFusionCore
    static constexpr std::uint32_t max_fusion_cores = 9999U;
    static constexpr std::size_t max_label_bytes = 64U;
    static constexpr std::uint8_t max_pieces = 6U;
    static constexpr float damaged_health_threshold = 0.5F;
};

inline constexpr std::array<std::string_view, 6> power_armor_slot_order{
    "helmet", "torso", "left_arm", "right_arm", "left_leg", "right_leg"};

struct RawPowerArmorPiece final {
    std::uint32_t form_id{};
    std::uint32_t biped_slots{};
    std::string display_name;
    std::string editor_id;
    // std::nullopt means no ExtraHealth record was present (full durability 1.0 in Fallout 4).
    std::optional<float> health;
    std::vector<std::string> mod_labels;
};

struct PowerArmorDetailSnapshot final {
    std::string playthrough_id;
    std::string observation{"complete"};
    std::optional<std::string> suit_model;
    std::optional<std::string> paint;
    std::optional<std::uint8_t> fusion_core_percent;
    std::optional<std::uint16_t> fusion_cores_carried;
    std::uint8_t equipped_pieces{};
    std::vector<std::string> broken_pieces;
    std::vector<std::string> damaged_pieces;

    bool operator==(const PowerArmorDetailSnapshot&) const = default;
};

[[nodiscard]] inline std::string ascii_lower_copy(std::string_view value) {
    std::string out;
    out.reserve(value.size());
    for (unsigned char ch : value) {
        out.push_back(static_cast<char>((ch >= 'A' && ch <= 'Z') ? (ch + 32) : ch));
    }
    return out;
}

[[nodiscard]] inline bool ascii_contains_icase(std::string_view haystack, std::string_view needle) {
    if (needle.empty() || haystack.size() < needle.size()) return false;
    const auto hay = ascii_lower_copy(haystack);
    const auto ned = ascii_lower_copy(needle);
    return hay.find(ned) != std::string::npos;
}

[[nodiscard]] inline std::string sanitize_power_armor_label(
    std::string_view raw, std::size_t limit = PowerArmorDetailLimits::max_label_bytes) {
    std::string out;
    out.reserve(std::min(raw.size(), limit));
    for (unsigned char ch : raw) {
        if (ch < 0x20 || ch == 0x7F) continue;
        out.push_back(static_cast<char>(ch));
    }
    while (!out.empty() && out.front() == ' ') out.erase(out.begin());
    while (!out.empty() && out.back() == ' ') out.pop_back();
    if (out.size() > limit) {
        out.resize(limit);
        while (!out.empty() && (static_cast<unsigned char>(out.back()) & 0xC0U) == 0x80U) out.pop_back();
        if (!out.empty() && (static_cast<unsigned char>(out.back()) & 0x80U) != 0U) out.pop_back();
        while (!out.empty() && out.back() == ' ') out.pop_back();
    }
    return out;
}

[[nodiscard]] inline bool is_valid_power_armor_slot(std::string_view slot) noexcept {
    return std::ranges::find(power_armor_slot_order, slot) != power_armor_slot_order.end();
}

[[nodiscard]] inline bool is_power_armor_frame_piece(std::uint32_t form_id,
                                                     std::string_view display_name,
                                                     std::string_view editor_id) {
    if (form_id == PowerArmorDetailLimits::frame_armor_form_id ||
        form_id == PowerArmorDetailLimits::frame_armor_alt_form_id) {
        return true;
    }
    if (ascii_contains_icase(display_name, "power armor frame")) return true;
    if (ascii_contains_icase(editor_id, "armor_power_frame")) return true;
    return false;
}

// Classify a Power Armor armor plate into one of the 6 canonical slots using BIPED_OBJECT bits first,
// then display name / editor ID fallback for custom/modded Power Armor pieces.
[[nodiscard]] inline std::optional<std::string> classify_power_armor_slot(
    std::uint32_t biped_slots, std::string_view display_name, std::string_view editor_id) {
    // Fallout 4 BIPED_OBJECT bit indices:
    // 11 = kAboveTorso, 12 = kAboveLeftArm, 13 = kAboveRightArm, 14 = kAboveLeftLeg, 15 = kAboveRightLeg
    // Head slots: 0 (kHairTop), 1 (kHairLong), 2 (kFaceGenHead), 16 (kHeadband), 17 (kEyes), 18 (kBeard), 19 (kMouth)
    constexpr std::uint32_t torso_mask = (1U << 11) | (1U << 6);
    constexpr std::uint32_t left_arm_mask = (1U << 12) | (1U << 7);
    constexpr std::uint32_t right_arm_mask = (1U << 13) | (1U << 8);
    constexpr std::uint32_t left_leg_mask = (1U << 14) | (1U << 9);
    constexpr std::uint32_t right_leg_mask = (1U << 15) | (1U << 10);
    constexpr std::uint32_t helmet_mask =
        (1U << 0) | (1U << 1) | (1U << 2) | (1U << 16) | (1U << 17) | (1U << 18) | (1U << 19);

    if ((biped_slots & torso_mask) != 0U) return std::string{"torso"};
    if ((biped_slots & left_arm_mask) != 0U) return std::string{"left_arm"};
    if ((biped_slots & right_arm_mask) != 0U) return std::string{"right_arm"};
    if ((biped_slots & left_leg_mask) != 0U) return std::string{"left_leg"};
    if ((biped_slots & right_leg_mask) != 0U) return std::string{"right_leg"};
    if ((biped_slots & helmet_mask) != 0U) return std::string{"helmet"};

    const auto check = [&](std::string_view text) -> std::optional<std::string> {
        if (ascii_contains_icase(text, "helm")) return std::string{"helmet"};
        if (ascii_contains_icase(text, "torso") || ascii_contains_icase(text, "chest")) return std::string{"torso"};
        if (ascii_contains_icase(text, "left arm") || ascii_contains_icase(text, "armleft") ||
            ascii_contains_icase(text, "larm")) {
            return std::string{"left_arm"};
        }
        if (ascii_contains_icase(text, "right arm") || ascii_contains_icase(text, "armright") ||
            ascii_contains_icase(text, "rarm")) {
            return std::string{"right_arm"};
        }
        if (ascii_contains_icase(text, "left leg") || ascii_contains_icase(text, "legleft") ||
            ascii_contains_icase(text, "lleg")) {
            return std::string{"left_leg"};
        }
        if (ascii_contains_icase(text, "right leg") || ascii_contains_icase(text, "legright") ||
            ascii_contains_icase(text, "rleg")) {
            return std::string{"right_leg"};
        }
        return std::nullopt;
    };

    if (auto by_name = check(display_name)) return by_name;
    return check(editor_id);
}

// Classify a single Power Armor piece into its suit model (vanilla, DLC, Creation Club, or mod fallback).
[[nodiscard]] inline std::string classify_power_armor_model(std::string_view display_name,
                                                            std::string_view editor_id) {
    struct ModelPattern final {
        std::string_view needle;
        std::string_view label;
    };
    static constexpr std::array<ModelPattern, 13> known_models{{
        {"t-45", "T-45"},
        {"t45", "T-45"},
        {"t-51", "T-51"},
        {"t51", "T-51"},
        {"t-60", "T-60"},
        {"t60", "T-60"},
        {"x-01", "X-01"},
        {"x01", "X-01"},
        {"x-02", "X-02"},
        {"x02", "X-02"},
        {"hellfire", "Hellfire"},
        {"overboss", "Overboss"},
        {"raider", "Raider"},
    }};
    for (const auto& entry : known_models) {
        if (ascii_contains_icase(display_name, entry.needle) || ascii_contains_icase(editor_id, entry.needle)) {
            return std::string{entry.label};
        }
    }

    // Fallback for custom/mod Power Armor: strip common slot/tier suffixes from the display name.
    auto cleaned = sanitize_power_armor_label(display_name);
    if (cleaned.empty()) return {};
    static constexpr std::array<std::string_view, 11> suffixes{
        " Helmet", " Helm", " Torso", " Chest", " Left Arm", " Right Arm",
        " Left Leg", " Right Leg", " Power Armor", " Mk.VI", " Mk.V"};
    const auto lower = ascii_lower_copy(cleaned);
    std::size_t cut = cleaned.size();
    for (const auto suffix : suffixes) {
        const auto pos = lower.find(ascii_lower_copy(suffix));
        if (pos != std::string::npos && pos > 0 && pos < cut) cut = pos;
    }
    cleaned = sanitize_power_armor_label(std::string_view{cleaned}.substr(0, cut));
    return cleaned;
}

// Detect notable paint schemes from attached OMOD names/editor IDs and piece display names.
// Returns std::nullopt when unpainted/standard.
[[nodiscard]] inline std::optional<std::string> detect_power_armor_paint(
    const std::vector<RawPowerArmorPiece>& pieces) {
    struct PaintPattern final {
        std::string_view needle;
        std::string_view label;
    };
    // Ordered with more specific labels first (e.g. Quantum before Nuka-Cola).
    static constexpr std::array<PaintPattern, 26> patterns{{
        {"quantum", "Quantum"},
        {"nuka-cola", "Nuka-Cola"},
        {"nuka cola", "Nuka-Cola"},
        {"nukacola", "Nuka-Cola"},
        {"brotherhood", "Brotherhood of Steel"},
        {"bos_", "Brotherhood of Steel"},
        {"paladin", "Brotherhood of Steel"},
        {"sentinel", "Brotherhood of Steel"},
        {"elder", "Brotherhood of Steel"},
        {"knight", "Brotherhood of Steel"},
        {"minutemen", "Minutemen"},
        {"minuteman", "Minutemen"},
        {"railroad", "Railroad"},
        {"institute", "Institute"},
        {"atom cat", "Atom Cats"},
        {"atomcat", "Atom Cats"},
        {"vault-tec", "Vault-Tec"},
        {"vault tec", "Vault-Tec"},
        {"vaulttec", "Vault-Tec"},
        {"vim!", "Vim!"},
        {"vim_", "Vim!"},
        {"hot rod", "Hot Rod"},
        {"hotrod", "Hot Rod"},
        {"military", "Military"},
        {"winterized", "Winterized"},
        {"abraxo", "Abraxo"},
    }};

    std::unordered_map<std::string, std::size_t> counts;
    const auto match_text = [&](std::string_view text) -> std::optional<std::string_view> {
        for (const auto& pattern : patterns) {
            if (ascii_contains_icase(text, pattern.needle)) return pattern.label;
        }
        return std::nullopt;
    };

    for (const auto& piece : pieces) {
        std::optional<std::string_view> detected;
        for (const auto& mod : piece.mod_labels) {
            if (auto found = match_text(mod)) {
                detected = found;
                break;
            }
        }
        if (!detected) detected = match_text(piece.display_name);
        if (detected) ++counts[std::string{*detected}];
    }

    if (counts.empty()) return std::nullopt;
    std::string best;
    std::size_t best_count{};
    for (const auto& [label, count] : counts) {
        if (count > best_count || (count == best_count && label < best)) {
            best = label;
            best_count = count;
        }
    }
    return best.empty() ? std::nullopt : std::optional{sanitize_power_armor_label(best)};
}

[[nodiscard]] inline PowerArmorDetailSnapshot build_power_armor_detail(
    std::string playthrough_id,
    const std::vector<RawPowerArmorPiece>& raw_pieces,
    std::optional<double> raw_fusion_core_percent,
    std::optional<std::uint32_t> raw_fusion_cores_carried,
    bool source_partial) {
    PowerArmorDetailSnapshot result;
    result.playthrough_id = std::move(playthrough_id);

    struct SlotState final {
        bool occupied{};
        bool broken{};
        bool damaged{};
        std::string model;
    };
    std::array<SlotState, 6> slots{};
    std::vector<RawPowerArmorPiece> accepted_pieces;
    accepted_pieces.reserve(6);
    bool partial = source_partial;

    for (const auto& piece : raw_pieces) {
        if (is_power_armor_frame_piece(piece.form_id, piece.display_name, piece.editor_id)) continue;
        const auto slot_name = classify_power_armor_slot(piece.biped_slots, piece.display_name, piece.editor_id);
        if (!slot_name) {
            partial = true;
            continue;
        }
        const auto it = std::ranges::find(power_armor_slot_order, *slot_name);
        if (it == power_armor_slot_order.end()) continue;
        const auto idx = static_cast<std::size_t>(std::distance(power_armor_slot_order.begin(), it));
        if (slots[idx].occupied) continue;

        slots[idx].occupied = true;
        slots[idx].model = classify_power_armor_model(piece.display_name, piece.editor_id);
        if (piece.health.has_value()) {
            const float h = *piece.health;
            if (!std::isfinite(h)) {
                partial = true;
            } else if (h <= 0.0F) {
                slots[idx].broken = true;
            } else if (h < PowerArmorDetailLimits::damaged_health_threshold) {
                slots[idx].damaged = true;
            }
        }
        accepted_pieces.push_back(piece);
    }

    std::unordered_map<std::string, std::size_t> model_counts;
    for (std::size_t i = 0; i < slots.size(); ++i) {
        if (!slots[i].occupied) continue;
        if (slots[i].broken) {
            result.broken_pieces.emplace_back(power_armor_slot_order[i]);
        } else {
            ++result.equipped_pieces;
            if (slots[i].damaged) result.damaged_pieces.emplace_back(power_armor_slot_order[i]);
        }
        if (!slots[i].model.empty()) ++model_counts[slots[i].model];
    }

    if (accepted_pieces.empty()) {
        result.suit_model = "Power Armor Frame";
    } else if (model_counts.size() == 1) {
        result.suit_model = sanitize_power_armor_label(model_counts.begin()->first);
    } else if (model_counts.size() > 1) {
        std::string primary;
        std::size_t primary_count{};
        for (const auto& [model, count] : model_counts) {
            if (count > primary_count || (count == primary_count && model < primary)) {
                primary = model;
                primary_count = count;
            }
        }
        result.suit_model = sanitize_power_armor_label(primary + " (mixed)");
    }

    result.paint = detect_power_armor_paint(accepted_pieces);

    if (raw_fusion_core_percent.has_value() && std::isfinite(*raw_fusion_core_percent)) {
        const auto clamped = std::clamp(*raw_fusion_core_percent, 0.0, 100.0);
        result.fusion_core_percent = static_cast<std::uint8_t>(std::llround(clamped));
    } else {
        partial = true;
    }

    if (raw_fusion_cores_carried.has_value()) {
        const auto clamped = std::min<std::uint32_t>(*raw_fusion_cores_carried, PowerArmorDetailLimits::max_fusion_cores);
        result.fusion_cores_carried = static_cast<std::uint16_t>(clamped);
    } else {
        partial = true;
    }

    result.observation = partial ? "partial" : "complete";
    return result;
}

// Thread-safe, playthrough + lifetime scoped Power Armor detail cache with TTL throttle and explicit clear().
template <class Clock = std::chrono::steady_clock>
class PowerArmorDetailCache final {
public:
    static constexpr auto default_ttl = std::chrono::seconds{3};

    void store(PowerArmorDetailSnapshot snapshot, std::uint64_t lifetime, typename Clock::time_point now) {
        std::scoped_lock lock{mutex_};
        cached_ = std::move(snapshot);
        lifetime_ = lifetime;
        captured_at_ = now;
    }

    [[nodiscard]] bool is_fresh(std::string_view playthrough_id, std::uint64_t lifetime,
                                typename Clock::time_point now,
                                std::chrono::seconds ttl = default_ttl) const {
        std::scoped_lock lock{mutex_};
        return cached_.has_value() && cached_->playthrough_id == playthrough_id &&
               lifetime_ == lifetime && now >= captured_at_ && (now - captured_at_) < ttl;
    }

    [[nodiscard]] std::optional<PowerArmorDetailSnapshot> get_for_playthrough(
        std::string_view playthrough_id, std::uint64_t lifetime) const {
        std::scoped_lock lock{mutex_};
        if (!cached_ || cached_->playthrough_id != playthrough_id || lifetime_ != lifetime) return std::nullopt;
        return cached_;
    }

    void clear() {
        std::scoped_lock lock{mutex_};
        cached_.reset();
        lifetime_ = 0;
        captured_at_ = {};
    }

private:
    mutable std::mutex mutex_;
    std::optional<PowerArmorDetailSnapshot> cached_;
    std::uint64_t lifetime_{};
    typename Clock::time_point captured_at_{};
};

}  // namespace synth::core
