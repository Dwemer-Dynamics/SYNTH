// Fallout 4 terrain tile decoder (BC1/BC2/BC3/BC4/BC5/RGBA8/BGRA8), NW hill-shader, and Windows WIC JPEG encoder.
#include "features/bgl/TerrainTileBuilder.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <cstdio>
#include <cstring>

#if defined(_WIN32)
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <windows.h>
#include <objbase.h>
#include <ocidl.h>
#include <wincodec.h>
#if defined(_MSC_VER)
#pragma comment(lib, "windowscodecs.lib")
#pragma comment(lib, "ole32.lib")
#pragma comment(lib, "oleaut32.lib")
#endif
#endif

namespace synth::features::bgl {

namespace {

// Hill-shading constants: NW light in tangent/object normal space (x east, y north, z up),
// mixed into albedo with a fixed mid-grey contrast pivot so neighbouring tiles remain seamless.
constexpr float kLightX = -0.55f;
constexpr float kLightY = 0.55f;
constexpr float kLightZ = 0.62f;
constexpr float kShadeFloor = 70.0f / 255.0f;
constexpr float kShadeRange = 185.0f / 255.0f;
constexpr float kShadeMix = 0.55f;
constexpr float kContrast = 1.15f;
constexpr float kPivot = 128.0f;

std::uint64_t fnv1a(std::uint64_t hash, std::span<const std::uint8_t> bytes) noexcept {
    for (const auto b : bytes) {
        hash ^= b;
        hash *= 0x100000001b3ULL;
    }
    return hash;
}

std::uint8_t clamp_u8(float value) noexcept {
    const long rounded = std::lround(value);
    return static_cast<std::uint8_t>(std::clamp(rounded, 0L, 255L));
}

void unpack_rgb565(std::uint16_t c, std::uint8_t& r, std::uint8_t& g, std::uint8_t& b) noexcept {
    const std::uint32_t r5 = (c >> 11) & 0x1FU;
    const std::uint32_t g6 = (c >> 5) & 0x3FU;
    const std::uint32_t b5 = c & 0x1FU;
    r = static_cast<std::uint8_t>((r5 << 3) | (r5 >> 2));
    g = static_cast<std::uint8_t>((g6 << 2) | (g6 >> 4));
    b = static_cast<std::uint8_t>((b5 << 3) | (b5 >> 2));
}

void decode_bc1_color_block(const std::uint8_t* block, std::uint8_t out_rgba[16][4], bool allow_transparent) noexcept {
    const std::uint16_t c0 = static_cast<std::uint16_t>(block[0] | (static_cast<std::uint16_t>(block[1]) << 8));
    const std::uint16_t c1 = static_cast<std::uint16_t>(block[2] | (static_cast<std::uint16_t>(block[3]) << 8));
    std::uint8_t pal[4][4]{};
    unpack_rgb565(c0, pal[0][0], pal[0][1], pal[0][2]);
    pal[0][3] = 255;
    unpack_rgb565(c1, pal[1][0], pal[1][1], pal[1][2]);
    pal[1][3] = 255;

    if (!allow_transparent || c0 > c1) {
        for (int ch = 0; ch < 3; ++ch) {
            pal[2][ch] = static_cast<std::uint8_t>((2U * pal[0][ch] + pal[1][ch] + 1U) / 3U);
            pal[3][ch] = static_cast<std::uint8_t>((pal[0][ch] + 2U * pal[1][ch] + 1U) / 3U);
        }
        pal[2][3] = 255;
        pal[3][3] = 255;
    } else {
        for (int ch = 0; ch < 3; ++ch) {
            pal[2][ch] = static_cast<std::uint8_t>((pal[0][ch] + pal[1][ch]) / 2U);
            pal[3][ch] = 0;
        }
        pal[2][3] = 255;
        pal[3][3] = 0;
    }

    const std::uint32_t bits = static_cast<std::uint32_t>(block[4])
        | (static_cast<std::uint32_t>(block[5]) << 8)
        | (static_cast<std::uint32_t>(block[6]) << 16)
        | (static_cast<std::uint32_t>(block[7]) << 24);
    for (int i = 0; i < 16; ++i) {
        const std::uint32_t idx = (bits >> (i * 2)) & 0x3U;
        out_rgba[i][0] = pal[idx][0];
        out_rgba[i][1] = pal[idx][1];
        out_rgba[i][2] = pal[idx][2];
        out_rgba[i][3] = pal[idx][3];
    }
}

void decode_bc4_channel_block(const std::uint8_t* block, std::uint8_t out_vals[16]) noexcept {
    const std::uint8_t a0 = block[0];
    const std::uint8_t a1 = block[1];
    std::uint8_t lut[8]{};
    lut[0] = a0;
    lut[1] = a1;
    if (a0 > a1) {
        for (int i = 1; i <= 6; ++i) {
            lut[i + 1] = static_cast<std::uint8_t>(((7 - i) * a0 + i * a1 + 3) / 7);
        }
    } else {
        for (int i = 1; i <= 4; ++i) {
            lut[i + 1] = static_cast<std::uint8_t>(((5 - i) * a0 + i * a1 + 2) / 5);
        }
        lut[6] = 0;
        lut[7] = 255;
    }
    std::uint64_t bits = 0;
    for (int i = 0; i < 6; ++i) {
        bits |= static_cast<std::uint64_t>(block[2 + i]) << (8 * i);
    }
    for (int i = 0; i < 16; ++i) {
        out_vals[i] = lut[(bits >> (i * 3)) & 0x7U];
    }
}

void downscale_half(std::uint32_t& width, std::uint32_t& height, std::vector<std::uint8_t>& rgba) {
    const std::uint32_t nw = std::max<std::uint32_t>(1U, width / 2U);
    const std::uint32_t nh = std::max<std::uint32_t>(1U, height / 2U);
    std::vector<std::uint8_t> next(static_cast<std::size_t>(nw) * nh * 4U);
    for (std::uint32_t y = 0; y < nh; ++y) {
        const std::uint32_t sy0 = std::min(y * 2U, height - 1U);
        const std::uint32_t sy1 = std::min(sy0 + 1U, height - 1U);
        for (std::uint32_t x = 0; x < nw; ++x) {
            const std::uint32_t sx0 = std::min(x * 2U, width - 1U);
            const std::uint32_t sx1 = std::min(sx0 + 1U, width - 1U);
            const auto* p00 = rgba.data() + (static_cast<std::size_t>(sy0) * width + sx0) * 4U;
            const auto* p10 = rgba.data() + (static_cast<std::size_t>(sy0) * width + sx1) * 4U;
            const auto* p01 = rgba.data() + (static_cast<std::size_t>(sy1) * width + sx0) * 4U;
            const auto* p11 = rgba.data() + (static_cast<std::size_t>(sy1) * width + sx1) * 4U;
            auto* dst = next.data() + (static_cast<std::size_t>(y) * nw + x) * 4U;
            for (int c = 0; c < 4; ++c) {
                dst[c] = static_cast<std::uint8_t>((p00[c] + p10[c] + p01[c] + p11[c] + 2U) / 4U);
            }
        }
    }
    width = nw;
    height = nh;
    rgba = std::move(next);
}

#if defined(_WIN32)
template <typename T>
class ComPtr final {
public:
    ComPtr() = default;
    ~ComPtr() { reset(); }
    ComPtr(const ComPtr&) = delete;
    ComPtr& operator=(const ComPtr&) = delete;
    void reset() noexcept {
        if (ptr_) {
            ptr_->Release();
            ptr_ = nullptr;
        }
    }
    T** put() noexcept {
        reset();
        return &ptr_;
    }
    T* get() const noexcept { return ptr_; }
    T* operator->() const noexcept { return ptr_; }
    explicit operator bool() const noexcept { return ptr_ != nullptr; }

private:
    T* ptr_{};
};
#endif

}  // namespace

std::uint64_t tile_signature(const TextureMip0& colour, const std::optional<TextureMip0>& normal) noexcept {
    std::uint64_t hash = 0xcbf29ce484222325ULL;
    const std::array<std::uint8_t, 7> meta{
        static_cast<std::uint8_t>(kTileBuilderVersion & 0xFFU),
        static_cast<std::uint8_t>((kTileBuilderVersion >> 8) & 0xFFU),
        static_cast<std::uint8_t>(colour.width & 0xFFU),
        static_cast<std::uint8_t>((colour.width >> 8) & 0xFFU),
        static_cast<std::uint8_t>(colour.height & 0xFFU),
        static_cast<std::uint8_t>((colour.height >> 8) & 0xFFU),
        colour.dxgi_format,
    };
    hash = fnv1a(hash, meta);
    hash = fnv1a(hash, colour.data);
    const std::array<std::uint8_t, 2> sep{0xFFU, static_cast<std::uint8_t>(normal.has_value() ? 1U : 0U)};
    hash = fnv1a(hash, sep);
    if (normal.has_value()) {
        const std::array<std::uint8_t, 5> nmeta{
            static_cast<std::uint8_t>(normal->width & 0xFFU),
            static_cast<std::uint8_t>((normal->width >> 8) & 0xFFU),
            static_cast<std::uint8_t>(normal->height & 0xFFU),
            static_cast<std::uint8_t>((normal->height >> 8) & 0xFFU),
            normal->dxgi_format,
        };
        hash = fnv1a(hash, nmeta);
        hash = fnv1a(hash, normal->data);
    }
    return hash;
}

std::string format_tile_signature(std::uint64_t sig) {
    char buf[17]{};
    std::snprintf(buf, sizeof(buf), "%016llx", static_cast<unsigned long long>(sig));
    return std::string{buf, 16};
}

std::string format_tile_filename(int level, int x, int y, std::uint64_t sig) {
    return std::to_string(level) + "." + std::to_string(x) + "." + std::to_string(y) + "."
        + format_tile_signature(sig) + ".jpg";
}

bool decode_mip0_rgba(const TextureMip0& tex, std::vector<std::uint8_t>& rgba_out, std::string& error) {
    if (tex.width == 0 || tex.height == 0 || tex.width > 4096 || tex.height > 4096) {
        error = "invalid_dimensions";
        return false;
    }
    const std::size_t w = tex.width;
    const std::size_t h = tex.height;
    const std::size_t bx = (w + 3U) / 4U;
    const std::size_t by = (h + 3U) / 4U;
    rgba_out.assign(w * h * 4U, 255);

    switch (tex.dxgi_format) {
        case 71:  // DXGI_FORMAT_BC1_UNORM
        case 72:  // DXGI_FORMAT_BC1_UNORM_SRGB
        {
            const std::size_t need = bx * by * 8U;
            if (tex.data.size() < need) {
                error = "truncated_bc1";
                return false;
            }
            for (std::size_t block_y = 0; block_y < by; ++block_y) {
                for (std::size_t block_x = 0; block_x < bx; ++block_x) {
                    std::uint8_t block_px[16][4]{};
                    decode_bc1_color_block(tex.data.data() + (block_y * bx + block_x) * 8U, block_px, true);
                    for (std::size_t py = 0; py < 4; ++py) {
                        const std::size_t y = block_y * 4U + py;
                        if (y >= h) continue;
                        for (std::size_t px = 0; px < 4; ++px) {
                            const std::size_t x = block_x * 4U + px;
                            if (x >= w) continue;
                            auto* dst = rgba_out.data() + (y * w + x) * 4U;
                            std::memcpy(dst, block_px[py * 4U + px], 4U);
                        }
                    }
                }
            }
            return true;
        }
        case 74:  // DXGI_FORMAT_BC2_UNORM
        case 75:  // DXGI_FORMAT_BC2_UNORM_SRGB
        {
            const std::size_t need = bx * by * 16U;
            if (tex.data.size() < need) {
                error = "truncated_bc2";
                return false;
            }
            for (std::size_t block_y = 0; block_y < by; ++block_y) {
                for (std::size_t block_x = 0; block_x < bx; ++block_x) {
                    const auto* src = tex.data.data() + (block_y * bx + block_x) * 16U;
                    std::uint8_t block_px[16][4]{};
                    decode_bc1_color_block(src + 8U, block_px, false);
                    for (std::size_t i = 0; i < 16; ++i) {
                        const std::uint8_t nibble = (src[i / 2] >> ((i & 1U) * 4U)) & 0x0FU;
                        block_px[i][3] = static_cast<std::uint8_t>((nibble << 4) | nibble);
                    }
                    for (std::size_t py = 0; py < 4; ++py) {
                        const std::size_t y = block_y * 4U + py;
                        if (y >= h) continue;
                        for (std::size_t px = 0; px < 4; ++px) {
                            const std::size_t x = block_x * 4U + px;
                            if (x >= w) continue;
                            std::memcpy(rgba_out.data() + (y * w + x) * 4U, block_px[py * 4U + px], 4U);
                        }
                    }
                }
            }
            return true;
        }
        case 77:  // DXGI_FORMAT_BC3_UNORM
        case 78:  // DXGI_FORMAT_BC3_UNORM_SRGB
        {
            const std::size_t need = bx * by * 16U;
            if (tex.data.size() < need) {
                error = "truncated_bc3";
                return false;
            }
            for (std::size_t block_y = 0; block_y < by; ++block_y) {
                for (std::size_t block_x = 0; block_x < bx; ++block_x) {
                    const auto* src = tex.data.data() + (block_y * bx + block_x) * 16U;
                    std::uint8_t alpha[16]{};
                    std::uint8_t block_px[16][4]{};
                    decode_bc4_channel_block(src, alpha);
                    decode_bc1_color_block(src + 8U, block_px, false);
                    for (std::size_t py = 0; py < 4; ++py) {
                        const std::size_t y = block_y * 4U + py;
                        if (y >= h) continue;
                        for (std::size_t px = 0; px < 4; ++px) {
                            const std::size_t x = block_x * 4U + px;
                            if (x >= w) continue;
                            const std::size_t idx = py * 4U + px;
                            auto* dst = rgba_out.data() + (y * w + x) * 4U;
                            dst[0] = block_px[idx][0];
                            dst[1] = block_px[idx][1];
                            dst[2] = block_px[idx][2];
                            dst[3] = alpha[idx];
                        }
                    }
                }
            }
            return true;
        }
        case 80:  // DXGI_FORMAT_BC4_UNORM
        case 81:  // DXGI_FORMAT_BC4_SNORM
        {
            const std::size_t need = bx * by * 8U;
            if (tex.data.size() < need) {
                error = "truncated_bc4";
                return false;
            }
            for (std::size_t block_y = 0; block_y < by; ++block_y) {
                for (std::size_t block_x = 0; block_x < bx; ++block_x) {
                    std::uint8_t vals[16]{};
                    decode_bc4_channel_block(tex.data.data() + (block_y * bx + block_x) * 8U, vals);
                    for (std::size_t py = 0; py < 4; ++py) {
                        const std::size_t y = block_y * 4U + py;
                        if (y >= h) continue;
                        for (std::size_t px = 0; px < 4; ++px) {
                            const std::size_t x = block_x * 4U + px;
                            if (x >= w) continue;
                            const std::uint8_t v = vals[py * 4U + px];
                            auto* dst = rgba_out.data() + (y * w + x) * 4U;
                            dst[0] = v;
                            dst[1] = v;
                            dst[2] = v;
                            dst[3] = 255;
                        }
                    }
                }
            }
            return true;
        }
        case 83:  // DXGI_FORMAT_BC5_UNORM (two-channel tangent/object normal map -> reconstruct Z)
        case 84:  // DXGI_FORMAT_BC5_SNORM
        {
            const std::size_t need = bx * by * 16U;
            if (tex.data.size() < need) {
                error = "truncated_bc5";
                return false;
            }
            for (std::size_t block_y = 0; block_y < by; ++block_y) {
                for (std::size_t block_x = 0; block_x < bx; ++block_x) {
                    const auto* src = tex.data.data() + (block_y * bx + block_x) * 16U;
                    std::uint8_t rx[16]{};
                    std::uint8_t ry[16]{};
                    decode_bc4_channel_block(src, rx);
                    decode_bc4_channel_block(src + 8U, ry);
                    for (std::size_t py = 0; py < 4; ++py) {
                        const std::size_t y = block_y * 4U + py;
                        if (y >= h) continue;
                        for (std::size_t px = 0; px < 4; ++px) {
                            const std::size_t x = block_x * 4U + px;
                            if (x >= w) continue;
                            const std::size_t idx = py * 4U + px;
                            const float nx = rx[idx] / 127.5f - 1.0f;
                            const float ny = ry[idx] / 127.5f - 1.0f;
                            const float nz = std::sqrt(std::max(0.0f, 1.0f - nx * nx - ny * ny));
                            auto* dst = rgba_out.data() + (y * w + x) * 4U;
                            dst[0] = rx[idx];
                            dst[1] = ry[idx];
                            dst[2] = clamp_u8((nz + 1.0f) * 127.5f);
                            dst[3] = 255;
                        }
                    }
                }
            }
            return true;
        }
        case 28:  // DXGI_FORMAT_R8G8B8A8_UNORM
        case 29:  // DXGI_FORMAT_R8G8B8A8_UNORM_SRGB
        {
            const std::size_t need = w * h * 4U;
            if (tex.data.size() < need) {
                error = "truncated_rgba8";
                return false;
            }
            std::memcpy(rgba_out.data(), tex.data.data(), need);
            return true;
        }
        case 87:  // DXGI_FORMAT_B8G8R8A8_UNORM
        case 88:  // DXGI_FORMAT_B8G8R8X8_UNORM
        case 91:  // DXGI_FORMAT_B8G8R8A8_UNORM_SRGB
        {
            const std::size_t need = w * h * 4U;
            if (tex.data.size() < need) {
                error = "truncated_bgra8";
                return false;
            }
            for (std::size_t i = 0; i < w * h; ++i) {
                rgba_out[i * 4U + 0] = tex.data[i * 4U + 2];
                rgba_out[i * 4U + 1] = tex.data[i * 4U + 1];
                rgba_out[i * 4U + 2] = tex.data[i * 4U + 0];
                rgba_out[i * 4U + 3] = tex.dxgi_format == 88 ? 255U : tex.data[i * 4U + 3];
            }
            return true;
        }
        default:
            error = "unsupported_dxgi_format";
            return false;
    }
}

void apply_hill_shade(std::uint32_t width, std::uint32_t height, std::vector<std::uint8_t>& albedo_rgba,
                      std::uint32_t normal_w, std::uint32_t normal_h, std::span<const std::uint8_t> normal_rgba) {
    const bool has_normal = normal_w > 0 && normal_h > 0 &&
        normal_rgba.size() >= static_cast<std::size_t>(normal_w) * normal_h * 4U;

    for (std::uint32_t y = 0; y < height; ++y) {
        const std::uint32_t ny = has_normal
            ? std::min(normal_h - 1U, static_cast<std::uint32_t>((static_cast<std::uint64_t>(y) * normal_h) / height))
            : 0U;
        for (std::uint32_t x = 0; x < width; ++x) {
            auto* pixel = albedo_rgba.data() + (static_cast<std::size_t>(y) * width + x) * 4U;
            float shade = 1.0f;
            if (has_normal) {
                const std::uint32_t nx_idx = std::min(
                    normal_w - 1U, static_cast<std::uint32_t>((static_cast<std::uint64_t>(x) * normal_w) / width));
                const auto* n = normal_rgba.data() + (static_cast<std::size_t>(ny) * normal_w + nx_idx) * 4U;
                const float nx = n[0] / 127.5f - 1.0f;
                const float ny_v = n[1] / 127.5f - 1.0f;
                const float nz = n[2] / 127.5f - 1.0f;
                const float light = std::max(0.0f, kLightX * nx + kLightY * ny_v + kLightZ * nz);
                shade = std::min(1.0f, kShadeFloor + kShadeRange * light);
            }
            for (int c = 0; c < 3; ++c) {
                const float base = static_cast<float>(pixel[c]);
                const float mixed = base * (1.0f - kShadeMix) + base * shade * kShadeMix;
                pixel[c] = clamp_u8(kPivot + (mixed - kPivot) * kContrast);
            }
            pixel[3] = 255U;
        }
    }
}

bool encode_jpeg_wic(std::uint32_t width, std::uint32_t height, std::span<const std::uint8_t> rgba,
                     float quality, std::vector<std::uint8_t>& jpeg_out, std::string& error) {
    jpeg_out.clear();
#if !defined(_WIN32)
    (void)width;
    (void)height;
    (void)rgba;
    (void)quality;
    error = "wic_windows_only";
    return false;
#else
    if (width == 0 || height == 0 || rgba.size() < static_cast<std::size_t>(width) * height * 4U) {
        error = "invalid_rgba_buffer";
        return false;
    }

    const HRESULT com_hr = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
    const bool com_owned = SUCCEEDED(com_hr);
    if (FAILED(com_hr) && com_hr != RPC_E_CHANGED_MODE) {
        error = "com_init_failed";
        return false;
    }
    struct ComGuard final {
        bool owned{};
        ~ComGuard() {
            if (owned) CoUninitialize();
        }
    } guard{com_owned};

    ComPtr<IWICImagingFactory> factory;
    if (FAILED(CoCreateInstance(CLSID_WICImagingFactory, nullptr, CLSCTX_INPROC_SERVER,
                                IID_PPV_ARGS(factory.put())))) {
        error = "wic_factory_failed";
        return false;
    }

    ComPtr<IStream> stream;
    if (FAILED(CreateStreamOnHGlobal(nullptr, TRUE, stream.put()))) {
        error = "stream_create_failed";
        return false;
    }

    ComPtr<IWICBitmapEncoder> encoder;
    if (FAILED(factory->CreateEncoder(GUID_ContainerFormatJpeg, nullptr, encoder.put())) ||
        FAILED(encoder->Initialize(stream.get(), WICBitmapEncoderNoCache))) {
        error = "wic_encoder_init_failed";
        return false;
    }

    ComPtr<IWICBitmapFrameEncode> frame;
    ComPtr<IPropertyBag2> props;
    if (FAILED(encoder->CreateNewFrame(frame.put(), props.put()))) {
        error = "wic_frame_create_failed";
        return false;
    }

    if (props) {
        PROPBAG2 opt{};
        opt.pstrName = const_cast<LPOLESTR>(L"ImageQuality");
        VARIANT var{};
        VariantInit(&var);
        var.vt = VT_R4;
        var.fltVal = std::clamp(quality, 0.1f, 1.0f);
        (void)props->Write(1, &opt, &var);
    }

    if (FAILED(frame->Initialize(props.get())) || FAILED(frame->SetSize(width, height))) {
        error = "wic_frame_init_failed";
        return false;
    }

    WICPixelFormatGUID format = GUID_WICPixelFormat24bppBGR;
    if (FAILED(frame->SetPixelFormat(&format))) {
        error = "wic_pixel_format_failed";
        return false;
    }

    // Convert RGBA8 -> tightly packed 24bpp BGR (GUID_WICPixelFormat24bppBGR).
    const std::uint32_t stride = width * 3U;
    std::vector<std::uint8_t> bgr(static_cast<std::size_t>(stride) * height);
    for (std::size_t i = 0; i < static_cast<std::size_t>(width) * height; ++i) {
        bgr[i * 3U + 0] = rgba[i * 4U + 2];
        bgr[i * 3U + 1] = rgba[i * 4U + 1];
        bgr[i * 3U + 2] = rgba[i * 4U + 0];
    }

    if (FAILED(frame->WritePixels(height, stride, static_cast<UINT>(bgr.size()), bgr.data())) ||
        FAILED(frame->Commit()) ||
        FAILED(encoder->Commit())) {
        error = "wic_commit_failed";
        return false;
    }

    HGLOBAL hglobal{};
    if (FAILED(GetHGlobalFromStream(stream.get(), &hglobal)) || !hglobal) {
        error = "stream_hglobal_failed";
        return false;
    }
    STATSTG stat{};
    if (FAILED(stream->Stat(&stat, STATFLAG_NONAME)) || stat.cbSize.QuadPart == 0 ||
        stat.cbSize.QuadPart > 8ULL * 1024ULL * 1024ULL) {
        error = "stream_stat_failed";
        return false;
    }
    const auto* locked = static_cast<const std::uint8_t*>(GlobalLock(hglobal));
    if (!locked) {
        error = "stream_lock_failed";
        return false;
    }
    const auto size = static_cast<std::size_t>(stat.cbSize.QuadPart);
    jpeg_out.assign(locked, locked + size);
    GlobalUnlock(hglobal);
    return jpeg_out.size() >= 3 && jpeg_out[0] == 0xFFU && jpeg_out[1] == 0xD8U && jpeg_out[2] == 0xFFU;
#endif
}

bool build_tile_jpeg(const TextureMip0& colour, const std::optional<TextureMip0>& normal,
                     std::vector<std::uint8_t>& jpeg_out, std::uint64_t& sig_out, std::string& error) {
    error.clear();
    sig_out = tile_signature(colour, normal);

    std::vector<std::uint8_t> albedo_rgba;
    if (!decode_mip0_rgba(colour, albedo_rgba, error)) {
        error = "colour_" + error;
        return false;
    }
    std::uint32_t w = colour.width;
    std::uint32_t h = colour.height;
    while (std::max(w, h) > kTileOutputMaxSide) {
        downscale_half(w, h, albedo_rgba);
    }

    std::vector<std::uint8_t> normal_rgba;
    std::uint32_t nw = 0;
    std::uint32_t nh = 0;
    if (normal.has_value()) {
        std::string normal_err;
        if (decode_mip0_rgba(*normal, normal_rgba, normal_err)) {
            nw = normal->width;
            nh = normal->height;
        }
    }

    apply_hill_shade(w, h, albedo_rgba, nw, nh, normal_rgba);
    return encode_jpeg_wic(w, h, albedo_rgba, kTileJpegQuality, jpeg_out, error);
}

std::string base64_encode(std::span<const std::uint8_t> bytes) {
    static constexpr char kAlphabet[] =
        "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
    std::string out;
    out.reserve(((bytes.size() + 2U) / 3U) * 4U);
    std::size_t i = 0;
    while (i + 2U < bytes.size()) {
        const std::uint32_t n = (static_cast<std::uint32_t>(bytes[i]) << 16)
            | (static_cast<std::uint32_t>(bytes[i + 1]) << 8)
            | static_cast<std::uint32_t>(bytes[i + 2]);
        out.push_back(kAlphabet[(n >> 18) & 0x3FU]);
        out.push_back(kAlphabet[(n >> 12) & 0x3FU]);
        out.push_back(kAlphabet[(n >> 6) & 0x3FU]);
        out.push_back(kAlphabet[n & 0x3FU]);
        i += 3U;
    }
    if (i < bytes.size()) {
        const std::uint32_t b0 = bytes[i];
        const std::uint32_t b1 = (i + 1U < bytes.size()) ? bytes[i + 1U] : 0U;
        const std::uint32_t n = (b0 << 16) | (b1 << 8);
        out.push_back(kAlphabet[(n >> 18) & 0x3FU]);
        out.push_back(kAlphabet[(n >> 12) & 0x3FU]);
        out.push_back((i + 1U < bytes.size()) ? kAlphabet[(n >> 6) & 0x3FU] : '=');
        out.push_back('=');
    }
    return out;
}

}  // namespace synth::features::bgl
