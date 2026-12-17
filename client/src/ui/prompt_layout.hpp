#pragma once

// Included only by the two flat prompts after the framework consumer API.
#include <algorithm>

namespace synth::ui::detail {

// Keep the framework title, close button and auto-fit lifecycle. End even when Begin returns false.
inline bool begin_prompt_window(const char* title, bool* open, const ImGuiMCP::ImGuiViewport& viewport, float scale) {
    const auto width = std::min(520.0f * scale, std::max(1.0f, viewport.WorkSize.x - 48.0f));
    const bool compact = viewport.WorkSize.y < 280.0f;
    const float padding = (compact ? 6.0f : 16.0f) * scale;
    ImGuiMCP::SetNextWindowPos(
        ImGuiMCP::ImVec2{viewport.WorkPos.x + viewport.WorkSize.x * 0.5f, viewport.WorkPos.y + viewport.WorkSize.y * 0.5f},
        ImGuiMCP::ImGuiCond_Always, ImGuiMCP::ImVec2{0.5f, 0.5f});
    ImGuiMCP::SetNextWindowSize(ImGuiMCP::ImVec2{width, 0.0f}, ImGuiMCP::ImGuiCond_Always);
    ImGuiMCP::PushStyleVar(ImGuiMCP::ImGuiStyleVar_WindowPadding, ImGuiMCP::ImVec2{padding, padding});
    ImGuiMCP::PushStyleVar(ImGuiMCP::ImGuiStyleVar_FramePadding,
                           ImGuiMCP::ImVec2{padding, (compact ? 4.0f : 17.0f) * scale});
    const bool visible = ImGuiMCP::Begin(title, open,
        ImGuiMCP::ImGuiWindowFlags_NoSavedSettings | ImGuiMCP::ImGuiWindowFlags_NoMove |
        ImGuiMCP::ImGuiWindowFlags_NoResize | ImGuiMCP::ImGuiWindowFlags_NoCollapse |
        ImGuiMCP::ImGuiWindowFlags_AlwaysAutoResize);
    ImGuiMCP::PopStyleVar(2);
    return visible;
}

struct PromptFooter {
    ImGuiMCP::ImVec2 button;
    bool stacked;
};

// Reserve the footer before sizing the scrollable message. Never carry scroll across offers.
inline PromptFooter draw_prompt_body(const char* body, bool opening, unsigned& slot, float height, float scale) {
    ImGuiMCP::SetWindowFontScale(1.25f * scale);
    const bool compact = height < 280.0f;
    const float spacing = (compact ? 4.0f : 12.0f) * scale;
    const float bottom = (compact ? 6.0f : 16.0f) * scale;
    const float gap = 10.0f * scale;
    const float stack_gap = ImGuiMCP::GetStyle()->ItemSpacing.y;
    ImGuiMCP::PushStyleVar(ImGuiMCP::ImGuiStyleVar_ItemSpacing, ImGuiMCP::ImVec2{gap, spacing});
    ImGuiMCP::ImVec2 area{}, label{}, message{};
    ImGuiMCP::GetContentRegionAvail(&area);
    ImGuiMCP::CalcTextSize(&label, "Cancel", nullptr, false, -1.0f);
    const float minimum = label.x + 16.0f * scale;
    const bool stacked = area.x < 2.0f * minimum + gap;
    const float width = stacked ? area.x : std::min(std::max(104.0f * scale, minimum), (area.x - gap) * 0.5f);
    const float row = std::max(36.0f * scale, label.y + 10.0f * scale);
    const float footer = stacked ? 2.0f * row + stack_gap : row;
    const float margin = compact ? 16.0f : 48.0f;
    const float available = height - margin - ImGuiMCP::GetCursorPosY() - bottom - footer - 2.0f * spacing - 2.0f;
    ImGuiMCP::CalcTextSize(&message, body, nullptr, false, std::max(1.0f, area.x));
    const float desired = std::max(36.0f * scale, message.y + 2.0f);
    const float body_height = std::max(label.y + 2.0f, std::min(desired, available));
    // Rotate on displayed offers, even if tokens skip. This retires a held scrollbar
    // without leaving a separate cached child window for every offer.
    constexpr const char* messages[] = {"MessageA", "MessageB", "MessageC"};
    if (opening) {
        slot = (slot + 1) % 3;
        ImGuiMCP::SetNextWindowScroll(ImGuiMCP::ImVec2{0.0f, 0.0f});
    }
    if (ImGuiMCP::BeginChild(messages[slot], ImGuiMCP::ImVec2{0.0f, body_height})) {
        ImGuiMCP::PushTextWrapPos(0.0f);
        ImGuiMCP::TextUnformatted(body);
        ImGuiMCP::PopTextWrapPos();
    }
    ImGuiMCP::EndChild();
    ImGuiMCP::Separator();
    if (!stacked)
        ImGuiMCP::SetCursorPosX(ImGuiMCP::GetCursorPosX() + area.x - 2.0f * width - gap);
    ImGuiMCP::PopStyleVar();
    return {ImGuiMCP::ImVec2{std::max(1.0f, width), row}, stacked};
}

}  // namespace synth::ui::detail
