// Background Life terrain tile cache, batch uploader, and off-thread worker service.
#include "features/bgl/BglMapTileService.h"

#include "protocol/json.hpp"

#if defined(_WIN32)
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <windows.h>
#include "net/winhttp_transport.hpp"
#if defined(_MSC_VER)
#pragma comment(lib, "winhttp.lib")
#endif
#endif

#include <algorithm>
#include <array>
#include <cctype>
#include <charconv>
#include <cstdio>
#include <fstream>
#include <memory>

namespace synth::features::bgl {

namespace {

std::string lower_ascii(std::string_view value) {
    std::string out;
    out.reserve(value.size());
    for (const unsigned char c : value) {
        out.push_back(static_cast<char>((c >= 'A' && c <= 'Z') ? (c + 32) : c));
    }
    return out;
}

std::string sanitize_map_id(std::string_view value) {
    std::string out;
    out.reserve(value.size());
    bool prev_dash = false;
    for (const unsigned char c : value) {
        if ((c >= 'a' && c <= 'z') || (c >= '0' && c <= '9')) {
            out.push_back(static_cast<char>(c));
            prev_dash = false;
        } else if (c >= 'A' && c <= 'Z') {
            out.push_back(static_cast<char>(c + 32));
            prev_dash = false;
        } else if (!out.empty() && !prev_dash) {
            out.push_back('-');
            prev_dash = true;
        }
    }
    while (!out.empty() && out.back() == '-') out.pop_back();
    if (out.empty()) out = "worldspace";
    if (out.size() > 64U) out.resize(64U);
    return out;
}

bool parse_int_token(std::string_view token, int& out) noexcept {
    if (token.empty()) return false;
    int value{};
    const auto [ptr, ec] = std::from_chars(token.data(), token.data() + token.size(), value);
    if (ec != std::errc{} || ptr != token.data() + token.size()) return false;
    out = value;
    return true;
}

bool read_whole_file(const std::filesystem::path& path, std::size_t max_bytes, std::vector<std::uint8_t>& out) {
    std::error_code ec;
    const auto size = std::filesystem::file_size(path, ec);
    if (ec || size < 4U || size > max_bytes) return false;
    std::ifstream in(path, std::ios::binary);
    if (!in) return false;
    out.resize(static_cast<std::size_t>(size));
    return static_cast<bool>(in.read(reinterpret_cast<char*>(out.data()), static_cast<std::streamsize>(size)));
}

bool write_file_atomic(const std::filesystem::path& target, std::span<const std::uint8_t> bytes) {
    std::error_code ec;
    std::filesystem::create_directories(target.parent_path(), ec);
    if (ec) return false;
    const auto partial = target.parent_path() / (target.filename().string() + ".part");
    bool ok = false;
    {
        std::ofstream out(partial, std::ios::binary | std::ios::trunc);
        ok = static_cast<bool>(out.write(reinterpret_cast<const char*>(bytes.data()),
                                         static_cast<std::streamsize>(bytes.size())))
            && static_cast<bool>(out.flush());
    }
    if (!ok) {
        std::filesystem::remove(partial, ec);
        return false;
    }
    std::filesystem::rename(partial, target, ec);
    if (ec) {
        // On Windows, rename fails if target exists; replace safely.
        std::error_code rm_ec;
        std::filesystem::remove(target, rm_ec);
        ec.clear();
        std::filesystem::rename(partial, target, ec);
    }
    if (ec) {
        std::error_code rm_ec;
        std::filesystem::remove(partial, rm_ec);
        return false;
    }
    return true;
}

void remove_stale_tile_variants(const std::filesystem::path& dir, int level, int x, int y,
                                std::string_view keep_filename) {
    std::error_code ec;
    const std::string prefix = std::to_string(level) + "." + std::to_string(x) + "." + std::to_string(y) + ".";
    for (const auto& entry : std::filesystem::directory_iterator(dir, ec)) {
        if (!entry.is_regular_file(ec)) continue;
        const auto name = entry.path().filename().string();
        if (name != keep_filename && name.starts_with(prefix) && name.ends_with(".jpg")) {
            std::error_code rm_ec;
            std::filesystem::remove(entry.path(), rm_ec);
        }
    }
}

}  // namespace

MapIdentity resolve_map_identity(std::string_view id_or_editor_id) {
    const auto low = lower_ascii(id_or_editor_id);
    if (low == "commonwealth") {
        return {"commonwealth", "Commonwealth", "Fallout4.esm", "0000003C", -96, -96};
    }
    if (low == "far-harbor" || low == "dlc03farharbor") {
        return {"far-harbor", "DLC03FarHarbor", "DLCCoast.esm", "00000B0F", -73, -59};
    }
    if (low == "nuka-world" || low == "nukaworld") {
        return {"nuka-world", "NukaWorld", "DLCNukaWorld.esm", "0000290F", -32, -32};
    }
    return {sanitize_map_id(id_or_editor_id), std::string{id_or_editor_id}, {}, {}, 0, 0};
}

std::pair<int, int> default_grid_origin(std::string_view map_id) {
    const auto id = resolve_map_identity(map_id);
    if (id.default_grid_x != 0 || id.default_grid_y != 0) {
        return {id.default_grid_x, id.default_grid_y};
    }
    if (const auto lod = read_world_lod_cached(id.editor_id)) {
        return {lod->x0, lod->y0};
    }
    return {0, 0};
}

bool parse_cached_tile_filename(std::string_view filename, int& level, int& x, int& y, std::string& sig) {
    if (!filename.ends_with(".jpg")) return false;
    const auto stem = filename.substr(0, filename.size() - 4U);
    const std::size_t d1 = stem.find('.');
    if (d1 == std::string_view::npos) return false;
    const std::size_t d2 = stem.find('.', d1 + 1U);
    if (d2 == std::string_view::npos) return false;
    const std::size_t d3 = stem.find('.', d2 + 1U);
    if (d3 == std::string_view::npos || stem.find('.', d3 + 1U) != std::string_view::npos) return false;

    int lv{}, tx{}, ty{};
    if (!parse_int_token(stem.substr(0, d1), lv)) return false;
    if (lv != 4 && lv != 8 && lv != 16 && lv != 32) return false;
    if (!parse_int_token(stem.substr(d1 + 1U, d2 - d1 - 1U), tx) || std::abs(tx) > 1024) return false;
    if (!parse_int_token(stem.substr(d2 + 1U, d3 - d2 - 1U), ty) || std::abs(ty) > 1024) return false;

    const auto sig_tok = stem.substr(d3 + 1U);
    if (sig_tok.size() != 16U) return false;
    for (const char c : sig_tok) {
        if (!((c >= '0' && c <= '9') || (c >= 'a' && c <= 'f'))) return false;
    }

    level = lv;
    x = tx;
    y = ty;
    sig = std::string{sig_tok};
    return true;
}

std::string build_map_tiles_upload_json(const MapIdentity& identity, std::span<const UploadTilePayload> tiles) {
    json::Value::Array tile_array;
    const std::size_t count = std::min(tiles.size(), kMapTileUploadBatch);
    tile_array.reserve(count);
    for (std::size_t i = 0; i < count; ++i) {
        const auto& t = tiles[i];
        tile_array.emplace_back(json::Value::Object{
            {"level", static_cast<std::int64_t>(t.level)},
            {"x", static_cast<std::int64_t>(t.x)},
            {"y", static_cast<std::int64_t>(t.y)},
            {"sig", t.sig},
            {"jpeg", base64_encode(t.jpeg)},
        });
    }

    json::Value::Object payload{{"type", "bgl.map.tiles"}};
    if (!identity.map_id.empty() &&
        (identity.map_id == "commonwealth" || identity.map_id == "far-harbor" || identity.map_id == "nuka-world")) {
        payload.emplace_back("map", identity.map_id);
    } else {
        json::Value::Object ws;
        if (!identity.plugin.empty()) ws.emplace_back("plugin", identity.plugin);
        if (!identity.baseid.empty()) ws.emplace_back("baseid", identity.baseid);
        if (!identity.editor_id.empty()) ws.emplace_back("editor_id", identity.editor_id);
        payload.emplace_back("worldspace", std::move(ws));
    }
    payload.emplace_back("tiles", std::move(tile_array));
    return json::write(json::Value{std::move(payload)}, {kMapTileUploadMaxBodyBytes, 6, 400000, 16, 16});
}

UploadBatchResult upload_map_tiles_batch(client::IHttpTransport& transport, const MapIdentity& identity,
                                         std::span<const UploadTilePayload> tiles,
                                         const client::Cancelled& cancelled) {
    UploadBatchResult result;
    if (tiles.empty()) {
        result.ok = true;
        result.http_status = 200;
        return result;
    }

    const std::string body = build_map_tiles_upload_json(identity, tiles);
    if (body.size() > kMapTileUploadMaxBodyBytes) {
        result.error = "batch_too_large";
        return result;
    }

    client::HttpRequest req;
    req.method = client::HttpMethod::post;
    req.target = "/api/v1/bgl/map-tiles";
    req.content_type = "application/json";
    req.accept = "application/json";
    req.body = body;
    req.timeout_ms = 15'000U;
    req.maximum_response_bytes = 16'384U;

    const auto sent = transport.send(req, cancelled);
    if (sent.failure != client::TransportFailure::none) {
        result.error = "transport_failure";
        return result;
    }
    result.http_status = sent.response.status;
    try {
        const auto parsed = json::parse(sent.response.body, {16384U, 4U, 4096U, 32U, 16U});
        if (result.http_status == 200) {
            result.ok = true;
            if (const auto* v = parsed.find("stored"); v && v->is_number()) {
                result.stored = static_cast<std::size_t>(v->as_uint64());
            }
            if (const auto* v = parsed.find("unchanged"); v && v->is_number()) {
                result.unchanged = static_cast<std::size_t>(v->as_uint64());
            }
            if (const auto* v = parsed.find("refused"); v && v->is_number()) {
                result.refused = static_cast<std::size_t>(v->as_uint64());
            }
        } else if (result.http_status == 404) {
            if (const auto* code = parsed.find("code"); code && code->is_string() && code->as_string() == "unknown_map") {
                result.unknown_map = true;
            }
            result.error = "unknown_map";
        } else {
            result.error = "http_" + std::to_string(result.http_status);
        }
    } catch (...) {
        result.error = "bad_json_response";
    }
    return result;
}

std::vector<CachedTileInfo> scan_cached_tiles_dir(const std::filesystem::path& terrain_map_dir,
                                                  std::size_t max_tiles) {
    std::vector<CachedTileInfo> tiles;
    std::error_code ec;
    if (!std::filesystem::is_directory(terrain_map_dir, ec)) return tiles;

    for (const auto& entry : std::filesystem::directory_iterator(terrain_map_dir, ec)) {
        if (!entry.is_regular_file(ec)) continue;
        const auto size = entry.file_size(ec);
        if (ec || size < 4U || size > kMapTileMaxBytes) continue;
        const auto name = entry.path().filename().string();
        int lv{}, tx{}, ty{};
        std::string sig;
        if (!parse_cached_tile_filename(name, lv, tx, ty, sig)) continue;
        tiles.push_back({lv, tx, ty, std::move(sig), name, entry.path()});
    }

    std::sort(tiles.begin(), tiles.end(), [](const CachedTileInfo& a, const CachedTileInfo& b) {
        if (a.level != b.level) return a.level > b.level;
        if (a.x != b.x) return a.x < b.x;
        return a.y < b.y;
    });
    if (tiles.size() > max_tiles) tiles.resize(max_tiles);
    return tiles;
}

bool write_cached_tiles_index(const std::filesystem::path& terrain_map_dir, std::span<const CachedTileInfo> tiles) {
    json::Value::Array rows;
    rows.reserve(tiles.size());
    for (const auto& t : tiles) {
        rows.emplace_back(json::Value::Array{
            static_cast<std::int64_t>(t.level),
            static_cast<std::int64_t>(t.x),
            static_cast<std::int64_t>(t.y),
            t.filename,
        });
    }
    const std::string text = json::write(
        json::Value{json::Value::Object{{"tiles", std::move(rows)}}},
        {524288U, 5U, 128U, 4096U, 8U});
    const auto* ptr = reinterpret_cast<const std::uint8_t*>(text.data());
    const bool ok_json = write_file_atomic(terrain_map_dir / "index.json", std::span<const std::uint8_t>{ptr, text.size()});

    // Also emit index.js so PrismaUI/Ultralight file:// views can load the full tile list via <script> with zero CORS issues.
    const std::string map_id = sanitize_map_id(terrain_map_dir.filename().string());
    const std::string js = "window.__synthTerrainIndex=window.__synthTerrainIndex||{};window.__synthTerrainIndex[\""
        + map_id + "\"]=(" + text + ").tiles;\n";
    const auto* js_ptr = reinterpret_cast<const std::uint8_t*>(js.data());
    const bool ok_js = write_file_atomic(terrain_map_dir / "index.js", std::span<const std::uint8_t>{js_ptr, js.size()});
    return ok_json && ok_js;
}

ExtractSummary extract_world_tiles_to_dir(const DataArchiveIndex& index, std::string_view editor_id,
                                          const std::filesystem::path& out_dir, std::span<const int> levels,
                                          std::size_t max_tiles) {
    ExtractSummary summary;
    const auto identity = resolve_map_identity(editor_id);
    summary.editor_id = identity.editor_id;
    summary.map_id = identity.map_id;
    summary.lod = index.find_lod(identity.editor_id);

    std::error_code ec;
    std::filesystem::create_directories(out_dir, ec);

    const auto all_tiles = index.list_tiles(identity.editor_id);
    std::vector<TerrainTileCoord> selected;
    for (const auto& coord : all_tiles) {
        if (!levels.empty() && std::find(levels.begin(), levels.end(), coord.level) == levels.end()) continue;
        selected.push_back(coord);
    }
    std::sort(selected.begin(), selected.end(), [](const TerrainTileCoord& a, const TerrainTileCoord& b) {
        if (a.level != b.level) return a.level > b.level;
        if (a.x != b.x) return a.x < b.x;
        return a.y < b.y;
    });
    if (max_tiles > 0 && selected.size() > max_tiles) {
        selected.resize(max_tiles);
    }
    summary.total_found = selected.size();

    for (const auto& coord : selected) {
        TextureMip0 albedo;
        std::optional<TextureMip0> normal;
        if (!index.read_tile(coord.world_editor_id, coord.level, coord.x, coord.y, albedo, normal)) {
            ++summary.failed;
            continue;
        }
        const std::uint64_t sig = tile_signature(albedo, normal);
        const std::string sig_hex = format_tile_signature(sig);
        const std::string filename = format_tile_filename(coord.level, coord.x, coord.y, sig);
        const auto target = out_dir / filename;

        if (std::filesystem::is_regular_file(target, ec) && !ec) {
            const auto sz = std::filesystem::file_size(target, ec);
            if (!ec && sz >= 4U && sz <= kMapTileMaxBytes) {
                ++summary.cached;
                summary.tiles.push_back({coord.level, coord.x, coord.y, sig_hex, filename, target});
                continue;
            }
        }

        std::vector<std::uint8_t> jpeg;
        std::uint64_t built_sig{};
        std::string err;
        if (!build_tile_jpeg(albedo, normal, jpeg, built_sig, err) || jpeg.size() > kMapTileMaxBytes) {
            ++summary.failed;
            continue;
        }
        if (!write_file_atomic(target, jpeg)) {
            ++summary.failed;
            continue;
        }
        remove_stale_tile_variants(out_dir, coord.level, coord.x, coord.y, filename);
        ++summary.built;
        summary.bytes_written += jpeg.size();
        summary.tiles.push_back({coord.level, coord.x, coord.y, sig_hex, filename, target});
    }

    (void)write_cached_tiles_index(out_dir, summary.tiles);
    return summary;
}

std::filesystem::path default_data_directory() {
    std::error_code ec;
    const auto cwd_data = std::filesystem::current_path(ec) / "Data";
    if (!ec && std::filesystem::is_directory(cwd_data, ec)) {
        return cwd_data;
    }
#if defined(_WIN32)
    std::array<wchar_t, 4096> module_path{};
    const DWORD length = GetModuleFileNameW(nullptr, module_path.data(), static_cast<DWORD>(module_path.size()));
    if (length > 0 && length < module_path.size()) {
        const auto exe_data =
            std::filesystem::path{std::wstring_view{module_path.data(), length}}.parent_path() / "Data";
        if (std::filesystem::is_directory(exe_data, ec)) {
            return exe_data;
        }
    }
#endif
    return cwd_data;
}

std::filesystem::path default_terrain_cache_root(const std::filesystem::path& data_dir) {
    const auto f4_views = data_dir / "PrismaUI_F4" / "views" / "SYNTH";
    const auto legacy_views = data_dir / "PrismaUI" / "views" / "SYNTH";
    std::error_code ec;
    // Prefer whichever view directory actually holds SYNTH's loaded index.html (PrismaUI_F4 first).
    if (std::filesystem::is_regular_file(f4_views / "index.html", ec)) {
        return f4_views / "cache" / "terrain";
    }
    if (std::filesystem::is_regular_file(legacy_views / "index.html", ec)) {
        return legacy_views / "cache" / "terrain";
    }
    if (std::filesystem::is_directory(f4_views, ec)) {
        return f4_views / "cache" / "terrain";
    }
    if (std::filesystem::is_directory(legacy_views, ec)) {
        return legacy_views / "cache" / "terrain";
    }
    return f4_views / "cache" / "terrain";
}

namespace {
std::mutex g_lod_cache_mutex;
std::unordered_map<std::string, WorldLodSettings> g_lod_cache;

void cache_world_lods(const std::vector<std::pair<std::string, WorldLodSettings>>& lods) {
    std::scoped_lock lock{g_lod_cache_mutex};
    for (const auto& [name, lod] : lods) {
        g_lod_cache[lower_ascii(name)] = lod;
    }
}

[[nodiscard]] bool is_loopback_base_url(std::string_view url) {
    const auto scheme_end = url.find("://");
    if (scheme_end == std::string_view::npos) return false;
    auto rest = url.substr(scheme_end + 3U);
    const auto slash = rest.find('/');
    if (slash != std::string_view::npos) rest = rest.substr(0, slash);
    if (rest.empty()) return false;
    if (rest.front() == '[') {
        const auto close = rest.find(']');
        if (close == std::string_view::npos) return false;
        return lower_ascii(rest.substr(1, close - 1)) == "::1";
    }
    const auto colon = rest.find(':');
    const auto host = lower_ascii(colon == std::string_view::npos ? rest : rest.substr(0, colon));
    return host == "localhost" || host == "127.0.0.1" || host.starts_with("127.");
}

void read_server_ini_file(const std::filesystem::path& ini_path,
                          std::string& base_url,
                          bool& allow_remote) {
    std::ifstream in(ini_path);
    if (!in) return;
    bool in_server = false;
    std::string line;
    while (std::getline(in, line)) {
        while (!line.empty() && (line.back() == '\r' || line.back() == ' ' || line.back() == '\t')) line.pop_back();
        const std::size_t first = line.find_first_not_of(" \t");
        if (first == std::string::npos || line[first] == ';' || line[first] == '#') continue;
        const std::string_view sv = std::string_view{line}.substr(first);
        if (sv.front() == '[' && sv.back() == ']') {
            in_server = (lower_ascii(sv.substr(1, sv.size() - 2)) == "server");
            continue;
        }
        if (!in_server) continue;
        const std::size_t eq = sv.find('=');
        if (eq == std::string_view::npos) continue;
        std::string_view key = sv.substr(0, eq);
        while (!key.empty() && (key.back() == ' ' || key.back() == '\t')) key.remove_suffix(1);
        std::string_view val = sv.substr(eq + 1);
        while (!val.empty() && (val.front() == ' ' || val.front() == '\t')) val.remove_prefix(1);
        const auto k = lower_ascii(key);
        if (k == "baseurl" && !val.empty()) {
            base_url.assign(val);
        } else if (k == "allowremote") {
            const auto v = lower_ascii(val);
            allow_remote = (v == "true" || v == "1" || v == "yes" || v == "on");
        }
    }
}
}  // namespace

std::optional<WorldLodSettings> read_world_lod_cached(std::string_view editor_id,
                                                      const std::filesystem::path& data_dir) {
    if (editor_id.empty()) return std::nullopt;
    const auto key = lower_ascii(editor_id);

    // Never scan BA2 archives synchronously on the game thread: consult the async cache populated by the
    // background tile worker, then a direct O(1) loose LODSettings\<editor_id>.LOD file, then known FO4 defaults.
    {
        std::scoped_lock lock{g_lod_cache_mutex};
        if (const auto it = g_lod_cache.find(key); it != g_lod_cache.end()) {
            return it->second;
        }
    }

    const auto effective_dir = data_dir.empty() ? default_data_directory() : data_dir;
    std::error_code ec;
    const auto loose_lod = effective_dir / "LODSettings" / (std::string{editor_id} + ".LOD");
    if (std::filesystem::is_regular_file(loose_lod, ec)) {
        std::ifstream in(loose_lod, std::ios::binary);
        if (in) {
            std::vector<std::uint8_t> bytes((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
            if (const auto parsed = parse_world_lod(bytes)) {
                std::scoped_lock lock{g_lod_cache_mutex};
                g_lod_cache[key] = *parsed;
                return *parsed;
            }
        }
    }

    if (key == "commonwealth") return WorldLodSettings{-96, -96, 256, 4, 32};
    if (key == "dlc03farharbor") return WorldLodSettings{-73, -59, 256, 4, 32};
    if (key == "nukaworld") return WorldLodSettings{-32, -32, 64, 4, 32};
    return std::nullopt;
}

BglMapTileService& BglMapTileService::instance() {
    static BglMapTileService service;
    return service;
}

BglMapTileService::~BglMapTileService() {
    stop();
}

void BglMapTileService::start_auto_background() {
    bool expected = false;
    if (!auto_started_.compare_exchange_strong(expected, true, std::memory_order_acq_rel)) {
        return;
    }
    start_build({}, true, {});
}

void BglMapTileService::start_build(std::string map_id, bool include_level4, std::string server_base_url) {
    std::unique_lock lock{mutex_};
    if (progress_.running) return;
    std::thread prev;
    if (worker_.joinable()) {
        prev = std::move(worker_);
    }
    if (prev.joinable()) {
        lock.unlock();
        prev.join();
        lock.lock();
    }
    if (progress_.running || worker_.joinable()) return;
    stop_requested_.store(false, std::memory_order_release);
    progress_ = {};
    progress_.running = true;
    progress_.current_map = map_id.empty() ? "all" : map_id;
    progress_.message = "Scanning Fallout 4 terrain archives...";
    worker_ = std::thread([this, map_id = std::move(map_id), include_level4,
                           server_base_url = std::move(server_base_url)]() mutable {
        worker_main(std::move(map_id), include_level4, std::move(server_base_url));
    });
}

void BglMapTileService::stop() {
    stop_requested_.store(true, std::memory_order_release);
    std::thread to_join;
    {
        std::scoped_lock lock{mutex_};
        if (worker_.joinable()) to_join = std::move(worker_);
    }
    if (to_join.joinable()) to_join.join();
}

MapTileBuildProgress BglMapTileService::progress() const {
    std::scoped_lock lock{mutex_};
    return progress_;
}

std::vector<CachedTileInfo> BglMapTileService::list_cached_tiles(std::string_view map_id,
                                                                 std::size_t max_tiles) const {
    const auto identity = resolve_map_identity(map_id);
    const auto cache_root = default_terrain_cache_root(default_data_directory());
    return scan_cached_tiles_dir(cache_root / identity.map_id, max_tiles);
}

std::string BglMapTileService::server_tile_base(std::string_view map_id) const {
    const auto identity = resolve_map_identity(map_id);
    std::string base = resolve_server_base_url(default_data_directory(), {});
    if (base.empty()) return {};
    while (!base.empty() && base.back() == '/') base.pop_back();
    return base + "/api/v1/bgl/map-tile/" + identity.map_id + "/";
}

void BglMapTileService::update_progress(const MapTileBuildProgress& next) {
    std::scoped_lock lock{mutex_};
    progress_ = next;
}

std::string BglMapTileService::resolve_server_base_url(const std::filesystem::path& data_dir,
                                                       const std::string& explicit_url) const {
    if (!explicit_url.empty()) return explicit_url;
    std::string base_url = "http://127.0.0.1:8110/synth/";
    bool allow_remote = false;
    try {
        const auto plugins_dir = data_dir / "F4SE" / "Plugins";
        read_server_ini_file(plugins_dir / "SYNTH.ini", base_url, allow_remote);
        read_server_ini_file(plugins_dir / "SYNTH_custom.ini", base_url, allow_remote);
    } catch (...) {}
    if (!allow_remote && !is_loopback_base_url(base_url)) {
        return {};
    }
    return base_url;
}

void BglMapTileService::worker_main(std::string map_id, bool include_level4, std::string server_base_url) {
    MapTileBuildProgress st{};
    st.running = true;
    st.current_map = map_id.empty() ? "all" : map_id;
    st.message = "Scanning Fallout 4 terrain archives...";
    update_progress(st);

    const auto data_dir = default_data_directory();
    const auto cache_root = default_terrain_cache_root(data_dir);
    DataArchiveIndex index;
    if (!index.scan(data_dir)) {
        st.running = false;
        st.completed_once = true;
        st.message = "Fallout 4 Data folder not found.";
        update_progress(st);
        return;
    }
    cache_world_lods(index.list_lods());

    std::vector<MapIdentity> worlds;
    if (!map_id.empty()) {
        worlds.push_back(resolve_map_identity(map_id));
    } else {
        worlds.push_back(resolve_map_identity("Commonwealth"));
        worlds.push_back(resolve_map_identity("DLC03FarHarbor"));
        worlds.push_back(resolve_map_identity("NukaWorld"));
    }

    const std::vector<int> levels = include_level4 ? std::vector<int>{32, 16, 8, 4} : std::vector<int>{32, 16, 8};

    std::vector<std::pair<MapIdentity, std::vector<TerrainTileCoord>>> plan;
    for (const auto& w : worlds) {
        auto all = index.list_tiles(w.editor_id);
        std::vector<TerrainTileCoord> filtered;
        for (const auto& c : all) {
            if (std::find(levels.begin(), levels.end(), c.level) != levels.end()) {
                filtered.push_back(c);
            }
        }
        if (!filtered.empty()) {
            std::sort(filtered.begin(), filtered.end(), [](const TerrainTileCoord& a, const TerrainTileCoord& b) {
                if (a.level != b.level) return a.level > b.level;
                if (a.x != b.x) return a.x < b.x;
                return a.y < b.y;
            });
            st.total += filtered.size();
            plan.emplace_back(w, std::move(filtered));
        }
    }

    if (st.total == 0) {
        st.running = false;
        st.completed_once = true;
        st.message = "No terrain LOD textures found in Data.";
        update_progress(st);
        return;
    }

    std::unique_ptr<client::IHttpTransport> transport;
#if defined(_WIN32)
    try {
        const auto base_url = resolve_server_base_url(data_dir, server_base_url);
        if (!base_url.empty()) {
            transport = std::make_unique<client::WinHttpTransport>(base_url, 3000U);
        }
    } catch (...) {
        transport.reset();
    }
#endif
    const client::Cancelled cancelled = [this]() noexcept {
        return stop_requested_.load(std::memory_order_acquire);
    };

    bool upload_enabled = (transport != nullptr);

    for (const auto& [identity, coords] : plan) {
        if (stop_requested_.load(std::memory_order_acquire)) break;
        st.current_map = identity.map_id;
        const auto map_dir = cache_root / identity.map_id;
        std::error_code ec;
        std::filesystem::create_directories(map_dir, ec);

        std::vector<UploadTilePayload> batch;
        batch.reserve(kMapTileUploadBatch);
        bool world_unknown = false;

        const auto flush_batch = [&]() {
            if (!upload_enabled || world_unknown || batch.empty() || stop_requested_.load(std::memory_order_acquire)) {
                batch.clear();
                return;
            }
            const auto res = upload_map_tiles_batch(*transport, identity, batch, cancelled);
            if (res.ok) {
                st.uploaded += res.stored + res.unchanged;
                st.refused += res.refused;
                std::scoped_lock lock{mutex_};
                for (const auto& t : batch) {
                    uploaded_keys_.insert(identity.map_id + "/" + std::to_string(t.level) + "."
                                          + std::to_string(t.x) + "." + std::to_string(t.y) + "." + t.sig);
                }
            } else if (res.unknown_map) {
                world_unknown = true;
            } else if (res.http_status == 404 || res.http_status == 405 || res.error == "transport_failure") {
                upload_enabled = false;
            }
            batch.clear();
        };

        const auto flush_index = [&]() {
            const auto all_cached = scan_cached_tiles_dir(map_dir, 4000U);
            (void)write_cached_tiles_index(map_dir, all_cached);
        };

        int active_level = -1;
        std::size_t ready_since_index = 0U;

        for (const auto& coord : coords) {
            if (stop_requested_.load(std::memory_order_acquire)) break;

            // Emit index.json + index.js as soon as each coarse zoom level completes (32 -> 16 -> 8 -> 4)
            // so the in-game map renders coarse Commonwealth tiles within seconds instead of waiting for level 4.
            if (active_level != -1 && coord.level != active_level) {
                flush_batch();
                if (ready_since_index > 0U) {
                    flush_index();
                    ready_since_index = 0U;
                }
            }
            active_level = coord.level;

            TextureMip0 albedo;
            std::optional<TextureMip0> normal;
            if (!index.read_tile(coord.world_editor_id, coord.level, coord.x, coord.y, albedo, normal)) {
                ++st.done;
                ++st.missing;
                continue;
            }
            const std::uint64_t sig = tile_signature(albedo, normal);
            const std::string sig_hex = format_tile_signature(sig);
            const std::string filename = format_tile_filename(coord.level, coord.x, coord.y, sig);
            const auto target = map_dir / filename;

            std::vector<std::uint8_t> jpeg;
            if (std::filesystem::is_regular_file(target, ec) && !ec && read_whole_file(target, kMapTileMaxBytes, jpeg)) {
                ++st.cached;
                ++st.ready;
                ++ready_since_index;
            } else {
                std::uint64_t built_sig{};
                std::string err;
                if (build_tile_jpeg(albedo, normal, jpeg, built_sig, err) && jpeg.size() <= kMapTileMaxBytes &&
                    write_file_atomic(target, jpeg)) {
                    remove_stale_tile_variants(map_dir, coord.level, coord.x, coord.y, filename);
                    ++st.ready;
                    ++ready_since_index;
                } else {
                    ++st.missing;
                    jpeg.clear();
                }
            }
            ++st.done;

            if (!jpeg.empty() && upload_enabled && !world_unknown) {
                const std::string upload_key = identity.map_id + "/" + std::to_string(coord.level) + "."
                    + std::to_string(coord.x) + "." + std::to_string(coord.y) + "." + sig_hex;
                bool already_sent = false;
                {
                    std::scoped_lock lock{mutex_};
                    already_sent = uploaded_keys_.contains(upload_key);
                }
                if (!already_sent) {
                    batch.push_back({coord.level, coord.x, coord.y, sig_hex, std::move(jpeg)});
                    if (batch.size() >= kMapTileUploadBatch) {
                        flush_batch();
                    }
                }
            }

            if (ready_since_index >= kMapTileIndexFlushStride) {
                flush_index();
                ready_since_index = 0U;
            }

            if ((st.done % kMapTileUploadBatch) == 0U || st.done == st.total) {
                st.message = "Built " + std::to_string(st.done) + " of " + std::to_string(st.total)
                    + " tiles (" + std::to_string(st.uploaded) + " uploaded)...";
                update_progress(st);
            }
        }
        flush_batch();
        flush_index();
    }

    st.running = false;
    st.completed_once = true;
    st.message = stop_requested_.load(std::memory_order_acquire)
        ? ("Stopped (" + std::to_string(st.ready) + " tiles ready, " + std::to_string(st.uploaded) + " uploaded).")
        : ("Done: " + std::to_string(st.ready) + " tiles ready, " + std::to_string(st.uploaded) + " uploaded.");
    update_progress(st);
}

}  // namespace synth::features::bgl
