// Background Life navmesh graph builder, disk cache, HTTP uploader, and worker service. See BglNavGraph.h.
#include "features/bgl/BglNavGraph.h"

#include "protocol/json.hpp"

#if defined(_WIN32)
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#ifndef NOMINMAX
#define NOMINMAX
#endif
#include "net/winhttp_transport.hpp"
#if defined(_MSC_VER)
#pragma comment(lib, "winhttp.lib")
#endif
#endif

#include <algorithm>
#include <array>
#include <charconv>
#include <chrono>
#include <cmath>
#include <fstream>
#include <memory>
#include <numeric>
#include <unordered_map>
#include <unordered_set>
#include <utility>

namespace synth::features::bgl {

namespace {

using Clock = std::chrono::steady_clock;

constexpr std::uint32_t kCacheMagic = 0x56414E53U;  // "SNAV"
constexpr std::uint32_t kMaxCacheLinks = 4096U;
constexpr std::uint32_t kMaxCachePlugins = 4096U;
constexpr std::uint32_t kMaxCachePluginNameBytes = 255U;

double elapsed_ms(Clock::time_point started) noexcept {
    return std::chrono::duration<double, std::milli>(Clock::now() - started).count();
}

void append_int(std::string& out, long long value) {
    char buffer[24];
    const auto [ptr, ec] = std::to_chars(buffer, buffer + sizeof(buffer), value);
    if (ec == std::errc{}) {
        out.append(buffer, ptr);
    }
}

void append_json_string(std::string& out, std::string_view value) {
    out.push_back('"');
    for (const unsigned char ch : value) {
        if (ch == '"' || ch == '\\') {
            out.push_back('\\');
            out.push_back(static_cast<char>(ch));
        } else if (ch >= 0x20U && ch <= 0x7EU) {
            out.push_back(static_cast<char>(ch));
        }
    }
    out.push_back('"');
}

std::size_t uf_root(std::vector<std::size_t>& parent, std::size_t node) noexcept {
    while (parent[node] != node) {
        parent[node] = parent[parent[node]];
        node = parent[node];
    }
    return node;
}

[[nodiscard]] bool is_valid_signature(std::string_view sig) noexcept {
    if (sig.size() != 16U) return false;
    for (const char c : sig) {
        if (!((c >= '0' && c <= '9') || (c >= 'a' && c <= 'f'))) return false;
    }
    return true;
}

[[nodiscard]] bool is_loopback_base_url(std::string_view url) noexcept {
    const auto scheme_end = url.find("://");
    if (scheme_end == std::string_view::npos) return false;
    auto rest = url.substr(scheme_end + 3U);
    const auto slash = rest.find('/');
    if (slash != std::string_view::npos) rest = rest.substr(0, slash);
    if (rest.empty()) return false;
    if (rest.front() == '[') {
        const auto close = rest.find(']');
        if (close == std::string_view::npos) return false;
        return NavmeshLinks::lower_name(rest.substr(1U, close - 1U)) == "::1";
    }
    const auto colon = rest.find(':');
    const auto host = NavmeshLinks::lower_name(colon == std::string_view::npos ? rest : rest.substr(0, colon));
    return host == "localhost" || host == "127.0.0.1" || host.starts_with("127.");
}

template <typename T>
bool read_pod(std::ifstream& in, T& value) {
    return static_cast<bool>(in.read(reinterpret_cast<char*>(&value), sizeof(T)));
}

template <typename T>
void write_pod(std::ofstream& out, const T& value) {
    out.write(reinterpret_cast<const char*>(&value), sizeof(T));
}

}  // namespace

BglNavGraph& BglNavGraph::instance() {
    static BglNavGraph service;
    return service;
}

BglNavGraph::~BglNavGraph() {
    stop();
}

std::uint64_t BglNavGraph::fnv1a_64(std::string_view text, std::uint64_t seed) noexcept {
    std::uint64_t hash = seed;
    for (const unsigned char ch : text) {
        hash = (hash ^ ch) * 0x100000001b3ULL;
    }
    return hash;
}

std::string BglNavGraph::format_hex64(std::uint64_t value) {
    static constexpr char kHex[] = "0123456789abcdef";
    std::string out(16U, '0');
    for (int i = 15; i >= 0; --i) {
        out[static_cast<std::size_t>(i)] = kHex[value & 0xFU];
        value >>= 4U;
    }
    return out;
}

std::string BglNavGraph::compute_cache_key(const std::vector<std::string>& plugin_names,
                                           const std::vector<std::filesystem::path>& plugin_paths) {
    if (plugin_names.size() != plugin_paths.size() || plugin_names.empty()) return {};
    std::string key;
    for (std::size_t i = 0; i < plugin_paths.size(); ++i) {
        std::error_code ec;
        const auto size = std::filesystem::file_size(plugin_paths[i], ec);
        if (ec) return {};
        const auto mtime = std::filesystem::last_write_time(plugin_paths[i], ec);
        if (ec) return {};
        key += NavmeshLinks::lower_name(plugin_names[i]);
        key.push_back('|');
        append_int(key, static_cast<long long>(size));
        key.push_back('|');
        append_int(key, static_cast<long long>(mtime.time_since_epoch().count()));
        key.push_back(';');
    }
    return key;
}

std::optional<NavmeshGraphData> BglNavGraph::read_cache(const std::filesystem::path& file, std::uint64_t key_hash) {
    std::ifstream in(file, std::ios::binary);
    if (!in) return std::nullopt;

    std::uint32_t magic = 0;
    std::uint32_t version = 0;
    std::uint64_t stored_key = 0;
    std::uint32_t plugin_count = 0;
    std::uint32_t node_count = 0;
    std::uint32_t door_links = 0;
    if (!read_pod(in, magic) || !read_pod(in, version) || !read_pod(in, stored_key)
        || !read_pod(in, plugin_count) || !read_pod(in, node_count) || !read_pod(in, door_links)) {
        return std::nullopt;
    }
    if (magic != kCacheMagic || version != kCacheVersion || stored_key != key_hash
        || plugin_count == 0U || plugin_count > kMaxCachePlugins || node_count > kMaxNodes) {
        return std::nullopt;
    }

    NavmeshGraphData data;
    data.door_links = door_links;
    data.plugins.reserve(plugin_count);
    for (std::uint32_t i = 0; i < plugin_count; ++i) {
        std::uint32_t len = 0;
        if (!read_pod(in, len) || len == 0U || len > kMaxCachePluginNameBytes) return std::nullopt;
        std::string name(len, '\0');
        if (!in.read(name.data(), static_cast<std::streamsize>(len))) return std::nullopt;
        if (!NavmeshLinks::is_valid_plugin_name(name)) return std::nullopt;
        data.plugins.push_back(NavmeshLinks::lower_name(name));
    }

    data.nodes.resize(node_count);
    for (auto& node : data.nodes) {
        std::uint32_t interior = 0;
        std::uint32_t link_count = 0;
        std::uint32_t door_count = 0;
        if (!read_pod(in, node.id) || !read_pod(in, node.frame) || !read_pod(in, interior)
            || !read_pod(in, node.x) || !read_pod(in, node.y) || !read_pod(in, node.z)
            || !read_pod(in, link_count) || !read_pod(in, door_count)
            || link_count > kMaxCacheLinks || door_count > kMaxCacheLinks) {
            return std::nullopt;
        }
        if (!std::isfinite(node.x) || !std::isfinite(node.y) || !std::isfinite(node.z)) {
            return std::nullopt;
        }
        if (form_key_plugin(node.id) >= plugin_count || form_key_plugin(node.frame) >= plugin_count
            || form_key_local(node.frame) == 0U) {
            return std::nullopt;
        }
        node.interior = (interior != 0U);
        node.links.resize(link_count);
        if (link_count > 0U
            && !in.read(reinterpret_cast<char*>(node.links.data()),
                        static_cast<std::streamsize>(link_count * sizeof(std::uint64_t)))) {
            return std::nullopt;
        }
        node.doors.resize(door_count);
        if (door_count > 0U
            && !in.read(reinterpret_cast<char*>(node.doors.data()),
                        static_cast<std::streamsize>(door_count * sizeof(std::uint64_t)))) {
            return std::nullopt;
        }
    }
    return data;
}

bool BglNavGraph::write_cache(const std::filesystem::path& file,
                              std::uint64_t key_hash,
                              const NavmeshGraphData& data,
                              std::string* error_out) {
    const auto fail = [&](std::string reason) -> bool {
        if (error_out != nullptr) {
            *error_out = std::move(reason);
        }
        return false;
    };
    if (data.plugins.empty() || data.plugins.size() > kMaxCachePlugins || data.nodes.size() > kMaxNodes) {
        return fail("over_limit");
    }
    std::error_code ec;
    if (file.has_parent_path()) {
        std::filesystem::create_directories(file.parent_path(), ec);
        if (ec) {
            return fail("mkdir:" + ec.message());
        }
    }
    const auto partial = std::filesystem::path(file).concat(".part");
    {
        std::ofstream out(partial, std::ios::binary | std::ios::trunc);
        if (!out) return fail("open");
        write_pod(out, kCacheMagic);
        write_pod(out, kCacheVersion);
        write_pod(out, key_hash);
        write_pod(out, static_cast<std::uint32_t>(data.plugins.size()));
        write_pod(out, static_cast<std::uint32_t>(data.nodes.size()));
        write_pod(out, static_cast<std::uint32_t>(data.door_links));
        for (const auto& name : data.plugins) {
            const auto len = static_cast<std::uint32_t>(std::min<std::size_t>(name.size(), kMaxCachePluginNameBytes));
            write_pod(out, len);
            out.write(name.data(), static_cast<std::streamsize>(len));
        }
        for (const auto& node : data.nodes) {
            const auto link_count = static_cast<std::uint32_t>(std::min<std::size_t>(node.links.size(), kMaxCacheLinks));
            const auto door_count = static_cast<std::uint32_t>(std::min<std::size_t>(node.doors.size(), kMaxCacheLinks));
            const std::uint32_t interior = node.interior ? 1U : 0U;
            write_pod(out, node.id);
            write_pod(out, node.frame);
            write_pod(out, interior);
            write_pod(out, node.x);
            write_pod(out, node.y);
            write_pod(out, node.z);
            write_pod(out, link_count);
            write_pod(out, door_count);
            if (link_count > 0U) {
                out.write(reinterpret_cast<const char*>(node.links.data()),
                          static_cast<std::streamsize>(link_count * sizeof(std::uint64_t)));
            }
            if (door_count > 0U) {
                out.write(reinterpret_cast<const char*>(node.doors.data()),
                          static_cast<std::streamsize>(door_count * sizeof(std::uint64_t)));
            }
        }
        out.flush();
        if (!out) {
            std::filesystem::remove(partial, ec);
            return fail("write");
        }
    }
    ec.clear();
    std::filesystem::rename(partial, file, ec);
    if (ec) {
        std::error_code rm_ec;
        std::filesystem::remove(file, rm_ec);
        ec.clear();
        std::filesystem::rename(partial, file, ec);
    }
    if (ec) {
        const auto msg = ec.message();
        std::error_code rm_ec;
        std::filesystem::remove(partial, rm_ec);
        return fail("rename:" + msg);
    }
    return true;
}

NavmeshGraphData BglNavGraph::assemble(const NavmeshLinks::Result& parsed) {
    NavmeshGraphData graph;
    graph.plugins = parsed.plugins;
    graph.nodes.reserve(parsed.navigation.size());

    std::unordered_map<std::uint64_t, std::vector<std::size_t>> navmeshes_of_door;
    for (const auto& [id, info] : parsed.navigation) {
        if (parsed.deleted.contains(id)) continue;
        NavmeshNode node;
        node.id = id;
        node.frame = info.frame;
        node.interior = info.interior;
        node.x = info.x;
        node.y = info.y;
        node.z = info.z;
        node.links = info.links;
        if (const auto found = parsed.links.find(id); found != parsed.links.end()) {
            node.links.insert(node.links.end(), found->second.begin(), found->second.end());
        }
        const std::size_t node_idx = graph.nodes.size();
        for (const auto door : info.doors) {
            navmeshes_of_door[door].push_back(node_idx);
        }
        graph.nodes.push_back(std::move(node));
    }

    for (const auto& [door, indexes] : navmeshes_of_door) {
        const auto tp = parsed.teleports.find(door);
        if (tp == parsed.teleports.end()) continue;
        const auto dest = navmeshes_of_door.find(tp->second);
        if (dest == navmeshes_of_door.end()) continue;
        for (const auto src_idx : indexes) {
            for (const auto dst_idx : dest->second) {
                if (src_idx == dst_idx) continue;
                graph.nodes[src_idx].doors.push_back(graph.nodes[dst_idx].id);
                ++graph.door_links;
            }
        }
    }
    return graph;
}

std::optional<BuiltNavGraph> BglNavGraph::build(const NavmeshGraphData& data) {
    if (data.plugins.empty() || data.plugins.size() > kMaxPlugins || data.nodes.empty()) return std::nullopt;
    for (const auto& plugin : data.plugins) {
        if (!NavmeshLinks::is_valid_plugin_name(plugin)) return std::nullopt;
    }

    std::vector<const NavmeshNode*> sorted;
    sorted.reserve(data.nodes.size());
    for (const auto& node : data.nodes) {
        const auto fp = form_key_plugin(node.frame);
        const auto fl = form_key_local(node.frame);
        if (fp >= data.plugins.size() || fl == 0U || fl > 0x00FFFFFFU) continue;
        if (data.plugins[fp].ends_with(".esl") && fl > 0x00000FFFU) continue;
        if (!std::isfinite(node.x) || !std::isfinite(node.y) || !std::isfinite(node.z)) continue;
        sorted.push_back(&node);
    }
    if (sorted.empty() || sorted.size() > kMaxNodes) return std::nullopt;

    std::sort(sorted.begin(), sorted.end(), [](const NavmeshNode* a, const NavmeshNode* b) { return a->id < b->id; });

    std::unordered_map<std::uint64_t, std::uint32_t> index_of;
    index_of.reserve(sorted.size());
    for (std::uint32_t i = 0; i < sorted.size(); ++i) {
        index_of.emplace(sorted[i]->id, i);
    }

    struct FrameEntry final {
        std::uint32_t plugin_index{};
        std::uint32_t local_id{};
        bool interior{};
    };
    struct FrameKeyHash final {
        std::size_t operator()(const std::pair<std::uint64_t, bool>& key) const noexcept {
            return std::hash<std::uint64_t>{}(key.first ^ (key.second ? 0x8000000000000000ULL : 0ULL));
        }
    };

    std::vector<FrameEntry> frames;
    std::unordered_map<std::pair<std::uint64_t, bool>, std::uint32_t, FrameKeyHash> frame_index;
    std::vector<std::uint32_t> frame_of_node;
    frame_of_node.reserve(sorted.size());

    std::vector<std::pair<std::uint32_t, std::uint32_t>> edges;
    std::vector<std::pair<std::uint32_t, std::uint32_t>> doors;
    std::size_t dangling = 0U;

    for (std::uint32_t i = 0; i < sorted.size(); ++i) {
        const auto& node = *sorted[i];
        const auto key = std::pair{node.frame, node.interior};
        const auto [it, added] = frame_index.emplace(key, static_cast<std::uint32_t>(frames.size()));
        if (added) {
            frames.push_back(FrameEntry{form_key_plugin(node.frame), form_key_local(node.frame), node.interior});
        }
        frame_of_node.push_back(it->second);

        for (const auto target : node.links) {
            const auto found = index_of.find(target);
            if (found == index_of.end()) {
                ++dangling;
                continue;
            }
            if (found->second != i) {
                edges.emplace_back(std::min(i, found->second), std::max(i, found->second));
            }
        }
        for (const auto target : node.doors) {
            const auto found = index_of.find(target);
            if (found != index_of.end() && found->second != i) {
                doors.emplace_back(std::min(i, found->second), std::max(i, found->second));
            }
        }
    }

    std::sort(edges.begin(), edges.end());
    edges.erase(std::unique(edges.begin(), edges.end()), edges.end());

    std::sort(doors.begin(), doors.end());
    doors.erase(std::unique(doors.begin(), doors.end()), doors.end());
    // Drop door edges already present in navmesh links to avoid duplicate undirected pairs.
    std::vector<std::pair<std::uint32_t, std::uint32_t>> unique_doors;
    unique_doors.reserve(doors.size());
    for (const auto& pair : doors) {
        if (!std::binary_search(edges.begin(), edges.end(), pair)) {
            unique_doors.push_back(pair);
        }
    }
    doors = std::move(unique_doors);

    if (frames.empty() || frames.size() > kMaxFrames || (edges.size() + doors.size()) > kMaxEdges) {
        return std::nullopt;
    }

    // Connected component statistics (and Commonwealth largest component).
    std::vector<std::size_t> parent(sorted.size());
    std::iota(parent.begin(), parent.end(), std::size_t{0});
    for (const auto& [a, b] : edges) {
        parent[uf_root(parent, a)] = uf_root(parent, b);
    }
    for (const auto& [a, b] : doors) {
        parent[uf_root(parent, a)] = uf_root(parent, b);
    }

    std::optional<std::uint32_t> fo4_plugin_idx;
    for (std::uint32_t i = 0; i < data.plugins.size(); ++i) {
        if (data.plugins[i] == "fallout4.esm") {
            fo4_plugin_idx = i;
            break;
        }
    }

    std::unordered_map<std::size_t, std::size_t> comp_sizes;
    std::unordered_map<std::size_t, std::size_t> cw_sizes;
    std::size_t cw_total = 0U;
    for (std::size_t i = 0; i < sorted.size(); ++i) {
        const auto root = uf_root(parent, i);
        ++comp_sizes[root];
        const auto& frame = frames[frame_of_node[i]];
        if (!frame.interior && fo4_plugin_idx && frame.plugin_index == *fo4_plugin_idx
            && frame.local_id == kCommonwealthLocalId) {
            ++cw_sizes[root];
            ++cw_total;
        }
    }
    std::size_t largest = 0U;
    for (const auto& [_, sz] : comp_sizes) largest = std::max(largest, sz);
    std::size_t cw_largest = 0U;
    for (const auto& [_, sz] : cw_sizes) cw_largest = std::max(cw_largest, sz);

    // Serialize JSON payload after "signature":"<16 hex>,".
    std::string payload;
    payload.reserve(sorted.size() * 24U + (edges.size() + doors.size()) * 12U + frames.size() * 48U);
    payload += "\"plugins\":[";
    for (std::size_t i = 0; i < data.plugins.size(); ++i) {
        if (i != 0U) payload.push_back(',');
        append_json_string(payload, data.plugins[i]);
    }
    payload += "],\"frames\":[";
    for (std::size_t i = 0; i < frames.size(); ++i) {
        if (i != 0U) payload.push_back(',');
        payload += "{\"plugin\":";
        append_json_string(payload, data.plugins[frames[i].plugin_index]);
        payload += ",\"local\":";
        append_int(payload, static_cast<long long>(frames[i].local_id));
        payload += ",\"interior\":";
        payload += frames[i].interior ? "true}" : "false}";
    }
    payload += "],\"nodes\":[";
    for (std::size_t i = 0; i < sorted.size(); ++i) {
        if (i != 0U) payload.push_back(',');
        append_int(payload, static_cast<long long>(frame_of_node[i]));
        const auto& n = *sorted[i];
        for (const float coord : {n.x, n.y, n.z}) {
            payload.push_back(',');
            append_int(payload, std::llround(std::clamp(coord, -4194304.0f, 4194304.0f)));
        }
    }
    payload += "],\"edges\":[";
    for (std::size_t i = 0; i < edges.size(); ++i) {
        if (i != 0U) payload.push_back(',');
        append_int(payload, static_cast<long long>(edges[i].first));
        payload.push_back(',');
        append_int(payload, static_cast<long long>(edges[i].second));
    }
    payload += "],\"doors\":[";
    for (std::size_t i = 0; i < doors.size(); ++i) {
        if (i != 0U) payload.push_back(',');
        append_int(payload, static_cast<long long>(doors[i].first));
        payload.push_back(',');
        append_int(payload, static_cast<long long>(doors[i].second));
    }
    payload.push_back(']');

    BuiltNavGraph built;
    built.signature = format_hex64(fnv1a_64(payload));
    built.body.reserve(payload.size() + 64U);
    built.body += "{\"type\":\"bgl.nav.graph\",\"signature\":\"";
    built.body += built.signature;
    built.body += "\",";
    built.body += payload;
    built.body.push_back('}');

    if (built.body.size() > kMaxBodyBytes) {
        return std::nullopt;
    }

    built.node_count = sorted.size();
    built.frame_count = frames.size();
    built.edge_count = edges.size() + doors.size();
    built.door_edge_count = doors.size();
    built.dangling_links = dangling;
    built.components = comp_sizes.size();
    built.largest_component = largest;
    built.commonwealth_nodes = cw_total;
    built.commonwealth_largest = cw_largest;
    return built;
}

NavGraphCheckResult BglNavGraph::check_remote(client::IHttpTransport& transport,
                                              std::string_view signature,
                                              const client::Cancelled& cancelled) {
    NavGraphCheckResult out;
    if (!is_valid_signature(signature)) {
        out.error = "invalid_signature";
        return out;
    }

    client::HttpRequest req;
    req.method = client::HttpMethod::post;
    req.target = std::string{kUploadPath};
    req.content_type = "application/json";
    req.accept = "application/json";
    req.request_marker = std::string{kRequestMarker};
    req.send_server_origin = true;
    req.body = "{\"type\":\"bgl.nav.graph.check\",\"signature\":\"" + std::string{signature} + "\"}";
    req.timeout_ms = 10'000U;
    req.maximum_response_bytes = 16'384U;

    const auto sent = transport.send(req, cancelled);
    if (sent.failure != client::TransportFailure::none) {
        out.error = "transport_failure";
        return out;
    }
    out.http_status = sent.response.status;
    if (out.http_status != 200) {
        out.error = "http_" + std::to_string(out.http_status);
        return out;
    }
    try {
        const auto parsed = json::parse(sent.response.body, {16384U, 4U, 4096U, 32U, 16U});
        const auto* type = parsed.find("type");
        const auto* known = parsed.find("known");
        if (!type || !type->is_string() || type->as_string() != "bgl.nav.graph.status"
            || !known || !known->is_bool()) {
            out.error = "unexpected_response";
            return out;
        }
        out.ok = true;
        out.known = known->as_bool();
    } catch (...) {
        out.error = "bad_json_response";
    }
    return out;
}

NavGraphUploadResult BglNavGraph::upload_remote(client::IHttpTransport& transport,
                                                const BuiltNavGraph& graph,
                                                const client::Cancelled& cancelled) {
    NavGraphUploadResult out;
    if (!is_valid_signature(graph.signature) || graph.body.empty() || graph.body.size() > kMaxBodyBytes) {
        out.error = "invalid_graph";
        return out;
    }

    client::HttpRequest req;
    req.method = client::HttpMethod::post;
    req.target = std::string{kUploadPath};
    req.content_type = "application/json";
    req.accept = "application/json";
    req.request_marker = std::string{kRequestMarker};
    req.send_server_origin = true;
    req.body = graph.body;
    req.timeout_ms = 30'000U;
    req.maximum_response_bytes = 16'384U;

    const auto sent = transport.send(req, cancelled);
    if (sent.failure != client::TransportFailure::none) {
        out.error = "transport_failure";
        return out;
    }
    out.http_status = sent.response.status;
    if (out.http_status != 200) {
        out.error = "http_" + std::to_string(out.http_status);
        return out;
    }
    try {
        const auto parsed = json::parse(sent.response.body, {16384U, 4U, 4096U, 32U, 16U});
        const auto* known = parsed.find("known");
        if (!known || !known->is_bool() || !known->as_bool()) {
            out.error = "unexpected_response";
            return out;
        }
        out.ok = true;
        out.known = true;
        out.uploaded = true;
        if (const auto* n = parsed.find("nodes"); n && n->is_number()) {
            out.nodes = static_cast<std::size_t>(n->as_uint64());
        }
        if (const auto* e = parsed.find("edges"); e && e->is_number()) {
            out.edges = static_cast<std::size_t>(e->as_uint64());
        }
    } catch (...) {
        out.error = "bad_json_response";
    }
    return out;
}

NavGraphUploadResult BglNavGraph::sync_remote(client::IHttpTransport& transport,
                                              const BuiltNavGraph& graph,
                                              const client::Cancelled& cancelled) {
    const auto check = check_remote(transport, graph.signature, cancelled);
    if (!check.ok) {
        NavGraphUploadResult fail;
        fail.http_status = check.http_status;
        fail.error = check.error;
        return fail;
    }
    if (check.known) {
        NavGraphUploadResult known;
        known.ok = true;
        known.known = true;
        known.uploaded = false;
        known.http_status = 200;
        known.nodes = graph.node_count;
        known.edges = graph.edge_count;
        return known;
    }
    return upload_remote(transport, graph, cancelled);
}

void BglNavGraph::start(std::vector<std::string> plugin_names,
                        std::filesystem::path data_dir,
                        std::optional<std::filesystem::path> cache_file,
                        LogCallback logger) {
    StartInput input;
    input.cache_file = std::move(cache_file);
    input.logger = std::move(logger);
    std::size_t dropped_invalid = 0;
    for (auto& name : plugin_names) {
        if (!NavmeshLinks::is_valid_plugin_name(name)) {
            ++dropped_invalid;
            continue;
        }
        input.plugin_paths.push_back(data_dir / name);
        input.plugin_names.push_back(std::move(name));
    }
    if (dropped_invalid > 0U) {
        log_line(input.logger,
                 "bgl_nav_graph_plugins_dropped reason=invalid_name count=" + std::to_string(dropped_invalid));
    }
    if (input.plugin_names.empty()) {
        return;
    }
    if (input.plugin_names.size() > kMaxPlugins) {
        log_line(input.logger,
                 "bgl_nav_graph_refused reason=too_many_plugins plugins="
                     + std::to_string(input.plugin_names.size())
                     + " limit=" + std::to_string(kMaxPlugins));
        return;
    }

    const auto plugin_count = input.plugin_names.size();
    const auto logger_copy = input.logger;
    {
        std::scoped_lock lock{mutex_};
        if (started_ || stopping_) return;
        started_ = true;
        stop_requested_.store(false, std::memory_order_release);
        worker_ = std::thread([this, input = std::move(input)]() mutable {
            worker_main(std::move(input));
        });
    }

    log_line(logger_copy, "bgl_nav_graph_start plugins=" + std::to_string(plugin_count));
}

void BglNavGraph::on_server_ready(std::string server_base_url, std::uint32_t connect_timeout_ms) {
    if (server_base_url.empty()) return;
    {
        std::scoped_lock lock{mutex_};
        server_base_url_ = std::move(server_base_url);
        server_connect_timeout_ms_ = connect_timeout_ms > 0U ? connect_timeout_ms : 3000U;
        ++server_ready_epoch_;
    }
    wake_.notify_all();
}

void BglNavGraph::stop() {
    std::thread to_join;
    bool became_stopper = false;
    {
        std::scoped_lock lock{mutex_};
        stop_requested_.store(true, std::memory_order_release);
        if (worker_.joinable()) {
            to_join = std::move(worker_);
            stopping_ = true;
            became_stopper = true;
        } else if (!stopping_) {
            started_ = false;
        }
    }
    wake_.notify_all();
    if (to_join.joinable()) {
        to_join.join();
    }
    if (became_stopper) {
        std::scoped_lock lock{mutex_};
        stopping_ = false;
        started_ = false;
    }
}

void BglNavGraph::log_line(const LogCallback& logger, std::string_view message) const {
    if (!logger) return;
    try {
        logger(message);
    } catch (...) {
        // Logging failures must not abort background navmesh upload.
    }
}

void BglNavGraph::worker_main(StartInput input) {
    const auto began = Clock::now();
    std::optional<NavmeshGraphData> graph_data;

    const auto key = compute_cache_key(input.plugin_names, input.plugin_paths);
    const auto key_hash = fnv1a_64(key);
    if (!key.empty() && input.cache_file) {
        if (auto cached = read_cache(*input.cache_file, key_hash)) {
            log_line(input.logger,
                     "bgl_nav_links_cached navmeshes=" + std::to_string(cached->nodes.size())
                         + " ms=" + std::to_string(static_cast<long long>(elapsed_ms(began))));
            graph_data = std::move(cached);
        }
    }

    if (!graph_data) {
        std::vector<NavmeshLinks::Plugin> plugins;
        plugins.reserve(input.plugin_names.size());
        for (std::size_t i = 0; i < input.plugin_names.size(); ++i) {
            plugins.push_back(NavmeshLinks::Plugin{input.plugin_names[i], input.plugin_paths[i]});
        }
        const auto parsed = NavmeshLinks::read(plugins, &stop_requested_);
        if (parsed.stopped || stop_requested_.load(std::memory_order_acquire)) {
            return;
        }
        auto assembled = assemble(parsed);
        log_line(input.logger,
                 "bgl_nav_links_read plugins=" + std::to_string(parsed.plugins_read)
                     + " failed_plugins=" + std::to_string(parsed.plugins_failed)
                     + " navmeshes=" + std::to_string(assembled.nodes.size())
                     + " navmesh_records=" + std::to_string(parsed.navmesh_records)
                     + " failed_records=" + std::to_string(parsed.records_failed)
                     + " load_doors=" + std::to_string(parsed.teleports.size())
                     + " door_links=" + std::to_string(assembled.door_links)
                     + " ms=" + std::to_string(static_cast<long long>(elapsed_ms(began))));
        if (!key.empty() && input.cache_file && parsed.plugins_failed == 0U && !assembled.nodes.empty()) {
            std::string cache_error;
            if (!write_cache(*input.cache_file, key_hash, assembled, &cache_error)) {
                log_line(input.logger,
                         "bgl_nav_links_cache_failed reason="
                             + (cache_error.empty() ? std::string{"unknown"} : cache_error)
                             + " file=" + input.cache_file->string());
            }
        }
        graph_data = std::move(assembled);
    }

    if (stop_requested_.load(std::memory_order_acquire)) return;
    const auto input_plugins = graph_data->plugins.size();
    const auto input_nodes = graph_data->nodes.size();
    const auto built = build(*graph_data);
    graph_data.reset();
    if (!built) {
        log_line(input.logger,
                 "bgl_nav_graph_refused reason=empty_or_over_limit plugins="
                     + std::to_string(input_plugins)
                     + " nodes=" + std::to_string(input_nodes));
        return;
    }

    log_line(input.logger,
             "bgl_nav_graph_ready signature=" + built->signature
                 + " nodes=" + std::to_string(built->node_count)
                 + " frames=" + std::to_string(built->frame_count)
                 + " edges=" + std::to_string(built->edge_count)
                 + " door_edges=" + std::to_string(built->door_edge_count)
                 + " components=" + std::to_string(built->components)
                 + " largest=" + std::to_string(built->largest_component)
                 + " commonwealth_largest=" + std::to_string(built->commonwealth_largest)
                 + " commonwealth_nodes=" + std::to_string(built->commonwealth_nodes)
                 + " bytes=" + std::to_string(built->body.size())
                 + " ms=" + std::to_string(static_cast<long long>(elapsed_ms(began))));

    std::uint64_t handled_epoch = 0;
    const client::Cancelled cancelled = [this]() noexcept {
        return stop_requested_.load(std::memory_order_acquire);
    };

    while (!stop_requested_.load(std::memory_order_acquire)) {
        std::uint64_t target_epoch = 0;
        std::string base_url;
        std::uint32_t timeout_ms = 3000U;
        {
            std::unique_lock lock{mutex_};
            wake_.wait(lock, [this, handled_epoch]() {
                return stop_requested_.load(std::memory_order_acquire) || server_ready_epoch_ != handled_epoch;
            });
            if (stop_requested_.load(std::memory_order_acquire)) return;
            target_epoch = server_ready_epoch_;
            base_url = server_base_url_;
            timeout_ms = server_connect_timeout_ms_;
        }

        if (!is_loopback_base_url(base_url)) {
            log_line(input.logger, "bgl_nav_graph_skipped reason=non_loopback_server");
            handled_epoch = target_epoch;
            continue;
        }

#if defined(_WIN32)
        try {
            client::WinHttpTransport transport{base_url, timeout_ms};
            const auto upload_start = Clock::now();
            const auto res = sync_remote(transport, *built, cancelled);
            if (res.ok && res.uploaded) {
                log_line(input.logger,
                         "bgl_nav_graph_uploaded signature=" + built->signature
                             + " bytes=" + std::to_string(built->body.size())
                             + " nodes=" + std::to_string(res.nodes)
                             + " edges=" + std::to_string(res.edges)
                             + " ms=" + std::to_string(static_cast<long long>(elapsed_ms(upload_start))));
            } else if (res.ok && res.known) {
                log_line(input.logger, "bgl_nav_graph_known signature=" + built->signature);
            } else {
                log_line(input.logger,
                         "bgl_nav_graph_upload_failed status=" + std::to_string(res.http_status)
                             + " error=" + res.error);
            }
        } catch (const std::exception& error) {
            log_line(input.logger, std::string{"bgl_nav_graph_upload_failed error="} + error.what());
        }
#else
        (void)timeout_ms;
        (void)cancelled;
#endif
        handled_epoch = target_epoch;
    }
}

}  // namespace synth::features::bgl
