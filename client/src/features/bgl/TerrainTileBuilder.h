// Engine-free Fallout 4 terrain tile decoder, NW directional hill-shader, WIC JPEG encoder, and Base64 helper.
// Decodes BC1/BC2/BC3/BC4/BC5/RGBA8/BGRA8 mip-0 textures directly without DirectXTex.
#pragma once

#include "features/bgl/Fo4Ba2Reader.h"

#include <cstddef>
#include <cstdint>
#include <optional>
#include <span>
#include <string>
#include <vector>

namespace synth::features::bgl {

inline constexpr std::uint32_t kTileBuilderVersion = 1U;
inline constexpr std::uint32_t kTileOutputMaxSide = 512U;
inline constexpr float kTileJpegQuality = 0.86f;

// FNV-1a 64-bit content signature over builder version, colour mip-0, and optional normal mip-0.
[[nodiscard]] std::uint64_t tile_signature(const TextureMip0& colour, const std::optional<TextureMip0>& normal) noexcept;

// Formats a 64-bit signature as 16 lowercase hexadecimal digits.
[[nodiscard]] std::string format_tile_signature(std::uint64_t sig);

// Formats a content-addressed tile file name: <level>.<x>.<y>.<sig16>.jpg.
[[nodiscard]] std::string format_tile_filename(int level, int x, int y, std::uint64_t sig);

// Decodes a mip-0 texture (BC1/BC2/BC3/BC4/BC5/RGBA8/BGRA8/BGRX8) into packed 8-bit RGBA (width * height * 4).
[[nodiscard]] bool decode_mip0_rgba(const TextureMip0& tex, std::vector<std::uint8_t>& rgba_out, std::string& error);

// Applies NW directional hill-shading + fixed-pivot contrast boost in place on RGBA8 pixels.
void apply_hill_shade(std::uint32_t width, std::uint32_t height, std::vector<std::uint8_t>& albedo_rgba,
                      std::uint32_t normal_w, std::uint32_t normal_h, std::span<const std::uint8_t> normal_rgba);

// Encodes packed RGBA8 pixels into a JPEG via Windows WIC (COM initialized automatically if needed).
[[nodiscard]] bool encode_jpeg_wic(std::uint32_t width, std::uint32_t height, std::span<const std::uint8_t> rgba,
                                   float quality, std::vector<std::uint8_t>& jpeg_out, std::string& error);

// End-to-end tile builder: decode albedo (+ optional _msn/_n normal), downscale to <= 512, hill-shade, WIC JPEG encode.
[[nodiscard]] bool build_tile_jpeg(const TextureMip0& colour, const std::optional<TextureMip0>& normal,
                                   std::vector<std::uint8_t>& jpeg_out, std::uint64_t& sig_out, std::string& error);

// Standard RFC 4648 base64 encoder (for POST /api/v1/bgl/map-tiles JPEG payloads).
[[nodiscard]] std::string base64_encode(std::span<const std::uint8_t> bytes);

}  // namespace synth::features::bgl
