// Unit tests for Fallout 4 BA2 (BTDX v1/v7/v8, GNRL & DX10) parsing, .LOD parsing,
// BC1/BC3/BC5/RGBA decode + NW hill-shading, WIC JPEG encoding, tile naming/grid math,
// batch upload contract, and optional real Fallout 4 Data extraction verification.
#include "features/bgl/BglMapTileService.h"
#include "features/bgl/Fo4Ba2Reader.h"
#include "features/bgl/TerrainTileBuilder.h"
#include "net/http.hpp"
#include "protocol/json.hpp"

#include <array>
#include <cmath>
#include <cstdint>
#include <cstring>
#include <filesystem>
#include <fstream>
#include <iostream>
#include <string>
#include <vector>

namespace {

using namespace synth::features::bgl;

int failures = 0;

void check(bool condition, const char* msg) {
    if (!condition) {
        std::cerr << "FAIL: " << msg << "\n";
        ++failures;
    }
}

void write_u16(std::vector<std::uint8_t>& buf, std::uint16_t v) {
    buf.push_back(static_cast<std::uint8_t>(v & 0xFFU));
    buf.push_back(static_cast<std::uint8_t>((v >> 8) & 0xFFU));
}

void write_u32(std::vector<std::uint8_t>& buf, std::uint32_t v) {
    buf.push_back(static_cast<std::uint8_t>(v & 0xFFU));
    buf.push_back(static_cast<std::uint8_t>((v >> 8) & 0xFFU));
    buf.push_back(static_cast<std::uint8_t>((v >> 16) & 0xFFU));
    buf.push_back(static_cast<std::uint8_t>((v >> 24) & 0xFFU));
}

void write_u64(std::vector<std::uint8_t>& buf, std::uint64_t v) {
    write_u32(buf, static_cast<std::uint32_t>(v & 0xFFFFFFFFULL));
    write_u32(buf, static_cast<std::uint32_t>(v >> 32));
}

void write_bytes(std::vector<std::uint8_t>& buf, const void* src, std::size_t n) {
    const auto* p = static_cast<const std::uint8_t*>(src);
    buf.insert(buf.end(), p, p + n);
}

// Wraps raw bytes in a valid RFC 1950 zlib stream using an uncompressed (stored) DEFLATE block.
std::vector<std::uint8_t> zlib_stored_wrap(std::span<const std::uint8_t> raw) {
    std::vector<std::uint8_t> out;
    out.push_back(0x78);  // CMF: deflate, 32K window
    out.push_back(0x01);  // FLG: check bits valid (0x7801 % 31 == 0)

    std::size_t offset = 0;
    do {
        const std::size_t chunk = std::min<std::size_t>(65535U, raw.size() - offset);
        const bool last = (offset + chunk >= raw.size());
        out.push_back(last ? 0x01U : 0x00U);  // BFINAL | BTYPE=00 (stored)
        const std::uint16_t len = static_cast<std::uint16_t>(chunk);
        const std::uint16_t nlen = static_cast<std::uint16_t>(~len);
        write_u16(out, len);
        write_u16(out, nlen);
        out.insert(out.end(), raw.begin() + static_cast<std::ptrdiff_t>(offset),
                   raw.begin() + static_cast<std::ptrdiff_t>(offset + chunk));
        offset += chunk;
    } while (offset < raw.size());

    // Adler-32 trailer (big-endian).
    std::uint32_t s1 = 1, s2 = 0;
    for (const auto b : raw) {
        s1 = (s1 + b) % 65521U;
        s2 = (s2 + s1) % 65521U;
    }
    const std::uint32_t adler = (s2 << 16) | s1;
    out.push_back(static_cast<std::uint8_t>((adler >> 24) & 0xFFU));
    out.push_back(static_cast<std::uint8_t>((adler >> 16) & 0xFFU));
    out.push_back(static_cast<std::uint8_t>((adler >> 8) & 0xFFU));
    out.push_back(static_cast<std::uint8_t>(adler & 0xFFU));
    return out;
}

std::vector<std::uint8_t> make_lod_bytes(std::int16_t x0, std::int16_t y0, std::int32_t stride,
                                         std::int32_t min_l, std::int32_t max_l) {
    std::vector<std::uint8_t> b(16);
    std::memcpy(b.data() + 0, &x0, 2);
    std::memcpy(b.data() + 2, &y0, 2);
    std::memcpy(b.data() + 4, &stride, 4);
    std::memcpy(b.data() + 8, &min_l, 4);
    std::memcpy(b.data() + 12, &max_l, 4);
    return b;
}

// Writes a synthetic GNRL BA2 archive with the given version (1, 7, or 8).
bool write_synthetic_gnrl_ba2(const std::filesystem::path& path, std::uint32_t version,
                              const std::string& entry_name, std::span<const std::uint8_t> payload,
                              bool compress) {
    const auto stored = compress ? zlib_stored_wrap(payload) : std::vector<std::uint8_t>{payload.begin(), payload.end()};
    const std::uint64_t data_offset = 24U + 36U;
    const std::uint64_t str_offset = data_offset + stored.size();

    std::vector<std::uint8_t> file;
    write_bytes(file, "BTDX", 4);
    write_u32(file, version);
    write_bytes(file, "GNRL", 4);
    write_u32(file, 1U);
    write_u64(file, str_offset);

    // 36-byte GNRL record
    write_u32(file, 0U);
    write_bytes(file, "lod\0", 4);
    write_u32(file, 0U);
    write_u32(file, 0U);
    write_u64(file, data_offset);
    write_u32(file, compress ? static_cast<std::uint32_t>(stored.size()) : 0U);
    write_u32(file, static_cast<std::uint32_t>(payload.size()));
    write_u32(file, 0xBAADF00DU);

    file.insert(file.end(), stored.begin(), stored.end());
    write_u16(file, static_cast<std::uint16_t>(entry_name.size()));
    write_bytes(file, entry_name.data(), entry_name.size());

    std::ofstream out(path, std::ios::binary | std::ios::trunc);
    return static_cast<bool>(out.write(reinterpret_cast<const char*>(file.data()), static_cast<std::streamsize>(file.size())));
}

// Writes a synthetic DX10 BA2 archive with the given version (1, 7, or 8).
bool write_synthetic_dx10_ba2(const std::filesystem::path& path, std::uint32_t version,
                              const std::string& entry_name, std::uint16_t width, std::uint16_t height,
                              std::uint8_t dxgi_format, std::span<const std::uint8_t> mip0, bool compress) {
    const auto stored = compress ? zlib_stored_wrap(mip0) : std::vector<std::uint8_t>{mip0.begin(), mip0.end()};
    const std::uint64_t data_offset = 24U + 24U + 24U;
    const std::uint64_t str_offset = data_offset + stored.size();

    std::vector<std::uint8_t> file;
    write_bytes(file, "BTDX", 4);
    write_u32(file, version);
    write_bytes(file, "DX10", 4);
    write_u32(file, 1U);
    write_u64(file, str_offset);

    // 24-byte DX10 texture header
    write_u32(file, 0U);
    write_bytes(file, "dds\0", 4);
    write_u32(file, 0U);
    file.push_back(0U);   // unk0C
    file.push_back(1U);   // num_chunks
    write_u16(file, 24U); // chunk_hdr_size
    write_u16(file, height);
    write_u16(file, width);
    file.push_back(1U);   // num_mips
    file.push_back(dxgi_format);
    write_u16(file, 0U);  // is_cubemap

    // 24-byte chunk 0 header
    write_u64(file, data_offset);
    write_u32(file, compress ? static_cast<std::uint32_t>(stored.size()) : 0U);
    write_u32(file, static_cast<std::uint32_t>(mip0.size()));
    write_u16(file, 0U);
    write_u16(file, 0U);
    write_u32(file, 0xBAADF00DU);

    file.insert(file.end(), stored.begin(), stored.end());
    write_u16(file, static_cast<std::uint16_t>(entry_name.size()));
    write_bytes(file, entry_name.data(), entry_name.size());

    std::ofstream out(path, std::ios::binary | std::ios::trunc);
    return static_cast<bool>(out.write(reinterpret_cast<const char*>(file.data()), static_cast<std::streamsize>(file.size())));
}

// Generates a textured 16x16 BC1 mip-0 (4x4 blocks = 16 blocks * 8 bytes = 128 bytes).
std::vector<std::uint8_t> make_bc1_pattern_16x16() {
    std::vector<std::uint8_t> data;
    data.reserve(16U * 8U);
    for (int by = 0; by < 4; ++by) {
        for (int bx = 0; bx < 4; ++bx) {
            // Color 0: green-olive RGB565, Color 1: sandy brown RGB565 (c0 > c1 for 4-color mode).
            const std::uint16_t c0 = static_cast<std::uint16_t>(((20 + bx * 2) << 11) | ((35 + by * 4) << 5) | 12);
            const std::uint16_t c1 = static_cast<std::uint16_t>((8 << 11) | (18 << 5) | 6);
            write_u16(data, c0);
            write_u16(data, c1);
            write_u32(data, 0xE4E4E4E4U);  // mix of palette entries 0,1,2,3
        }
    }
    return data;
}

// Generates a 16x16 BC3 mip-0 (16 blocks * 16 bytes = 256 bytes).
std::vector<std::uint8_t> make_bc3_pattern_16x16() {
    const auto bc1 = make_bc1_pattern_16x16();
    std::vector<std::uint8_t> data;
    data.reserve(16U * 16U);
    for (std::size_t i = 0; i < 16U; ++i) {
        // Opaque alpha block (a0=255, a1=255, indices=0)
        data.push_back(255U);
        data.push_back(255U);
        for (int k = 0; k < 6; ++k) data.push_back(0U);
        data.insert(data.end(), bc1.begin() + static_cast<std::ptrdiff_t>(i * 8U),
                    bc1.begin() + static_cast<std::ptrdiff_t>((i + 1U) * 8U));
    }
    return data;
}

void test_lod_and_path_parsing() {
    const auto cw = parse_world_lod(make_lod_bytes(-96, -96, 256, 4, 32));
    check(cw.has_value() && cw->x0 == -96 && cw->y0 == -96 && cw->stride == 256 && cw->min_level == 4 && cw->max_level == 32,
          "Commonwealth .LOD parse");
    const auto fh = parse_world_lod(make_lod_bytes(-73, -59, 256, 4, 32));
    check(fh.has_value() && fh->x0 == -73 && fh->y0 == -59 && fh->contains(-25, -11), "Far Harbor .LOD parse");
    const auto nw = parse_world_lod(make_lod_bytes(-32, -32, 64, 4, 32));
    check(nw.has_value() && nw->x0 == -32 && nw->stride == 64 && nw->contains(0, 0) && !nw->contains(32, 0),
          "Nuka-World .LOD parse");
    check(!parse_world_lod(make_lod_bytes(0, 0, 256, 3, 32)).has_value(), "Reject non-power-of-two min_level");
    check(!parse_world_lod(make_lod_bytes(0, 0, 0, 4, 32)).has_value(), "Reject zero stride");

    TerrainTileCoord coord;
    bool is_normal = false;
    check(parse_terrain_tile_path("Textures\\Terrain\\Commonwealth\\Commonwealth.16.-32.-32.DDS", coord, is_normal)
              && !is_normal && coord.world_editor_id == "Commonwealth" && coord.level == 16 && coord.x == -32 && coord.y == -32,
          "Parse Commonwealth albedo path");
    check(parse_terrain_tile_path("textures/terrain/DLC03FarHarbor/DLC03FarHarbor.16.-25.-11_msn.DDS", coord, is_normal)
              && is_normal && coord.world_editor_id == "DLC03FarHarbor" && coord.level == 16 && coord.x == -25 && coord.y == -11,
          "Parse Far Harbor _msn normal path");
    check(parse_terrain_tile_path("Textures\\Terrain\\DiamondCity\\DiamondCity.4.-2.-2_n.DDS", coord, is_normal)
              && is_normal && coord.level == 4 && coord.x == -2 && coord.y == -2,
          "Parse _n fallback normal path");
    check(!parse_terrain_tile_path("Textures\\Terrain\\Commonwealth\\Commonwealth.12.0.0.DDS", coord, is_normal),
          "Reject invalid LOD level 12");
    check(!parse_terrain_tile_path("Textures\\Terrain\\Commonwealth\\OtherWorld.16.0.0.DDS", coord, is_normal),
          "Reject mismatched world folder/file name");

    int lv{}, tx{}, ty{};
    std::string sig;
    check(parse_cached_tile_filename("16.-25.-11.0123456789abcdef.jpg", lv, tx, ty, sig)
              && lv == 16 && tx == -25 && ty == -11 && sig == "0123456789abcdef",
          "Parse cached tile filename");
    check(!parse_cached_tile_filename("16.-25.-11.0123456789ABCDEF.jpg", lv, tx, ty, sig),
          "Reject uppercase signature hex");
}

void test_ba2_v1_v7_v8_and_hillshade_and_jpeg() {
    const auto tmp = std::filesystem::temp_directory_path() / "synth-bgl-maptiles-unit-test";
    std::error_code ec;
    std::filesystem::remove_all(tmp, ec);
    std::filesystem::create_directories(tmp, ec);

    // Test GNRL v1, v7, v8 (compressed & uncompressed)
    const auto lod_raw = make_lod_bytes(-73, -59, 256, 4, 32);
    for (const std::uint32_t ver : {1U, 7U, 8U}) {
        const auto p = tmp / ("gnrl_v" + std::to_string(ver) + ".ba2");
        check(write_synthetic_gnrl_ba2(p, ver, "LODSettings\\DLC03FarHarbor.LOD", lod_raw, ver != 1U),
              "Write synthetic GNRL BA2");
        Ba2Archive arch;
        check(arch.open(p) && arch.version() == ver && !arch.is_dx10(), "Open GNRL BA2");
        std::vector<std::uint8_t> extracted;
        check(arch.extract_general("lodsettings\\dlc03farharbor.lod", extracted) && extracted == lod_raw,
              "Extract GNRL entry");
    }

    // Test DX10 v1 (BC1) and v7/v8 (BC3)
    const auto bc1 = make_bc1_pattern_16x16();
    const auto bc3 = make_bc3_pattern_16x16();
    for (const std::uint32_t ver : {1U, 7U, 8U}) {
        const auto p = tmp / ("dx10_v" + std::to_string(ver) + ".ba2");
        const bool use_bc3 = (ver >= 7U);
        check(write_synthetic_dx10_ba2(p, ver, "Textures\\Terrain\\Commonwealth\\Commonwealth.32.-96.-96.DDS",
                                       16, 16, use_bc3 ? 77U : 71U, use_bc3 ? bc3 : bc1, true),
              "Write synthetic DX10 BA2");
        Ba2Archive arch;
        check(arch.open(p) && arch.version() == ver && arch.is_dx10(), "Open DX10 BA2");
        TextureMip0 mip;
        check(arch.extract_dx10_mip0("textures\\terrain\\commonwealth\\commonwealth.32.-96.-96.dds", mip)
                  && mip.width == 16 && mip.height == 16 && mip.dxgi_format == (use_bc3 ? 77U : 71U),
              "Extract DX10 mip 0");

        std::vector<std::uint8_t> rgba;
        std::string err;
        check(decode_mip0_rgba(mip, rgba, err) && rgba.size() == 16U * 16U * 4U, "Decode BC1/BC3 mip 0 to RGBA");
        const auto sig = tile_signature(mip, std::nullopt);
        check(sig != 0U, "Compute tile signature from mip 0");

        std::vector<std::uint8_t> jpeg;
        std::uint64_t jpeg_sig{};
#if defined(_WIN32)
        check(build_tile_jpeg(mip, std::nullopt, jpeg, jpeg_sig, err), "Build JPEG from BC1/BC3 mip 0");
        check(jpeg.size() > 100 && jpeg[0] == 0xFFU && jpeg[1] == 0xD8U && jpeg[2] == 0xFFU, "Valid JPEG SOI");
#else
        check(!build_tile_jpeg(mip, std::nullopt, jpeg, jpeg_sig, err) && err == "wic_windows_only",
              "Non-Windows WIC JPEG returns wic_windows_only");
#endif
    }

    // Verify NW hill-shading brightens NW-facing slopes relative to SE-facing slopes.
    std::vector<std::uint8_t> albedo(2 * 1 * 4, 160U);
    albedo[3] = 255U;
    albedo[7] = 255U;
    // Pixel 0 normal: NW-facing (-0.6, +0.6, +0.52) -> (51, 204, 194)
    // Pixel 1 normal: SE-facing (+0.6, -0.6, +0.52) -> (204, 51, 194)
    const std::array<std::uint8_t, 8> normals{51, 204, 194, 255, 204, 51, 194, 255};
    apply_hill_shade(2, 1, albedo, 2, 1, normals);
    check(albedo[0] > albedo[4] + 20, "NW-facing slope brighter than SE-facing slope");

    // Verify batch upload contract via mock IHttpTransport
    struct MockTransport final : public synth::client::IHttpTransport {
        std::vector<synth::client::HttpRequest> sent;
        synth::client::HttpResult reply{
            synth::client::TransportFailure::none,
            {200, "application/json",
             R"({"ok":true,"type":"bgl.map.tiles.stored","map":"far-harbor","stored":1,"unchanged":0,"refused":0})"}};
        synth::client::HttpResult send(const synth::client::HttpRequest& req,
                                       const synth::client::Cancelled&) override {
            sent.push_back(req);
            return reply;
        }
        void cancel_all() noexcept override {}
    } http;
    const std::vector<UploadTilePayload> batch{{16, -25, -11, "0123456789abcdef", {0xFF, 0xD8, 0xFF, 0xE0, 0x00, 0x10}}};
    const auto uploaded = upload_map_tiles_batch(http, resolve_map_identity("DLC03FarHarbor"), batch);
    check(uploaded.ok && uploaded.stored == 1U && uploaded.refused == 0U, "Batch upload parses server response");
    check(http.sent.size() == 1U && http.sent[0].target == "/api/v1/bgl/map-tiles", "Upload target path");
    const auto sent_json = synth::json::parse(http.sent[0].body);
    check(sent_json.find("type")->as_string() == "bgl.map.tiles", "Upload payload type");
    check(sent_json.find("map")->as_string() == "far-harbor", "Upload payload map id");

    std::filesystem::remove_all(tmp, ec);
}

void run_real_fo4_verification(const std::filesystem::path& data_dir, const std::filesystem::path& out_root) {
    DataArchiveIndex index;
    check(index.scan(data_dir), "Scan real Fallout 4 Data directory");
    std::cout << "Scanned FO4 Data: " << index.archive_count() << " terrain/LOD BA2 archives indexed.\n";

    const auto cw_lod = index.find_lod("Commonwealth");
    const auto fh_lod = index.find_lod("DLC03FarHarbor");
    const auto nw_lod = index.find_lod("NukaWorld");
    check(cw_lod.has_value() && cw_lod->x0 == -96 && cw_lod->y0 == -96 && cw_lod->stride == 256,
          "Real Commonwealth.LOD matches (-96,-96,256)");
    check(fh_lod.has_value() && fh_lod->x0 == -73 && fh_lod->y0 == -59 && fh_lod->stride == 256,
          "Real DLC03FarHarbor.LOD matches (-73,-59,256)");
    check(nw_lod.has_value() && nw_lod->x0 == -32 && nw_lod->y0 == -32 && nw_lod->stride == 64,
          "Real NukaWorld.LOD matches (-32,-32,64)");

    // Extract all level 32 + level 16 tiles for Commonwealth, Far Harbor, and Nuka-World into temp dir
    // and verify non-blank pixel variance on decoded sample tiles from each world.
    const std::array<int, 2> levels{32, 16};
    for (const char* world : {"Commonwealth", "DLC03FarHarbor", "NukaWorld"}) {
        const auto id = resolve_map_identity(world);
        const auto out_dir = out_root / id.map_id;
        const auto summary = extract_world_tiles_to_dir(index, world, out_dir, levels);
        std::cout << "  " << world << " (" << id.map_id << "): total_all_levels="
                  << index.list_tiles(world).size()
                  << " extracted_L32_L16=" << (summary.built + summary.cached)
                  << " failed=" << summary.failed
                  << " bytes=" << summary.bytes_written << "\n";
        check(summary.failed == 0 && (summary.built + summary.cached) > 0, "Real FO4 world tiles extracted cleanly");

        // Verify non-blank pixel variance on the first tile of this worldspace.
        const auto tiles = index.list_tiles(world);
        check(!tiles.empty(), "World has tiles");
        if (!tiles.empty()) {
            TextureMip0 alb;
            std::optional<TextureMip0> norm;
            check(index.read_tile(world, tiles[0].level, tiles[0].x, tiles[0].y, alb, norm), "Read sample tile");
            check(norm.has_value(), "Sample tile has _msn normal map");
            std::vector<std::uint8_t> rgba;
            std::string err;
            check(decode_mip0_rgba(alb, rgba, err), "Decode sample tile albedo");
            double sum = 0.0, sum2 = 0.0;
            const std::size_t n = rgba.size() / 4U;
            for (std::size_t i = 0; i < n; ++i) {
                const double lum = (rgba[i * 4U] + rgba[i * 4U + 1] + rgba[i * 4U + 2]) / 3.0;
                sum += lum;
                sum2 += lum * lum;
            }
            const double mean = sum / static_cast<double>(n);
            const double stddev = std::sqrt(std::max(0.0, sum2 / static_cast<double>(n) - mean * mean));
            std::cout << "    sample " << world << " L" << tiles[0].level << " (" << tiles[0].x << "," << tiles[0].y
                      << ") " << alb.width << "x" << alb.height << " fmt=" << int(alb.dxgi_format)
                      << " mean_lum=" << mean << " stddev=" << stddev << "\n";
            check(stddev > 2.0, "Decoded tile has real non-blank pixel variance");
        }
    }
}

}  // namespace

int main(int argc, char** argv) {
    test_lod_and_path_parsing();
    test_ba2_v1_v7_v8_and_hillshade_and_jpeg();

    if (argc >= 4 && std::string_view{argv[1]} == "--fo4-data") {
        run_real_fo4_verification(argv[2], argv[3]);
    }

    if (failures > 0) {
        std::cerr << failures << " test(s) failed.\n";
        return 1;
    }
    std::cout << "synth-bgl-map-tiles-tests passed.\n";
    return 0;
}
