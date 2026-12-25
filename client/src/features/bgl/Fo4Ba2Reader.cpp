// Engine-free Fallout 4 BA2 (BTDX v1/v7/v8) reader, loose DDS parser, and RFC 1950/1951 inflate.
#include "features/bgl/Fo4Ba2Reader.h"

#include <algorithm>
#include <array>
#include <cctype>
#include <charconv>
#include <cstring>
#include <fstream>
#include <limits>
#include <set>

namespace synth::features::bgl {

namespace {

constexpr std::size_t kMaxGeneralBytes = 32U * 1024U * 1024U;
constexpr std::size_t kMaxTextureBytes = 32U * 1024U * 1024U;
constexpr std::uint32_t kMaxArchiveEntries = 500'000U;
constexpr std::uint32_t kMaxNameLen = 1024U;

std::uint16_t read_u16(const std::uint8_t* p) noexcept {
    return static_cast<std::uint16_t>(p[0] | (static_cast<std::uint16_t>(p[1]) << 8));
}

std::uint32_t read_u32(const std::uint8_t* p) noexcept {
    return static_cast<std::uint32_t>(p[0])
        | (static_cast<std::uint32_t>(p[1]) << 8)
        | (static_cast<std::uint32_t>(p[2]) << 16)
        | (static_cast<std::uint32_t>(p[3]) << 24);
}

std::uint64_t read_u64(const std::uint8_t* p) noexcept {
    return static_cast<std::uint64_t>(read_u32(p))
        | (static_cast<std::uint64_t>(read_u32(p + 4)) << 32);
}

std::int16_t read_i16(const std::uint8_t* p) noexcept {
    std::int16_t v{};
    std::memcpy(&v, p, sizeof(v));
    return v;
}

std::int32_t read_i32(const std::uint8_t* p) noexcept {
    std::int32_t v{};
    std::memcpy(&v, p, sizeof(v));
    return v;
}

std::string to_lower_ascii(std::string_view s) {
    std::string out;
    out.reserve(s.size());
    for (const unsigned char c : s) {
        out.push_back(static_cast<char>((c >= 'A' && c <= 'Z') ? (c + 32) : c));
    }
    return out;
}

std::string tile_map_key(std::string_view lower_world, int level, int x, int y) {
    std::string key;
    key.reserve(lower_world.size() + 24);
    key.append(lower_world);
    key.push_back('|');
    key += std::to_string(level);
    key.push_back('|');
    key += std::to_string(x);
    key.push_back('|');
    key += std::to_string(y);
    return key;
}

bool parse_int_strict(std::string_view text, int& out) noexcept {
    if (text.empty()) return false;
    int value{};
    const auto [ptr, ec] = std::from_chars(text.data(), text.data() + text.size(), value);
    if (ec != std::errc{} || ptr != text.data() + text.size()) return false;
    out = value;
    return true;
}

// ---- Self-contained RFC 1951 DEFLATE / RFC 1950 zlib inflate ----

class BitReader final {
public:
    explicit BitReader(std::span<const std::uint8_t> data) noexcept : data_{data} {}

    bool ensure(int bits) noexcept {
        while (count_ < bits) {
            if (pos_ >= data_.size()) return false;
            buffer_ |= static_cast<std::uint64_t>(data_[pos_++]) << count_;
            count_ += 8;
        }
        return true;
    }

    bool read_bits(int bits, std::uint32_t& out) noexcept {
        if (bits == 0) {
            out = 0;
            return true;
        }
        if (!ensure(bits)) return false;
        out = static_cast<std::uint32_t>(buffer_ & ((1ULL << bits) - 1ULL));
        buffer_ >>= bits;
        count_ -= bits;
        return true;
    }

    std::uint32_t peek_bits_padded(int bits) noexcept {
        while (count_ < bits && pos_ < data_.size()) {
            buffer_ |= static_cast<std::uint64_t>(data_[pos_++]) << count_;
            count_ += 8;
        }
        return static_cast<std::uint32_t>(buffer_ & ((1ULL << bits) - 1ULL));
    }

    bool drop_bits(int bits) noexcept {
        if (count_ < bits) return false;
        buffer_ >>= bits;
        count_ -= bits;
        return true;
    }

    void align_byte() noexcept {
        const int discard = count_ & 7;
        buffer_ >>= discard;
        count_ -= discard;
    }

    bool read_aligned_bytes(std::uint8_t* dst, std::size_t len) noexcept {
        align_byte();
        std::size_t copied = 0;
        while (copied < len && count_ >= 8) {
            dst[copied++] = static_cast<std::uint8_t>(buffer_ & 0xFFU);
            buffer_ >>= 8;
            count_ -= 8;
        }
        if (copied < len) {
            const std::size_t rem = len - copied;
            if (pos_ + rem > data_.size()) return false;
            std::memcpy(dst + copied, data_.data() + pos_, rem);
            pos_ += rem;
        }
        return true;
    }

private:
    std::span<const std::uint8_t> data_;
    std::size_t pos_{};
    std::uint64_t buffer_{};
    int count_{};
};

struct HuffmanTable final {
    static constexpr int kMaxBits = 15;
    static constexpr int kFastBits = 9;
    static constexpr std::size_t kFastSize = 1U << kFastBits;

    std::array<std::uint16_t, kFastSize> fast{};  // low 4 bits = length, upper 12 bits = symbol
    std::array<int, kMaxBits + 1> count{};
    std::array<int, kMaxBits + 1> first_code{};
    std::array<int, kMaxBits + 1> first_symbol{};
    std::vector<std::uint16_t> symbols;

    static std::uint32_t reverse_bits(std::uint32_t code, int len) noexcept {
        std::uint32_t rev = 0;
        for (int i = 0; i < len; ++i) {
            rev = (rev << 1) | (code & 1U);
            code >>= 1;
        }
        return rev;
    }

    bool build(std::span<const std::uint8_t> lengths) {
        count.fill(0);
        fast.fill(0);
        for (const auto len : lengths) {
            if (len > kMaxBits) return false;
            if (len > 0) ++count[len];
        }
        int total_symbols = 0;
        int code = 0;
        std::array<int, kMaxBits + 1> next_code{};
        std::array<int, kMaxBits + 1> offsets{};
        for (int bits = 1; bits <= kMaxBits; ++bits) {
            code = (code + count[bits - 1]) << 1;
            if (code + count[bits] > (1 << bits)) return false;
            first_code[bits] = code;
            next_code[bits] = code;
            first_symbol[bits] = total_symbols;
            offsets[bits] = total_symbols;
            total_symbols += count[bits];
        }
        if (total_symbols == 0) return false;
        symbols.assign(static_cast<std::size_t>(total_symbols), 0);
        for (std::size_t sym = 0; sym < lengths.size(); ++sym) {
            const int len = lengths[sym];
            if (len == 0) continue;
            const int sym_code = next_code[len]++;
            symbols[static_cast<std::size_t>(offsets[len]++)] = static_cast<std::uint16_t>(sym);
            if (len <= kFastBits) {
                const std::uint32_t rev = reverse_bits(static_cast<std::uint32_t>(sym_code), len);
                const std::uint16_t entry = static_cast<std::uint16_t>((sym << 4) | static_cast<std::size_t>(len));
                const std::size_t step = std::size_t{1} << len;
                for (std::size_t idx = rev; idx < kFastSize; idx += step) {
                    fast[idx] = entry;
                }
            }
        }
        return true;
    }

    bool decode(BitReader& br, std::uint16_t& sym_out) const noexcept {
        const std::uint32_t peek = br.peek_bits_padded(kFastBits);
        const std::uint16_t entry = fast[peek];
        if (entry != 0) {
            const int len = entry & 0x0F;
            if (!br.drop_bits(len)) return false;
            sym_out = static_cast<std::uint16_t>(entry >> 4);
            return true;
        }
        int code = 0;
        for (int len = 1; len <= kMaxBits; ++len) {
            std::uint32_t bit{};
            if (!br.read_bits(1, bit)) return false;
            code = (code << 1) | static_cast<int>(bit);
            const int delta = code - first_code[len];
            if (delta >= 0 && delta < count[len]) {
                sym_out = symbols[static_cast<std::size_t>(first_symbol[len] + delta)];
                return true;
            }
        }
        return false;
    }
};

const HuffmanTable& fixed_litlen_table() {
    static const HuffmanTable table = [] {
        std::array<std::uint8_t, 288> lens{};
        for (int i = 0; i <= 143; ++i) lens[static_cast<std::size_t>(i)] = 8;
        for (int i = 144; i <= 255; ++i) lens[static_cast<std::size_t>(i)] = 9;
        for (int i = 256; i <= 279; ++i) lens[static_cast<std::size_t>(i)] = 7;
        for (int i = 280; i <= 287; ++i) lens[static_cast<std::size_t>(i)] = 8;
        HuffmanTable t;
        (void)t.build(lens);
        return t;
    }();
    return table;
}

const HuffmanTable& fixed_dist_table() {
    static const HuffmanTable table = [] {
        std::array<std::uint8_t, 32> lens{};
        lens.fill(5);
        HuffmanTable t;
        (void)t.build(lens);
        return t;
    }();
    return table;
}

bool inflate_huffman_block(BitReader& br, const HuffmanTable& litlen, const HuffmanTable& dist,
                           std::size_t max_output_bytes, std::vector<std::uint8_t>& out) {
    static constexpr std::array<std::uint16_t, 29> kLenBase{
        3, 4, 5, 6, 7, 8, 9, 10, 11, 13, 15, 17, 19, 23, 27, 31,
        35, 43, 51, 59, 67, 83, 99, 115, 131, 163, 195, 227, 258};
    static constexpr std::array<std::uint8_t, 29> kLenExtra{
        0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1, 2, 2, 2, 2,
        3, 3, 3, 3, 4, 4, 4, 4, 5, 5, 5, 5, 0};
    static constexpr std::array<std::uint16_t, 30> kDistBase{
        1, 2, 3, 4, 5, 7, 9, 13, 17, 25, 33, 49, 65, 97, 129, 193,
        257, 385, 513, 769, 1025, 1537, 2049, 3073, 4097, 6145, 8193, 12289, 16385, 24577};
    static constexpr std::array<std::uint8_t, 30> kDistExtra{
        0, 0, 0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 6, 6,
        7, 7, 8, 8, 9, 9, 10, 10, 11, 11, 12, 12, 13, 13};

    for (;;) {
        std::uint16_t sym{};
        if (!litlen.decode(br, sym)) return false;
        if (sym < 256) {
            if (out.size() >= max_output_bytes) return false;
            out.push_back(static_cast<std::uint8_t>(sym));
        } else if (sym == 256) {
            return true;
        } else {
            const int len_idx = static_cast<int>(sym) - 257;
            if (len_idx < 0 || len_idx >= 29) return false;
            std::uint32_t extra{};
            if (!br.read_bits(kLenExtra[static_cast<std::size_t>(len_idx)], extra)) return false;
            const std::size_t length = static_cast<std::size_t>(kLenBase[static_cast<std::size_t>(len_idx)]) + extra;

            std::uint16_t dist_sym{};
            if (!dist.decode(br, dist_sym) || dist_sym >= 30) return false;
            std::uint32_t dist_extra{};
            if (!br.read_bits(kDistExtra[static_cast<std::size_t>(dist_sym)], dist_extra)) return false;
            const std::size_t distance = static_cast<std::size_t>(kDistBase[static_cast<std::size_t>(dist_sym)]) + dist_extra;
            if (distance == 0 || distance > out.size() || out.size() + length > max_output_bytes) return false;

            const std::size_t start = out.size();
            out.resize(start + length);
            for (std::size_t i = 0; i < length; ++i) {
                out[start + i] = out[start + i - distance];
            }
        }
    }
}

bool read_file_bytes(const std::filesystem::path& path, std::size_t max_bytes, std::vector<std::uint8_t>& out) {
    std::error_code ec;
    const auto sz = std::filesystem::file_size(path, ec);
    if (ec || sz == 0 || sz > max_bytes) return false;
    std::ifstream in(path, std::ios::binary);
    if (!in) return false;
    out.resize(static_cast<std::size_t>(sz));
    return static_cast<bool>(in.read(reinterpret_cast<char*>(out.data()), static_cast<std::streamsize>(sz)));
}

bool should_skip_ba2(const std::filesystem::path& file_path) {
    const auto name = to_lower_ascii(file_path.filename().string());
    // Skip non-terrain packs to keep scanning fast and avoid 60 GB UltraHighResolution archives.
    if (name.find("ultrahighresolution") != std::string::npos) return true;
    if (name.find(" - voices") != std::string::npos) return true;
    if (name.find(" - sounds") != std::string::npos) return true;
    if (name.find(" - animations") != std::string::npos) return true;
    return false;
}

}  // namespace

std::string normalize_data_path(std::string_view path) {
    std::string out;
    out.reserve(path.size());
    for (const unsigned char c : path) {
        if (c == '/' || c == '\\') {
            if (!out.empty() && out.back() != '\\') out.push_back('\\');
        } else if (c >= 'A' && c <= 'Z') {
            out.push_back(static_cast<char>(c + 32));
        } else {
            out.push_back(static_cast<char>(c));
        }
    }
    return out;
}

std::optional<WorldLodSettings> parse_world_lod(std::span<const std::uint8_t> bytes) {
    if (bytes.size() != 16) return std::nullopt;
    WorldLodSettings lod{};
    lod.x0 = read_i16(bytes.data());
    lod.y0 = read_i16(bytes.data() + 2);
    lod.stride = read_i32(bytes.data() + 4);
    lod.min_level = read_i32(bytes.data() + 8);
    lod.max_level = read_i32(bytes.data() + 12);
    if (!lod.valid()) return std::nullopt;
    return lod;
}

bool parse_terrain_tile_path(std::string_view relative_path, TerrainTileCoord& out, bool& is_normal) {
    std::string clean;
    clean.reserve(relative_path.size());
    for (const char c : relative_path) {
        if (c == '/' || c == '\\') {
            if (!clean.empty() && clean.back() != '\\') clean.push_back('\\');
        } else {
            clean.push_back(c);
        }
    }
    const auto lower = to_lower_ascii(clean);
    constexpr std::string_view prefix = "textures\\terrain\\";
    if (!lower.starts_with(prefix) || !lower.ends_with(".dds")) return false;

    const std::size_t world_start = prefix.size();
    const std::size_t slash = clean.find('\\', world_start);
    if (slash == std::string::npos || slash == world_start) return false;
    if (clean.find('\\', slash + 1) != std::string::npos) return false;

    const std::string_view world = std::string_view{clean}.substr(world_start, slash - world_start);
    const std::string_view file = std::string_view{clean}.substr(slash + 1);
    if (file.size() <= 4) return false;
    std::string_view stem = file.substr(0, file.size() - 4);
    const std::string lower_stem = to_lower_ascii(stem);

    is_normal = false;
    if (lower_stem.ends_with("_msn")) {
        is_normal = true;
        stem = stem.substr(0, stem.size() - 4);
    } else if (lower_stem.ends_with("_n")) {
        is_normal = true;
        stem = stem.substr(0, stem.size() - 2);
    }

    // Format: <World>.<Level>.<X>.<Y>
    const std::size_t dot1 = stem.find('.');
    if (dot1 == std::string_view::npos) return false;
    const std::size_t dot2 = stem.find('.', dot1 + 1);
    if (dot2 == std::string_view::npos) return false;
    const std::size_t dot3 = stem.find('.', dot2 + 1);
    if (dot3 == std::string_view::npos || stem.find('.', dot3 + 1) != std::string_view::npos) return false;

    const std::string_view file_world = stem.substr(0, dot1);
    if (to_lower_ascii(file_world) != to_lower_ascii(world)) return false;

    int level{}, x{}, y{};
    if (!parse_int_strict(stem.substr(dot1 + 1, dot2 - dot1 - 1), level)) return false;
    if (level != 4 && level != 8 && level != 16 && level != 32) return false;
    if (!parse_int_strict(stem.substr(dot2 + 1, dot3 - dot2 - 1), x)) return false;
    if (!parse_int_strict(stem.substr(dot3 + 1), y)) return false;
    if (std::abs(x) > 1024 || std::abs(y) > 1024) return false;

    out.world_editor_id = std::string{world};
    out.level = level;
    out.x = x;
    out.y = y;
    return true;
}

bool zlib_inflate(std::span<const std::uint8_t> compressed, std::size_t max_output_bytes,
                  std::vector<std::uint8_t>& out) {
    out.clear();
    if (compressed.size() < 6) return false;
    const std::uint8_t cmf = compressed[0];
    const std::uint8_t flg = compressed[1];
    if ((cmf & 0x0FU) != 8U || (cmf >> 4) > 7U) return false;
    if (((static_cast<std::uint32_t>(cmf) << 8) + flg) % 31U != 0U) return false;
    if ((flg & 0x20U) != 0U) return false;  // Preset dictionary not supported in BA2.

    BitReader br{compressed.subspan(2)};
    bool final_block = false;
    while (!final_block) {
        std::uint32_t bfinal{}, btype{};
        if (!br.read_bits(1, bfinal) || !br.read_bits(2, btype)) return false;
        final_block = (bfinal != 0U);
        if (btype == 0U) {
            std::array<std::uint8_t, 4> hdr{};
            if (!br.read_aligned_bytes(hdr.data(), hdr.size())) return false;
            const std::uint16_t len = read_u16(hdr.data());
            const std::uint16_t nlen = read_u16(hdr.data() + 2);
            if (static_cast<std::uint16_t>(len ^ 0xFFFFU) != nlen) return false;
            if (out.size() + len > max_output_bytes) return false;
            const std::size_t start = out.size();
            out.resize(start + len);
            if (len > 0 && !br.read_aligned_bytes(out.data() + start, len)) return false;
        } else if (btype == 1U) {
            if (!inflate_huffman_block(br, fixed_litlen_table(), fixed_dist_table(), max_output_bytes, out)) {
                return false;
            }
        } else if (btype == 2U) {
            std::uint32_t hlit{}, hdist{}, hclen{};
            if (!br.read_bits(5, hlit) || !br.read_bits(5, hdist) || !br.read_bits(4, hclen)) return false;
            hlit += 257U;
            hdist += 1U;
            hclen += 4U;
            if (hlit > 286U || hdist > 30U) return false;

            static constexpr std::array<std::uint8_t, 19> kOrder{
                16, 17, 18, 0, 8, 7, 9, 6, 10, 5, 11, 4, 12, 3, 13, 2, 14, 1, 15};
            std::array<std::uint8_t, 19> cl_lens{};
            for (std::uint32_t i = 0; i < hclen; ++i) {
                std::uint32_t v{};
                if (!br.read_bits(3, v)) return false;
                cl_lens[kOrder[i]] = static_cast<std::uint8_t>(v);
            }
            HuffmanTable cl_table;
            if (!cl_table.build(cl_lens)) return false;

            std::vector<std::uint8_t> lengths(hlit + hdist, 0);
            std::size_t idx = 0;
            while (idx < lengths.size()) {
                std::uint16_t sym{};
                if (!cl_table.decode(br, sym)) return false;
                if (sym < 16U) {
                    lengths[idx++] = static_cast<std::uint8_t>(sym);
                } else if (sym == 16U) {
                    if (idx == 0) return false;
                    std::uint32_t rep{};
                    if (!br.read_bits(2, rep)) return false;
                    rep += 3U;
                    const std::uint8_t prev = lengths[idx - 1];
                    if (idx + rep > lengths.size()) return false;
                    while (rep--) lengths[idx++] = prev;
                } else if (sym == 17U) {
                    std::uint32_t rep{};
                    if (!br.read_bits(3, rep)) return false;
                    rep += 3U;
                    if (idx + rep > lengths.size()) return false;
                    idx += rep;
                } else if (sym == 18U) {
                    std::uint32_t rep{};
                    if (!br.read_bits(7, rep)) return false;
                    rep += 11U;
                    if (idx + rep > lengths.size()) return false;
                    idx += rep;
                } else {
                    return false;
                }
            }
            HuffmanTable litlen_table;
            HuffmanTable dist_table;
            if (!litlen_table.build(std::span<const std::uint8_t>{lengths.data(), hlit})) return false;
            // RFC 1951 permits an all-zero distance tree when no back-references exist.
            const auto dist_span = std::span<const std::uint8_t>{lengths.data() + hlit, hdist};
            const bool any_dist = std::any_of(dist_span.begin(), dist_span.end(), [](std::uint8_t v) { return v != 0; });
            if (any_dist && !dist_table.build(dist_span)) return false;
            if (!inflate_huffman_block(br, litlen_table, dist_table, max_output_bytes, out)) return false;
        } else {
            return false;
        }
    }
    return true;
}

std::optional<TextureMip0> parse_dds_mip0(std::span<const std::uint8_t> dds_bytes) {
    if (dds_bytes.size() < 128) return std::nullopt;
    if (std::memcmp(dds_bytes.data(), "DDS ", 4) != 0) return std::nullopt;
    const std::uint32_t hdr_size = read_u32(dds_bytes.data() + 4);
    const std::uint32_t height = read_u32(dds_bytes.data() + 12);
    const std::uint32_t width = read_u32(dds_bytes.data() + 16);
    if (hdr_size != 124 || width == 0 || height == 0 || width > 4096 || height > 4096) return std::nullopt;

    const std::uint32_t pf_flags = read_u32(dds_bytes.data() + 80);
    const std::uint32_t fourcc = read_u32(dds_bytes.data() + 84);
    const std::uint32_t rgb_bits = read_u32(dds_bytes.data() + 88);
    const std::uint32_t r_mask = read_u32(dds_bytes.data() + 92);
    const std::uint32_t b_mask = read_u32(dds_bytes.data() + 100);

    std::size_t data_offset = 128;
    std::uint8_t dxgi_format = 0;

    constexpr std::uint32_t kDdpfFourcc = 0x4U;
    constexpr std::uint32_t kDdpfRgb = 0x40U;
    const auto make_fourcc = [](char a, char b, char c, char d) constexpr noexcept {
        return static_cast<std::uint32_t>(static_cast<std::uint8_t>(a))
            | (static_cast<std::uint32_t>(static_cast<std::uint8_t>(b)) << 8)
            | (static_cast<std::uint32_t>(static_cast<std::uint8_t>(c)) << 16)
            | (static_cast<std::uint32_t>(static_cast<std::uint8_t>(d)) << 24);
    };

    if ((pf_flags & kDdpfFourcc) != 0U) {
        if (fourcc == make_fourcc('D', 'X', 'T', '1')) {
            dxgi_format = 71;  // BC1_UNORM
        } else if (fourcc == make_fourcc('D', 'X', 'T', '3')) {
            dxgi_format = 74;  // BC2_UNORM
        } else if (fourcc == make_fourcc('D', 'X', 'T', '5')) {
            dxgi_format = 77;  // BC3_UNORM
        } else if (fourcc == make_fourcc('A', 'T', 'I', '1') || fourcc == make_fourcc('B', 'C', '4', 'U')) {
            dxgi_format = 80;  // BC4_UNORM
        } else if (fourcc == make_fourcc('A', 'T', 'I', '2') || fourcc == make_fourcc('B', 'C', '5', 'U')) {
            dxgi_format = 83;  // BC5_UNORM
        } else if (fourcc == make_fourcc('D', 'X', '1', '0')) {
            if (dds_bytes.size() < 148) return std::nullopt;
            const std::uint32_t fmt = read_u32(dds_bytes.data() + 128);
            if (fmt == 0 || fmt > 255) return std::nullopt;
            dxgi_format = static_cast<std::uint8_t>(fmt);
            data_offset = 148;
        } else {
            return std::nullopt;
        }
    } else if ((pf_flags & kDdpfRgb) != 0U && rgb_bits == 32U) {
        if (r_mask == 0x000000FFU && b_mask == 0x00FF0000U) {
            dxgi_format = 28;  // R8G8B8A8_UNORM
        } else if (r_mask == 0x00FF0000U && b_mask == 0x000000FFU) {
            dxgi_format = 87;  // B8G8R8A8_UNORM
        } else {
            return std::nullopt;
        }
    } else {
        return std::nullopt;
    }

    std::size_t mip0_bytes = 0;
    const std::size_t bx = (static_cast<std::size_t>(width) + 3U) / 4U;
    const std::size_t by = (static_cast<std::size_t>(height) + 3U) / 4U;
    switch (dxgi_format) {
        case 71: case 72: case 80: case 81:
            mip0_bytes = bx * by * 8U;
            break;
        case 74: case 75: case 77: case 78: case 83: case 84:
            mip0_bytes = bx * by * 16U;
            break;
        case 28: case 29: case 87: case 88: case 91:
            mip0_bytes = static_cast<std::size_t>(width) * static_cast<std::size_t>(height) * 4U;
            break;
        default:
            return std::nullopt;
    }
    if (data_offset + mip0_bytes > dds_bytes.size()) return std::nullopt;

    TextureMip0 tex{};
    tex.width = static_cast<std::uint16_t>(width);
    tex.height = static_cast<std::uint16_t>(height);
    tex.dxgi_format = dxgi_format;
    tex.data.assign(dds_bytes.begin() + static_cast<std::ptrdiff_t>(data_offset),
                    dds_bytes.begin() + static_cast<std::ptrdiff_t>(data_offset + mip0_bytes));
    return tex;
}

bool Ba2Archive::open(const std::filesystem::path& path) {
    open_ = false;
    path_ = path;
    names_.clear();
    by_name_.clear();
    general_entries_.clear();
    dx10_entries_.clear();

    std::ifstream in(path, std::ios::binary);
    if (!in) return false;

    std::array<std::uint8_t, 24> hdr{};
    if (!in.read(reinterpret_cast<char*>(hdr.data()), static_cast<std::streamsize>(hdr.size()))) return false;
    if (std::memcmp(hdr.data(), "BTDX", 4) != 0) return false;

    version_ = read_u32(hdr.data() + 4);
    if (version_ != 1U && version_ != 7U && version_ != 8U) return false;

    if (std::memcmp(hdr.data() + 8, "GNRL", 4) == 0) {
        is_dx10_ = false;
    } else if (std::memcmp(hdr.data() + 8, "DX10", 4) == 0) {
        is_dx10_ = true;
    } else {
        return false;
    }

    const std::uint32_t file_count = read_u32(hdr.data() + 12);
    const std::uint64_t string_table_offset = read_u64(hdr.data() + 16);
    if (file_count > kMaxArchiveEntries || string_table_offset < 24U) return false;

    if (!is_dx10_) {
        general_entries_.resize(file_count);
        std::array<std::uint8_t, 36> rec{};
        for (std::uint32_t i = 0; i < file_count; ++i) {
            if (!in.read(reinterpret_cast<char*>(rec.data()), static_cast<std::streamsize>(rec.size()))) return false;
            general_entries_[i].offset = read_u64(rec.data() + 16);
            general_entries_[i].packed_size = read_u32(rec.data() + 24);
            general_entries_[i].unpacked_size = read_u32(rec.data() + 28);
        }
    } else {
        dx10_entries_.resize(file_count);
        std::array<std::uint8_t, 24> tex_hdr{};
        std::array<std::uint8_t, 24> chunk_hdr{};
        for (std::uint32_t i = 0; i < file_count; ++i) {
            if (!in.read(reinterpret_cast<char*>(tex_hdr.data()), static_cast<std::streamsize>(tex_hdr.size()))) {
                return false;
            }
            const std::uint8_t num_chunks = tex_hdr[13];
            const std::uint16_t chunk_hdr_size = read_u16(tex_hdr.data() + 14);
            if (chunk_hdr_size < 24U) return false;
            auto& entry = dx10_entries_[i];
            entry.height = read_u16(tex_hdr.data() + 16);
            entry.width = read_u16(tex_hdr.data() + 18);
            entry.num_mips = tex_hdr[20];
            entry.dxgi_format = tex_hdr[21];
            entry.is_cubemap = read_u16(tex_hdr.data() + 22);
            for (std::uint8_t c = 0; c < num_chunks; ++c) {
                if (!in.read(reinterpret_cast<char*>(chunk_hdr.data()), static_cast<std::streamsize>(chunk_hdr.size()))) {
                    return false;
                }
                if (chunk_hdr_size > 24U) {
                    in.seekg(static_cast<std::streamoff>(chunk_hdr_size - 24U), std::ios::cur);
                }
                if (c == 0U) {
                    entry.chunk0.offset = read_u64(chunk_hdr.data());
                    entry.chunk0.packed_size = read_u32(chunk_hdr.data() + 8);
                    entry.chunk0.unpacked_size = read_u32(chunk_hdr.data() + 12);
                    entry.chunk0.start_mip = read_u16(chunk_hdr.data() + 16);
                    entry.chunk0.end_mip = read_u16(chunk_hdr.data() + 18);
                    entry.has_chunk0 = true;
                }
            }
        }
    }

    in.seekg(static_cast<std::streamoff>(string_table_offset), std::ios::beg);
    if (!in) return false;

    names_.reserve(file_count);
    by_name_.reserve(file_count);
    for (std::uint32_t i = 0; i < file_count; ++i) {
        std::array<std::uint8_t, 2> len_buf{};
        if (!in.read(reinterpret_cast<char*>(len_buf.data()), 2)) return false;
        const std::uint16_t len = read_u16(len_buf.data());
        if (len > kMaxNameLen) return false;
        std::string name(len, '\0');
        if (len > 0 && !in.read(name.data(), static_cast<std::streamsize>(len))) return false;
        const auto norm = normalize_data_path(name);
        by_name_.emplace(norm, static_cast<std::size_t>(i));
        names_.push_back(std::move(name));
    }

    open_ = true;
    return true;
}

bool Ba2Archive::extract_general(std::string_view normalized_path, std::vector<std::uint8_t>& out) const {
    if (!open_ || is_dx10_) return false;
    const auto it = by_name_.find(std::string{normalized_path});
    if (it == by_name_.end()) return false;
    const auto& entry = general_entries_[it->second];
    const std::size_t read_size = entry.packed_size ? entry.packed_size : entry.unpacked_size;
    if (read_size == 0 || read_size > kMaxGeneralBytes || entry.unpacked_size > kMaxGeneralBytes) return false;

    std::ifstream in(path_, std::ios::binary);
    if (!in) return false;
    in.seekg(static_cast<std::streamoff>(entry.offset), std::ios::beg);
    if (!in) return false;

    std::vector<std::uint8_t> raw(read_size);
    if (!in.read(reinterpret_cast<char*>(raw.data()), static_cast<std::streamsize>(read_size))) return false;

    if (entry.packed_size != 0U) {
        if (!zlib_inflate(raw, entry.unpacked_size ? entry.unpacked_size : kMaxGeneralBytes, out)) return false;
        return entry.unpacked_size == 0U || out.size() == entry.unpacked_size;
    }
    out = std::move(raw);
    return true;
}

bool Ba2Archive::extract_dx10_mip0(std::string_view normalized_path, TextureMip0& out) const {
    if (!open_ || !is_dx10_) return false;
    const auto it = by_name_.find(std::string{normalized_path});
    if (it == by_name_.end()) return false;
    const auto& entry = dx10_entries_[it->second];
    if (!entry.has_chunk0 || entry.width == 0 || entry.height == 0 || entry.chunk0.start_mip != 0U) return false;
    const std::size_t read_size = entry.chunk0.packed_size ? entry.chunk0.packed_size : entry.chunk0.unpacked_size;
    if (read_size == 0 || read_size > kMaxTextureBytes || entry.chunk0.unpacked_size > kMaxTextureBytes) return false;

    std::ifstream in(path_, std::ios::binary);
    if (!in) return false;
    in.seekg(static_cast<std::streamoff>(entry.chunk0.offset), std::ios::beg);
    if (!in) return false;

    std::vector<std::uint8_t> raw(read_size);
    if (!in.read(reinterpret_cast<char*>(raw.data()), static_cast<std::streamsize>(read_size))) return false;

    out.width = entry.width;
    out.height = entry.height;
    out.dxgi_format = entry.dxgi_format;
    if (entry.chunk0.packed_size != 0U) {
        if (!zlib_inflate(raw, entry.chunk0.unpacked_size ? entry.chunk0.unpacked_size : kMaxTextureBytes, out.data)) {
            return false;
        }
        return entry.chunk0.unpacked_size == 0U || out.data.size() == entry.chunk0.unpacked_size;
    }
    out.data = std::move(raw);
    return true;
}

bool DataArchiveIndex::scan(const std::filesystem::path& data_dir) {
    data_dir_ = data_dir;
    archives_.clear();
    lods_.clear();
    world_names_.clear();
    albedo_sources_.clear();
    normal_msn_sources_.clear();
    normal_n_sources_.clear();
    tiles_by_world_.clear();

    std::error_code ec;
    if (!std::filesystem::is_directory(data_dir, ec)) return false;

    // 1. Scan BA2 archives first (deterministic alphabetical order; loose files override below).
    std::vector<std::filesystem::path> ba2_paths;
    for (const auto& entry : std::filesystem::directory_iterator(data_dir, ec)) {
        if (!entry.is_regular_file(ec)) continue;
        const auto ext = to_lower_ascii(entry.path().extension().string());
        if (ext == ".ba2" && !should_skip_ba2(entry.path())) {
            ba2_paths.push_back(entry.path());
        }
    }
    std::sort(ba2_paths.begin(), ba2_paths.end());

    for (const auto& ba2_path : ba2_paths) {
        Ba2Archive archive;
        if (!archive.open(ba2_path)) continue;
        const std::size_t archive_idx = archives_.size();
        const bool is_dx10 = archive.is_dx10();

        std::vector<std::pair<std::string, std::string>> lod_keys;
        struct PendingTile {
            TerrainTileCoord coord;
            bool is_normal{};
            bool is_msn{};
            std::string norm_key;
        };
        std::vector<PendingTile> pending_tiles;

        for (const auto& raw_name : archive.names()) {
            const auto norm = normalize_data_path(raw_name);
            if (!is_dx10) {
                if (norm.starts_with("lodsettings\\") && norm.ends_with(".lod") &&
                    norm.find('\\', 12) == std::string::npos) {
                    const auto stem = raw_name.substr(12, raw_name.size() - 16);
                    lod_keys.emplace_back(stem, norm);
                }
            } else {
                TerrainTileCoord coord;
                bool is_normal = false;
                if (parse_terrain_tile_path(raw_name, coord, is_normal)) {
                    const bool is_msn = norm.ends_with("_msn.dds");
                    pending_tiles.push_back({std::move(coord), is_normal, is_msn, norm});
                }
            }
        }

        if (lod_keys.empty() && pending_tiles.empty()) continue;
        archives_.push_back(std::move(archive));

        for (const auto& [stem, norm_key] : lod_keys) {
            std::vector<std::uint8_t> lod_bytes;
            if (archives_[archive_idx].extract_general(norm_key, lod_bytes)) {
                if (const auto parsed = parse_world_lod(lod_bytes)) {
                    const auto lower_world = to_lower_ascii(stem);
                    lods_[lower_world] = {stem, *parsed};
                    world_names_.try_emplace(lower_world, stem);
                }
            }
        }
        for (const auto& pt : pending_tiles) {
            const auto lower_world = to_lower_ascii(pt.coord.world_editor_id);
            world_names_.try_emplace(lower_world, pt.coord.world_editor_id);
            const auto key = tile_map_key(lower_world, pt.coord.level, pt.coord.x, pt.coord.y);
            Source src{false, {}, archive_idx, pt.norm_key};
            if (!pt.is_normal) {
                albedo_sources_[key] = std::move(src);
            } else if (pt.is_msn) {
                normal_msn_sources_[key] = std::move(src);
            } else {
                normal_n_sources_[key] = std::move(src);
            }
        }
    }

    // 2. Scan loose LODSettings\*.lod (overrides archives).
    const auto lod_dir = data_dir / "LODSettings";
    if (std::filesystem::is_directory(lod_dir, ec)) {
        for (const auto& entry : std::filesystem::directory_iterator(lod_dir, ec)) {
            if (!entry.is_regular_file(ec)) continue;
            if (to_lower_ascii(entry.path().extension().string()) != ".lod") continue;
            std::vector<std::uint8_t> lod_bytes;
            if (read_file_bytes(entry.path(), 64, lod_bytes)) {
                if (const auto parsed = parse_world_lod(lod_bytes)) {
                    const auto stem = entry.path().stem().string();
                    const auto lower_world = to_lower_ascii(stem);
                    lods_[lower_world] = {stem, *parsed};
                    world_names_[lower_world] = stem;
                }
            }
        }
    }

    // 3. Scan loose Textures\Terrain\<World>\*.dds (overrides archives).
    const auto terrain_dir = data_dir / "Textures" / "Terrain";
    if (std::filesystem::is_directory(terrain_dir, ec)) {
        for (const auto& world_entry : std::filesystem::directory_iterator(terrain_dir, ec)) {
            if (!world_entry.is_directory(ec)) continue;
            const auto world_folder = world_entry.path().filename().string();
            for (const auto& file_entry : std::filesystem::directory_iterator(world_entry.path(), ec)) {
                if (!file_entry.is_regular_file(ec)) continue;
                const auto rel = "Textures\\Terrain\\" + world_folder + "\\" + file_entry.path().filename().string();
                TerrainTileCoord coord;
                bool is_normal = false;
                if (!parse_terrain_tile_path(rel, coord, is_normal)) continue;
                const auto lower_world = to_lower_ascii(coord.world_editor_id);
                world_names_.try_emplace(lower_world, coord.world_editor_id);
                const auto key = tile_map_key(lower_world, coord.level, coord.x, coord.y);
                const auto lower_rel = to_lower_ascii(rel);
                Source src{true, file_entry.path(), 0, {}};
                if (!is_normal) {
                    albedo_sources_[key] = std::move(src);
                } else if (lower_rel.ends_with("_msn.dds")) {
                    normal_msn_sources_[key] = std::move(src);
                } else {
                    normal_n_sources_[key] = std::move(src);
                }
            }
        }
    }

    // 4. Build sorted per-world tile lists (coarse-to-fine: 32 -> 16 -> 8 -> 4, then x, y).
    for (const auto& [key, src] : albedo_sources_) {
        (void)src;
        const std::size_t p1 = key.find('|');
        const std::size_t p2 = key.find('|', p1 + 1);
        const std::size_t p3 = key.find('|', p2 + 1);
        if (p1 == std::string::npos || p2 == std::string::npos || p3 == std::string::npos) continue;
        const auto lower_world = key.substr(0, p1);
        int level{}, x{}, y{};
        if (!parse_int_strict(std::string_view{key}.substr(p1 + 1, p2 - p1 - 1), level)) continue;
        if (!parse_int_strict(std::string_view{key}.substr(p2 + 1, p3 - p2 - 1), x)) continue;
        if (!parse_int_strict(std::string_view{key}.substr(p3 + 1), y)) continue;
        const auto name_it = world_names_.find(lower_world);
        const std::string canonical = name_it != world_names_.end() ? name_it->second : lower_world;
        tiles_by_world_[lower_world].push_back({canonical, level, x, y});
    }
    for (auto& [lower_world, list] : tiles_by_world_) {
        (void)lower_world;
        std::sort(list.begin(), list.end(), [](const TerrainTileCoord& a, const TerrainTileCoord& b) {
            if (a.level != b.level) return a.level > b.level;
            if (a.x != b.x) return a.x < b.x;
            return a.y < b.y;
        });
    }

    return true;
}

std::optional<WorldLodSettings> DataArchiveIndex::find_lod(std::string_view editor_id) const {
    const auto it = lods_.find(to_lower_ascii(editor_id));
    if (it == lods_.end()) return std::nullopt;
    return it->second.second;
}

std::vector<std::pair<std::string, WorldLodSettings>> DataArchiveIndex::list_lods() const {
    std::vector<std::pair<std::string, WorldLodSettings>> out;
    out.reserve(lods_.size());
    for (const auto& [k, v] : lods_) {
        (void)k;
        out.push_back(v);
    }
    std::sort(out.begin(), out.end(), [](const auto& a, const auto& b) { return a.first < b.first; });
    return out;
}

std::vector<std::string> DataArchiveIndex::list_worlds() const {
    std::vector<std::string> out;
    out.reserve(tiles_by_world_.size());
    for (const auto& [lower, list] : tiles_by_world_) {
        if (list.empty()) continue;
        const auto it = world_names_.find(lower);
        out.push_back(it != world_names_.end() ? it->second : lower);
    }
    std::sort(out.begin(), out.end());
    return out;
}

std::vector<TerrainTileCoord> DataArchiveIndex::list_tiles(std::string_view editor_id) const {
    const auto it = tiles_by_world_.find(to_lower_ascii(editor_id));
    if (it == tiles_by_world_.end()) return {};
    return it->second;
}

bool DataArchiveIndex::read_texture_source(const Source& source, TextureMip0& out) const {
    if (source.loose) {
        std::vector<std::uint8_t> bytes;
        if (!read_file_bytes(source.loose_path, kMaxTextureBytes, bytes)) return false;
        auto parsed = parse_dds_mip0(bytes);
        if (!parsed) return false;
        out = std::move(*parsed);
        return true;
    }
    if (source.archive_index >= archives_.size()) return false;
    return archives_[source.archive_index].extract_dx10_mip0(source.archive_key, out);
}

bool DataArchiveIndex::read_general_source(const Source& source, std::vector<std::uint8_t>& out) const {
    if (source.loose) {
        return read_file_bytes(source.loose_path, kMaxGeneralBytes, out);
    }
    if (source.archive_index >= archives_.size()) return false;
    return archives_[source.archive_index].extract_general(source.archive_key, out);
}

bool DataArchiveIndex::read_tile(std::string_view editor_id, int level, int x, int y,
                                 TextureMip0& albedo, std::optional<TextureMip0>& normal) const {
    normal.reset();
    const auto lower_world = to_lower_ascii(editor_id);
    const auto key = tile_map_key(lower_world, level, x, y);
    const auto alb_it = albedo_sources_.find(key);
    if (alb_it == albedo_sources_.end()) return false;
    if (!read_texture_source(alb_it->second, albedo)) return false;

    const auto msn_it = normal_msn_sources_.find(key);
    if (msn_it != normal_msn_sources_.end()) {
        TextureMip0 n;
        if (read_texture_source(msn_it->second, n)) {
            normal = std::move(n);
            return true;
        }
    }
    const auto n_it = normal_n_sources_.find(key);
    if (n_it != normal_n_sources_.end()) {
        TextureMip0 n;
        if (read_texture_source(n_it->second, n)) {
            normal = std::move(n);
        }
    }
    return true;
}

}  // namespace synth::features::bgl
