// Draw the SYNTH wrist panel with GDI+ and Windows system fonts. No bundled fonts or art.
#pragma once

#include <Windows.h>
#include <objidl.h>

#include <algorithm>
#include <string>
#include <vector>

// GDI+ headers use unqualified min/max, which NOMINMAX removes.
namespace Gdiplus {
using std::max;
using std::min;
}  // namespace Gdiplus
#include <gdiplus.h>

namespace synth::adapters {

// Fixed-size transparent texture. Drawing stays on the game thread.
struct WristFace {
    static constexpr int WIDTH = 512;
    static constexpr int HEIGHT = 352;
    std::string state;
    std::string listener;
    int level = 0;  // Microphone meter bars, 0-24.
    bool online = false;
    std::wstring caption = L"S P E A K I N G   T O";
    bool operator==(const WristFace&) const = default;

    // Straight RGBA pixels for the compositor, or empty on failure. Never retains a device context.
    [[nodiscard]] std::vector<unsigned char> draw() const {
        using namespace Gdiplus;
        using Color = Gdiplus::Color;
        Bitmap bitmap(WIDTH, HEIGHT, PixelFormat32bppARGB);
        {
            Graphics canvas(&bitmap);
            canvas.SetSmoothingMode(SmoothingModeAntiAlias);
            canvas.SetTextRenderingHint(TextRenderingHintAntiAliasGridFit);
            canvas.Clear(Color(0, 0, 0, 0));
            const Color green(26, 255, 128), pale(196, 255, 214), amber(255, 182, 66), frame(18, 140, 74);
            const Point rim[] = {{4, 40}, {40, 4}, {472, 4}, {508, 40}, {508, 312}, {472, 348}, {40, 348}, {4, 312}};
            LinearGradientBrush glass(Point(0, 0), Point(0, HEIGHT), Color(246, 8, 30, 18), Color(250, 3, 14, 8));
            canvas.FillPolygon(&glass, rim, 8);
            Pen outer(Color(10, 70, 38), 8), edge(frame, 2);
            canvas.DrawPolygon(&outer, rim, 8);
            canvas.DrawPolygon(&edge, rim, 8);
            SolidBrush active(online ? green : amber), dim(Color(28, 70, 46));
            canvas.DrawLine(&edge, 46, 48, 168, 48);
            canvas.DrawLine(&edge, 344, 48, 466, 48);
            canvas.DrawLine(&edge, 44, 274, 468, 274);
            const auto label = [&](const std::wstring& value, int y, float size, Color color) {
                Font font(L"Segoe UI", size, FontStyleRegular, UnitPixel);
                SolidBrush ink(color);
                StringFormat format;
                format.SetAlignment(StringAlignmentCenter);
                format.SetFormatFlags(StringFormatFlagsNoWrap);
                format.SetTrimming(StringTrimmingEllipsisCharacter);
                canvas.DrawString(value.c_str(), -1, &font, RectF(25, float(y), 462, size * 1.6f), &format, &ink);
            };
            const auto wide = [](const std::string& value) {
                wchar_t buffer[256]{};
                MultiByteToWideChar(CP_UTF8, 0, value.data(), int((std::min)(value.size(), size_t(255))), buffer, 255);
                return std::wstring(buffer);
            };
            label(L"S Y N T H", 28, 32, green);
            label(wide(state), 70, 42, online ? green : amber);
            label(caption, 133, 18, frame);
            label(wide(listener), 157, 43, pale);
            for (int i = 0; i < 24; ++i) {
                const int h = 10 + (i % 4) * 5;
                canvas.FillRectangle(i < level ? &active : &dim, 78 + 15 * i, 240 - h / 2, 11, h);
            }
            canvas.FillEllipse(&active, 151, 303, 12, 12);
            label(online ? L"    Server online" : L"    Disconnected", 289, 27, pale);
        }
        std::vector<unsigned char> pixels(WIDTH * HEIGHT * 4);
        BitmapData data{};
        const Rect area(0, 0, WIDTH, HEIGHT);
        if (bitmap.LockBits(&area, ImageLockModeRead, PixelFormat32bppARGB, &data) != Ok) return {};
        for (int y = 0; y < HEIGHT; ++y) {
            const auto* row = static_cast<const unsigned char*>(data.Scan0) + y * data.Stride;
            auto* dest = pixels.data() + y * WIDTH * 4;
            for (int i = 0; i < WIDTH * 4; i += 4) {
                dest[i] = row[i + 2];
                dest[i + 1] = row[i + 1];
                dest[i + 2] = row[i];
                dest[i + 3] = row[i + 3];
            }
        }
        bitmap.UnlockBits(&data);
        return pixels;
    }
};

}  // namespace synth::adapters
