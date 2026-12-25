// Engine-free Fallout 4 BA2 (BTDX v1/v7/v8, GNRL & DX10) and loose-file terrain LOD reader.
// Reads LODSettings\<World>.LOD and Textures\Terrain\<World>\<World>.<L>.<X>.<Y>.DDS (+ _msn.DDS / _n.DDS)
// directly from disk off the game thread, with zero CommonLibF4 or external zlib dependency.
#pragma once

#include <cstddef>
#include <cstdint>
#include <filesystem>
#include <optional>
#include <span>
#include <string>
#include <string_view>
#include <unordered_map>
#include <utility>
#include <vector>

namespace synth::features::bgl {

struct WorldLodSettings final {
    std::int16_t x0{};
    std::int16_t y0{};
    std::int32_t stride{};
    std::int32_t min_level{};
    std::int32_t max_level{};

    [[nodiscard]] bool valid() const noexcept {
        const auto is_pow2 = [](std::int32_t v) noexcept {
            return v > 0 && v <= 256 && (v & (v - 1)) == 0;
        };
        return stride > 0 && stride <= 1024 && is_pow2(min_level) && is_pow2(max_level) && min_level <= max_level;
    }

    [[nodiscard]] bool contains(int x, int y) const noexcept {
        return x >= x0 && y >= y0 && x < x0 + stride && y < y0 + stride;
    }

    bool operator==(const WorldLodSettings&) const = default;
};

struct TextureMip0 final {
    std::uint16_t width{};
    std::uint16_t height{};
    std::uint8_t dxgi_format{};
    std::vector<std::uint8_t> data;
};

struct TerrainTileCoord final {
    std::string world_editor_id;
    int level{};
    int x{};
    int y{};

    bool operator==(const TerrainTileCoord&) const = default;
};

// Normalizes a Fallout 4 archive/Data relative path: lower-case ASCII, backslash separators, no leading slash.
[[nodiscard]] std::string normalize_data_path(std::string_view path);

// Parses a 16-byte little-endian Fallout 4 .LOD file (LODSettings\<World>.LOD).
[[nodiscard]] std::optional<WorldLodSettings> parse_world_lod(std::span<const std::uint8_t> bytes);

// Parses a relative path matching Textures\Terrain\<World>\<World>.<L>.<X>.<Y>[_msn|_n].DDS.
[[nodiscard]] bool parse_terrain_tile_path(std::string_view relative_path, TerrainTileCoord& out, bool& is_normal);

// Self-contained RFC 1950 (zlib) + RFC 1951 (DEFLATE) decompressor with strict output cap.
[[nodiscard]] bool zlib_inflate(std::span<const std::uint8_t> compressed, std::size_t max_output_bytes,
                                std::vector<std::uint8_t>& out);

// Parses mip 0 from a standard loose .DDS file (legacy FourCC or DX10 extended header).
[[nodiscard]] std::optional<TextureMip0> parse_dds_mip0(std::span<const std::uint8_t> dds_bytes);

// Reads one BTDX BA2 archive (versions 1, 7, 8; GNRL and DX10) directly from disk.
class Ba2Archive final {
public:
    struct GeneralEntry final {
        std::uint64_t offset{};
        std::uint32_t packed_size{};
        std::uint32_t unpacked_size{};
    };

    struct Dx10Chunk final {
        std::uint64_t offset{};
        std::uint32_t packed_size{};
        std::uint32_t unpacked_size{};
        std::uint16_t start_mip{};
        std::uint16_t end_mip{};
    };

    struct Dx10Entry final {
        std::uint16_t width{};
        std::uint16_t height{};
        std::uint8_t num_mips{};
        std::uint8_t dxgi_format{};
        std::uint16_t is_cubemap{};
        Dx10Chunk chunk0{};
        bool has_chunk0{};
    };

    [[nodiscard]] bool open(const std::filesystem::path& path);
    [[nodiscard]] bool is_open() const noexcept { return open_; }
    [[nodiscard]] std::uint32_t version() const noexcept { return version_; }
    [[nodiscard]] bool is_dx10() const noexcept { return is_dx10_; }
    [[nodiscard]] const std::filesystem::path& path() const noexcept { return path_; }
    [[nodiscard]] std::size_t entry_count() const noexcept { return names_.size(); }
    [[nodiscard]] const std::vector<std::string>& names() const noexcept { return names_; }

    [[nodiscard]] bool extract_general(std::string_view normalized_path, std::vector<std::uint8_t>& out) const;
    [[nodiscard]] bool extract_dx10_mip0(std::string_view normalized_path, TextureMip0& out) const;

private:
    std::filesystem::path path_;
    bool open_{};
    std::uint32_t version_{};
    bool is_dx10_{};
    std::vector<std::string> names_;
    std::unordered_map<std::string, std::size_t> by_name_;
    std::vector<GeneralEntry> general_entries_;
    std::vector<Dx10Entry> dx10_entries_;
};

// Indexes loose files + BA2 archives under a Fallout 4 Data\ directory for LODSettings and Textures\Terrain.
class DataArchiveIndex final {
public:
    [[nodiscard]] bool scan(const std::filesystem::path& data_dir);

    [[nodiscard]] std::optional<WorldLodSettings> find_lod(std::string_view editor_id) const;
    [[nodiscard]] std::vector<std::pair<std::string, WorldLodSettings>> list_lods() const;
    [[nodiscard]] std::vector<std::string> list_worlds() const;
    [[nodiscard]] std::vector<TerrainTileCoord> list_tiles(std::string_view editor_id) const;

    [[nodiscard]] bool read_tile(std::string_view editor_id, int level, int x, int y,
                                 TextureMip0& albedo, std::optional<TextureMip0>& normal) const;

    [[nodiscard]] std::size_t archive_count() const noexcept { return archives_.size(); }

private:
    struct Source final {
        bool loose{};
        std::filesystem::path loose_path;
        std::size_t archive_index{};
        std::string archive_key;
    };

    [[nodiscard]] bool read_texture_source(const Source& source, TextureMip0& out) const;
    [[nodiscard]] bool read_general_source(const Source& source, std::vector<std::uint8_t>& out) const;

    std::filesystem::path data_dir_;
    std::vector<Ba2Archive> archives_;
    // Keyed by lower-case world editor_id -> {original_case_id, lod_settings}.
    std::unordered_map<std::string, std::pair<std::string, WorldLodSettings>> lods_;
    // Keyed by lower-case world editor_id -> canonical world editor_id.
    std::unordered_map<std::string, std::string> world_names_;
    // Keyed by normalized tile key "<lower_world>|<level>|<x>|<y>" -> source.
    std::unordered_map<std::string, Source> albedo_sources_;
    std::unordered_map<std::string, Source> normal_msn_sources_;
    std::unordered_map<std::string, Source> normal_n_sources_;
    std::unordered_map<std::string, std::vector<TerrainTileCoord>> tiles_by_world_;
};

}  // namespace synth::features::bgl
