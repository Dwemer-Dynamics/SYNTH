// Engine-free Fallout 4 ESM/ESP/ESL binary reader for NAVI.NVMI, NAVM.NVNM, and REFR.XTEL.
// Verified against Fallout 4 record version 15 layouts and NavmeshReader.php.
#include "features/bgl/NavmeshLinks.h"

#include "features/bgl/Fo4Ba2Reader.h"

#include <algorithm>
#include <cmath>
#include <cstring>
#include <fstream>
#include <limits>
#include <span>

namespace synth::features::bgl {

namespace {

constexpr std::uint32_t kDeletedFlag = 0x00000020U;
constexpr std::uint32_t kLightFlag = 0x00000200U;
constexpr std::uint32_t kCompressedFlag = 0x00040000U;
constexpr std::uint32_t kFo4NavVersion = 15U;

[[nodiscard]] std::uint16_t read_u16(const std::uint8_t* p) noexcept {
    return static_cast<std::uint16_t>(p[0]) | (static_cast<std::uint16_t>(p[1]) << 8);
}

[[nodiscard]] std::uint32_t read_u32(const std::uint8_t* p) noexcept {
    return static_cast<std::uint32_t>(p[0])
        | (static_cast<std::uint32_t>(p[1]) << 8)
        | (static_cast<std::uint32_t>(p[2]) << 16)
        | (static_cast<std::uint32_t>(p[3]) << 24);
}

[[nodiscard]] float read_f32(const std::uint8_t* p) noexcept {
    float value{};
    std::memcpy(&value, p, sizeof(value));
    return value;
}

[[nodiscard]] bool tag_equals(const std::uint8_t* p, const char (&sig)[5]) noexcept {
    return p[0] == static_cast<std::uint8_t>(sig[0])
        && p[1] == static_cast<std::uint8_t>(sig[1])
        && p[2] == static_cast<std::uint8_t>(sig[2])
        && p[3] == static_cast<std::uint8_t>(sig[3]);
}

[[nodiscard]] bool is_stopped(const std::atomic_bool* stop) noexcept {
    return stop != nullptr && stop->load(std::memory_order_acquire);
}

struct OwnerSlot final {
    std::uint32_t plugin_index{};
    bool light{};
    bool valid{};
};

struct PluginReader final {
    const std::unordered_map<std::string, std::pair<std::uint32_t, bool>>& loaded_plugins;
    std::vector<OwnerSlot> masters;
    OwnerSlot self{};
    NavmeshLinks::Result& result;
    const std::atomic_bool* stop{};

    [[nodiscard]] bool resolve_form(std::uint32_t raw_id, std::uint64_t& out_key) const noexcept {
        const std::uint32_t local = raw_id & 0x00FFFFFFU;
        if (local == 0U) return false;
        const std::uint32_t index = raw_id >> 24;
        const OwnerSlot owner = (index < masters.size()) ? masters[index] : self;
        if (!owner.valid) return false;
        if (owner.light && local > 0x00000FFFU) return false;
        out_key = pack_form_key(owner.plugin_index, local);
        return true;
    }

    [[nodiscard]] bool read_frame(std::span<const std::uint8_t> data, std::size_t offset,
                                  std::uint64_t& out_frame, bool& out_interior) const noexcept {
        if (offset + 12U > data.size()) return false;
        const std::uint32_t world = read_u32(data.data() + offset + 4U);
        const std::uint32_t cell = read_u32(data.data() + offset + 8U);
        const std::uint32_t parent_raw = (world != 0U) ? world : cell;
        if (!resolve_form(parent_raw, out_frame)) return false;
        out_interior = (world == 0U);
        return true;
    }

    [[nodiscard]] bool read_links_list(std::span<const std::uint8_t> data, std::size_t& offset,
                                       std::size_t stride, std::size_t id_offset,
                                       std::uint64_t exclude_key,
                                       std::vector<std::uint64_t>* out_links) const {
        if (offset + 4U > data.size()) return false;
        const std::uint32_t count = read_u32(data.data() + offset);
        offset += 4U;
        if (count > NavmeshLinks::kMaxListEntries) return false;
        const std::size_t bytes_needed = static_cast<std::size_t>(count) * stride;
        if (bytes_needed > data.size() - offset) return false;
        if (out_links != nullptr) {
            out_links->reserve(out_links->size() + count);
            for (std::uint32_t i = 0; i < count; ++i) {
                const std::uint32_t raw_id = read_u32(data.data() + offset + static_cast<std::size_t>(i) * stride + id_offset);
                std::uint64_t key{};
                if (resolve_form(raw_id, key) && key != exclude_key) {
                    if (std::find(out_links->begin(), out_links->end(), key) == out_links->end()) {
                        out_links->push_back(key);
                    }
                }
            }
        }
        offset += bytes_needed;
        return true;
    }

    [[nodiscard]] static bool skip_list(std::span<const std::uint8_t> data, std::size_t& offset,
                                        std::size_t stride) noexcept {
        if (offset + 4U > data.size()) return false;
        const std::uint32_t count = read_u32(data.data() + offset);
        offset += 4U;
        const std::size_t remaining = data.size() - offset;
        if (count > remaining / stride) return false;
        offset += static_cast<std::size_t>(count) * stride;
        return true;
    }

    [[nodiscard]] bool parse_nvmi(std::span<const std::uint8_t> data) {
        if (data.size() < 24U) return false;
        std::uint64_t navmesh_key{};
        if (!resolve_form(read_u32(data.data()), navmesh_key)) {
            return true;  // Navmesh belongs to an unloaded master: skip cleanly.
        }
        const float x = read_f32(data.data() + 8U);
        const float y = read_f32(data.data() + 12U);
        const float z = read_f32(data.data() + 16U);
        if (!std::isfinite(x) || !std::isfinite(y) || !std::isfinite(z)) return false;

        std::size_t offset = 24U;
        std::vector<std::uint64_t> first_links;
        if (!read_links_list(data, offset, 4U, 0U, navmesh_key, &first_links)) return false;
        if (!read_links_list(data, offset, 4U, 0U, 0ULL, nullptr)) return false;
        std::vector<std::uint64_t> doors;
        if (!read_links_list(data, offset, 8U, 4U, 0ULL, &doors)) return false;

        if (offset >= data.size()) return false;
        const std::uint8_t extra = data[offset++];
        if (extra > 1U) return false;
        if (extra == 1U) {
            if (data.size() - offset < 24U) return false;
            offset += 24U;
            if (!skip_list(data, offset, 6U)) return false;
            if (!skip_list(data, offset, 12U)) return false;
        }
        if (data.size() - offset != 12U) return false;

        std::uint64_t frame_key{};
        bool interior{};
        if (!read_frame(data, offset, frame_key, interior)) {
            return true;  // Frame belongs to an unloaded master: skip cleanly.
        }

        if (result.navigation.size() >= NavmeshLinks::kMaxNodes && !result.navigation.contains(navmesh_key)) {
            return false;
        }
        NavmeshLinks::NavmeshInfo info;
        info.frame = frame_key;
        info.interior = interior;
        info.x = x;
        info.y = y;
        info.z = z;
        info.links = std::move(first_links);
        info.doors = std::move(doors);
        result.navigation[navmesh_key] = std::move(info);
        return true;
    }

    [[nodiscard]] bool parse_nvnm(std::span<const std::uint8_t> data, std::uint64_t navmesh_key,
                                  std::vector<std::uint64_t>& out_links) const {
        if (data.size() < 16U) return false;
        if (read_u32(data.data()) != kFo4NavVersion) return false;
        std::size_t offset = 16U;
        if (!skip_list(data, offset, 12U)) return false;  // vertices
        if (!skip_list(data, offset, 21U)) return false;  // triangles
        if (!read_links_list(data, offset, 11U, 4U, navmesh_key, &out_links)) return false;
        if (data.size() - offset < 58U) return false;
        return true;
    }

    void process_record(const std::uint8_t* tag, std::uint32_t flags, std::uint32_t raw_id,
                        std::span<const std::uint8_t> raw_body) {
        const bool is_navi = tag_equals(tag, "NAVI");
        const bool is_navm = tag_equals(tag, "NAVM");
        const bool is_refr = tag_equals(tag, "REFR");
        if (!is_navi && !is_navm && !is_refr) return;

        if (raw_body.size() > NavmeshLinks::kMaxStoredRecordBytes) {
            ++result.records_failed;
            return;
        }

        std::uint64_t rec_key{};
        if (is_navm || is_refr) {
            if (!resolve_form(raw_id, rec_key)) return;
        }
        if (is_navm) {
            ++result.navmesh_records;
        }

        const bool erased = (flags & kDeletedFlag) != 0U;
        if (erased) {
            if (is_navm) {
                result.links.erase(rec_key);
                result.deleted.insert(rec_key);
            } else if (is_refr) {
                result.teleports.erase(rec_key);
            }
            return;
        }

        std::vector<std::uint8_t> inflated;
        std::span<const std::uint8_t> body = raw_body;
        if ((flags & kCompressedFlag) != 0U) {
            if (raw_body.size() < 5U) {
                ++result.records_failed;
                return;
            }
            const std::uint32_t expected_size = read_u32(raw_body.data());
            if (expected_size == 0U || expected_size > NavmeshLinks::kMaxInflatedRecordBytes) {
                ++result.records_failed;
                return;
            }
            if (!zlib_inflate(raw_body.subspan(4U), expected_size, inflated) || inflated.size() != expected_size) {
                ++result.records_failed;
                return;
            }
            body = inflated;
        }

        bool has_nav_version = false;
        bool nav_version_ok = false;
        bool has_nvnm = false;
        bool has_xtel = false;
        std::uint64_t xtel_dest{};
        std::vector<std::uint64_t> mesh_links;

        std::size_t offset = 0U;
        bool has_large_size = false;
        std::uint32_t large_size = 0U;

        while (offset < body.size()) {
            if (offset + 6U > body.size()) {
                ++result.records_failed;
                return;
            }
            const std::uint8_t* sub_tag = body.data() + offset;
            const std::uint32_t sub_size = has_large_size ? large_size : static_cast<std::uint32_t>(read_u16(body.data() + offset + 4U));
            offset += 6U;
            if (tag_equals(sub_tag, "XXXX")) {
                if (has_large_size || sub_size != 4U || offset + 4U > body.size()) {
                    ++result.records_failed;
                    return;
                }
                large_size = read_u32(body.data() + offset);
                has_large_size = true;
                offset += 4U;
                continue;
            }
            has_large_size = false;
            if (sub_size > body.size() - offset) {
                ++result.records_failed;
                return;
            }
            const auto sub_data = body.subspan(offset, sub_size);
            offset += sub_size;

            if (is_navi) {
                if (tag_equals(sub_tag, "NVER")) {
                    has_nav_version = true;
                    nav_version_ok = (sub_size == 4U && read_u32(sub_data.data()) == kFo4NavVersion);
                } else if (tag_equals(sub_tag, "NVMI")) {
                    if (!has_nav_version || !nav_version_ok) {
                        ++result.records_failed;
                        return;
                    }
                    if (!parse_nvmi(sub_data)) {
                        ++result.records_failed;
                    }
                }
            } else if (is_navm && tag_equals(sub_tag, "NVNM")) {
                if (!parse_nvnm(sub_data, rec_key, mesh_links)) {
                    ++result.records_failed;
                    return;
                }
                has_nvnm = true;
            } else if (is_refr && tag_equals(sub_tag, "XTEL")) {
                if (sub_size == 36U) {
                    if (resolve_form(read_u32(sub_data.data()), xtel_dest)) {
                        has_xtel = true;
                    }
                }
            }
        }

        if (is_navm && has_nvnm) {
            result.deleted.erase(rec_key);
            result.links[rec_key] = std::move(mesh_links);
        } else if (is_refr) {
            if (has_xtel) {
                result.teleports[rec_key] = xtel_dest;
            } else {
                result.teleports.erase(rec_key);
            }
        }
    }

    bool walk_group(std::span<const std::uint8_t> data, std::size_t offset, std::size_t end, std::size_t depth) {
        if (depth > NavmeshLinks::kMaxGroupDepth) return false;
        while (offset < end) {
            if (is_stopped(stop)) {
                result.stopped = true;
                return true;
            }
            if (offset + 24U > end) return false;
            const std::uint8_t* tag = data.data() + offset;
            const std::uint32_t size = read_u32(data.data() + offset + 4U);
            if (tag_equals(tag, "GRUP")) {
                if (size < 24U || size > end - offset) return false;
                if (!walk_group(data, offset + 24U, offset + size, depth + 1U)) return false;
                if (result.stopped) return true;
                offset += size;
                continue;
            }
            if (size > end - offset - 24U) return false;
            if (tag_equals(tag, "NAVI") || tag_equals(tag, "NAVM") || tag_equals(tag, "REFR")) {
                const std::uint32_t flags = read_u32(data.data() + offset + 8U);
                const std::uint32_t raw_id = read_u32(data.data() + offset + 12U);
                process_record(tag, flags, raw_id, data.subspan(offset + 24U, size));
            }
            offset += 24U + size;
        }
        return true;
    }
};

bool read_plugin_file(const NavmeshLinks::Plugin& plugin,
                      std::uint32_t plugin_index,
                      std::unordered_map<std::string, std::pair<std::uint32_t, bool>>& loaded_plugins,
                      NavmeshLinks::Result& result,
                      const std::atomic_bool* stop) {
    std::error_code ec;
    const auto file_size = std::filesystem::file_size(plugin.path, ec);
    if (ec || file_size < 24U || file_size > NavmeshLinks::kMaxFileBytes) {
        return false;
    }

    std::ifstream in(plugin.path, std::ios::binary);
    if (!in) return false;

    std::uint8_t header[24]{};
    if (!in.read(reinterpret_cast<char*>(header), sizeof(header))) return false;
    if (!tag_equals(header, "TES4")) return false;

    const std::uint32_t tes4_size = read_u32(header + 4U);
    const std::uint32_t tes4_flags = read_u32(header + 8U);
    if ((tes4_flags & kCompressedFlag) != 0U || tes4_size > file_size - 24U || tes4_size > NavmeshLinks::kMaxStoredRecordBytes) {
        return false;
    }

    std::vector<std::uint8_t> tes4_body(tes4_size);
    if (tes4_size > 0U && !in.read(reinterpret_cast<char*>(tes4_body.data()), static_cast<std::streamsize>(tes4_size))) {
        return false;
    }

    const std::string lower_self = NavmeshLinks::lower_name(plugin.name);
    const bool self_light = (tes4_flags & kLightFlag) != 0U || lower_self.ends_with(".esl");
    loaded_plugins[lower_self] = {plugin_index, self_light};

    PluginReader reader{loaded_plugins, {}, OwnerSlot{plugin_index, self_light, true}, result, stop};

    // Parse TES4 subrecords for MAST master list.
    std::size_t pos = 0U;
    bool has_hedr = false;
    while (pos < tes4_body.size()) {
        if (pos + 6U > tes4_body.size()) return false;
        const std::uint8_t* sub_tag = tes4_body.data() + pos;
        const std::uint16_t sub_size = read_u16(tes4_body.data() + pos + 4U);
        pos += 6U;
        if (sub_size > tes4_body.size() - pos) return false;
        if (tag_equals(sub_tag, "HEDR")) {
            if (sub_size != 12U) return false;
            has_hedr = true;
        } else if (tag_equals(sub_tag, "MAST")) {
            if (sub_size < 2U || sub_size > 256U || tes4_body[pos + sub_size - 1U] != 0U) return false;
            const std::string_view master_name(reinterpret_cast<const char*>(tes4_body.data() + pos), sub_size - 1U);
            const std::string master_lower = NavmeshLinks::lower_name(master_name);
            const auto found = loaded_plugins.find(master_lower);
            if (found != loaded_plugins.end()) {
                reader.masters.push_back(OwnerSlot{found->second.first, found->second.second, true});
            } else {
                reader.masters.push_back(OwnerSlot{0U, false, false});
            }
        }
        pos += sub_size;
    }
    if (!has_hedr) return false;

    std::uint64_t file_pos = 24ULL + tes4_size;
    std::vector<std::uint8_t> group_buf;
    while (file_pos < file_size) {
        if (is_stopped(stop)) {
            result.stopped = true;
            return true;
        }
        std::uint8_t top[24]{};
        if (!in.read(reinterpret_cast<char*>(top), sizeof(top))) return false;
        if (!tag_equals(top, "GRUP")) return false;
        const std::uint32_t group_size = read_u32(top + 4U);
        const std::uint32_t group_type = read_u32(top + 12U);
        if (group_size < 24U || group_size > file_size - file_pos || group_type != 0U) return false;

        const bool wanted = tag_equals(top + 8U, "NAVI")
            || tag_equals(top + 8U, "CELL")
            || tag_equals(top + 8U, "WRLD");
        const std::size_t payload_size = group_size - 24U;
        if (wanted && payload_size > 0U) {
            group_buf.resize(payload_size);
            if (!in.read(reinterpret_cast<char*>(group_buf.data()), static_cast<std::streamsize>(payload_size))) {
                return false;
            }
            if (!reader.walk_group(group_buf, 0U, group_buf.size(), 1U)) {
                return false;
            }
            if (result.stopped) return true;
        } else if (payload_size > 0U) {
            in.seekg(static_cast<std::streamoff>(payload_size), std::ios::cur);
            if (!in) return false;
        }
        file_pos += group_size;
    }

    return file_pos == file_size;
}

}  // namespace

bool NavmeshLinks::is_valid_plugin_name(std::string_view name) noexcept {
    if (name.size() < 5U || name.size() > 254U) return false;
    for (const unsigned char ch : name) {
        if (ch < 0x20U || ch > 0x7EU || ch == ':' || ch == '/' || ch == '\\') {
            return false;
        }
    }
    const auto dot = name.rfind('.');
    if (dot == std::string_view::npos || dot == 0U) return false;
    const std::string ext = lower_name(name.substr(dot));
    return ext == ".esm" || ext == ".esp" || ext == ".esl";
}

std::string NavmeshLinks::lower_name(std::string_view name) {
    std::string out;
    out.reserve(name.size());
    for (const unsigned char ch : name) {
        out.push_back(static_cast<char>((ch >= 'A' && ch <= 'Z') ? (ch - 'A' + 'a') : ch));
    }
    return out;
}

NavmeshLinks::Result NavmeshLinks::read(const std::vector<Plugin>& plugins, const std::atomic_bool* stop_requested) {
    Result result;
    std::unordered_map<std::string, std::pair<std::uint32_t, bool>> loaded_plugins;

    // Pre-assign canonical load-order indices for valid unique plugins.
    std::vector<std::pair<const Plugin*, std::uint32_t>> ordered;
    ordered.reserve(std::min(plugins.size(), kMaxPlugins));
    for (const auto& plugin : plugins) {
        if (ordered.size() >= kMaxPlugins) break;
        if (!is_valid_plugin_name(plugin.name)) {
            ++result.plugins_failed;
            continue;
        }
        const std::string lower = lower_name(plugin.name);
        if (loaded_plugins.contains(lower)) continue;
        const auto index = static_cast<std::uint32_t>(result.plugins.size());
        const bool initial_light = lower.ends_with(".esl");
        loaded_plugins.emplace(lower, std::pair{index, initial_light});
        result.plugins.push_back(lower);
        ordered.emplace_back(&plugin, index);
    }

    for (const auto& [plugin, index] : ordered) {
        if (is_stopped(stop_requested)) {
            result.stopped = true;
            break;
        }
        if (read_plugin_file(*plugin, index, loaded_plugins, result, stop_requested)) {
            ++result.plugins_read;
        } else {
            ++result.plugins_failed;
        }
        if (result.stopped) break;
    }

    return result;
}

}  // namespace synth::features::bgl
