// Unit tests for Fallout 4 ESM/ESP/ESL binary navmesh reader (NavmeshLinks),
// Background Life navmesh graph builder + binary cache + HTTP sync contract (BglNavGraph),
// and optional real Fallout 4 Data verification (--fo4-data <DataDir>).
#include "features/bgl/BglNavGraph.h"
#include "features/bgl/NavmeshLinks.h"
#include "net/http.hpp"
#include "protocol/json.hpp"

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <cstring>
#include <filesystem>
#include <fstream>
#include <iostream>
#include <mutex>
#include <span>
#include <string>
#include <string_view>
#include <thread>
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

void write_f32(std::vector<std::uint8_t>& buf, float v) {
    std::uint32_t bits{};
    std::memcpy(&bits, &v, sizeof(bits));
    write_u32(buf, bits);
}

void write_tag(std::vector<std::uint8_t>& buf, const char (&sig)[5]) {
    for (int i = 0; i < 4; ++i) buf.push_back(static_cast<std::uint8_t>(sig[i]));
}

void write_subrecord(std::vector<std::uint8_t>& buf, const char (&sig)[5], std::span<const std::uint8_t> data) {
    write_tag(buf, sig);
    write_u16(buf, static_cast<std::uint16_t>(data.size()));
    buf.insert(buf.end(), data.begin(), data.end());
}

// Wraps bytes in an RFC 1950 zlib stream with an uncompressed (stored) DEFLATE block.
std::vector<std::uint8_t> zlib_stored_wrap(std::span<const std::uint8_t> raw) {
    std::vector<std::uint8_t> out;
    out.push_back(0x78U);
    out.push_back(0x01U);
    std::size_t offset = 0;
    do {
        const std::size_t chunk = std::min<std::size_t>(65535U, raw.size() - offset);
        const bool last = (offset + chunk >= raw.size());
        out.push_back(last ? 0x01U : 0x00U);
        const auto len = static_cast<std::uint16_t>(chunk);
        const auto nlen = static_cast<std::uint16_t>(~len);
        write_u16(out, len);
        write_u16(out, nlen);
        out.insert(out.end(), raw.begin() + static_cast<std::ptrdiff_t>(offset),
                   raw.begin() + static_cast<std::ptrdiff_t>(offset + chunk));
        offset += chunk;
    } while (offset < raw.size());
    std::uint32_t s1 = 1U;
    std::uint32_t s2 = 0U;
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

std::vector<std::uint8_t> make_record(const char (&sig)[5], std::uint32_t flags, std::uint32_t form_id,
                                      std::span<const std::uint8_t> body, bool compress = false) {
    std::vector<std::uint8_t> payload;
    if (compress) {
        flags |= 0x00040000U;
        write_u32(payload, static_cast<std::uint32_t>(body.size()));
        const auto z = zlib_stored_wrap(body);
        payload.insert(payload.end(), z.begin(), z.end());
    } else {
        payload.assign(body.begin(), body.end());
    }
    std::vector<std::uint8_t> rec;
    write_tag(rec, sig);
    write_u32(rec, static_cast<std::uint32_t>(payload.size()));
    write_u32(rec, flags);
    write_u32(rec, form_id);
    write_u32(rec, 0U);
    write_u32(rec, 0U);
    rec.insert(rec.end(), payload.begin(), payload.end());
    return rec;
}

std::vector<std::uint8_t> make_grup(const char (&label)[5], std::uint32_t group_type,
                                    std::span<const std::uint8_t> content) {
    std::vector<std::uint8_t> g;
    write_tag(g, "GRUP");
    write_u32(g, static_cast<std::uint32_t>(24U + content.size()));
    write_tag(g, label);
    write_u32(g, group_type);
    write_u32(g, 0U);
    write_u32(g, 0U);
    g.insert(g.end(), content.begin(), content.end());
    return g;
}

std::vector<std::uint8_t> make_tes4(std::uint32_t flags, const std::vector<std::string>& masters) {
    std::vector<std::uint8_t> body;
    std::vector<std::uint8_t> hedr(12U, 0U);
    write_subrecord(body, "HEDR", hedr);
    for (const auto& m : masters) {
        std::vector<std::uint8_t> bytes(m.begin(), m.end());
        bytes.push_back(0U);
        write_subrecord(body, "MAST", bytes);
    }
    return make_record("TES4", flags, 0U, body);
}

std::vector<std::uint8_t> make_nvmi(std::uint32_t navmesh_id, float x, float y, float z,
                                    const std::vector<std::uint32_t>& first_links,
                                    const std::vector<std::uint32_t>& doors,
                                    std::uint32_t world_id, std::uint32_t cell_id,
                                    bool with_extra = false) {
    std::vector<std::uint8_t> d;
    write_u32(d, navmesh_id);
    write_u32(d, 0U);  // unknown
    write_f32(d, x);
    write_f32(d, y);
    write_f32(d, z);
    write_u32(d, 0U);  // unknown
    write_u32(d, static_cast<std::uint32_t>(first_links.size()));
    for (const auto id : first_links) write_u32(d, id);
    write_u32(d, 0U);  // second list count
    write_u32(d, static_cast<std::uint32_t>(doors.size()));
    for (const auto door : doors) {
        write_u32(d, 0U);
        write_u32(d, door);
    }
    d.push_back(with_extra ? 1U : 0U);
    if (with_extra) {
        d.insert(d.end(), 24U, 0U);
        write_u32(d, 1U);
        d.insert(d.end(), 6U, 0U);
        write_u32(d, 1U);
        d.insert(d.end(), 12U, 0U);
    }
    write_u32(d, 0U);  // space word
    write_u32(d, world_id);
    write_u32(d, cell_id);
    return d;
}

std::vector<std::uint8_t> make_nvnm(std::uint32_t world_id, std::uint32_t cell_id,
                                    const std::vector<std::uint32_t>& edge_links) {
    std::vector<std::uint8_t> d;
    write_u32(d, 15U);  // Fallout 4 version 15
    write_u32(d, 0U);
    write_u32(d, world_id);
    write_u32(d, cell_id);
    write_u32(d, 1U);  // 1 vertex (12 bytes)
    d.insert(d.end(), 12U, 0U);
    write_u32(d, 1U);  // 1 triangle (21 bytes)
    d.insert(d.end(), 21U, 0U);
    write_u32(d, static_cast<std::uint32_t>(edge_links.size()));
    for (const auto link : edge_links) {
        write_u32(d, 0U);
        write_u32(d, link);
        d.push_back(0U);
        d.push_back(0U);
        d.push_back(0U);
    }
    d.insert(d.end(), 64U, 0U);  // trailing opaque geometry (>= 58 bytes)
    return d;
}

std::vector<std::uint8_t> make_xtel(std::uint32_t dest_door_id) {
    std::vector<std::uint8_t> d(36U, 0U);
    d[0] = static_cast<std::uint8_t>(dest_door_id & 0xFFU);
    d[1] = static_cast<std::uint8_t>((dest_door_id >> 8) & 0xFFU);
    d[2] = static_cast<std::uint8_t>((dest_door_id >> 16) & 0xFFU);
    d[3] = static_cast<std::uint8_t>((dest_door_id >> 24) & 0xFFU);
    return d;
}

bool write_file(const std::filesystem::path& path, const std::vector<std::uint8_t>& bytes) {
    std::ofstream out(path, std::ios::binary | std::ios::trunc);
    return static_cast<bool>(out.write(reinterpret_cast<const char*>(bytes.data()),
                                       static_cast<std::streamsize>(bytes.size())));
}

void test_synthetic_plugins_cache_and_http_sync() {
    const auto tmp = std::filesystem::temp_directory_path() / "synth-bgl-nav-graph-unit-test";
    std::error_code ec;
    std::filesystem::remove_all(tmp, ec);
    std::filesystem::create_directories(tmp, ec);

    // Master plugin Fallout4.esm:
    // - Navmesh 0x000100 (exterior Commonwealth 0x3C) at (0,0,0), NVMI link -> 0x000101
    // - Navmesh 0x000101 (exterior Commonwealth 0x3C) at (5000,0,0), NAVM (compressed!) link -> 0x000102, door 0x000200
    // - Navmesh 0x000102 (exterior Commonwealth 0x3C) at (5000,5000,0), with extra=1 NVMI branch
    // - Navmesh 0x000103 (interior cell 0x000500) at (100,200,0), door 0x000201
    // - Navmesh 0x000104 (exterior Commonwealth 0x3C) at (9000,0,0), later deleted by Patch.esp
    // - REFR door 0x000200 -> XTEL 0x000201
    std::vector<std::uint8_t> master_bytes;
    auto append = [](std::vector<std::uint8_t>& dst, const std::vector<std::uint8_t>& src) {
        dst.insert(dst.end(), src.begin(), src.end());
    };
    append(master_bytes, make_tes4(0x00000001U, {}));

    // Unrelated top-level group skipped by seekg.
    std::vector<std::uint8_t> dummy_misc(64U, 0xAAU);
    append(master_bytes, make_grup("MISC", 0U, dummy_misc));

    // NAVI group
    std::vector<std::uint8_t> navi_body;
    std::vector<std::uint8_t> nver(4U, 0U);
    nver[0] = 15U;
    write_subrecord(navi_body, "NVER", nver);
    write_subrecord(navi_body, "NVMI", make_nvmi(0x000100U, 0.0f, 0.0f, 0.0f, {0x000101U}, {}, 0x00003CU, 0U));
    write_subrecord(navi_body, "NVMI", make_nvmi(0x000101U, 5000.0f, 0.0f, 0.0f, {}, {0x000200U}, 0x00003CU, 0U));
    write_subrecord(navi_body, "NVMI", make_nvmi(0x000102U, 5000.0f, 5000.0f, 0.0f, {}, {}, 0x00003CU, 0U, true));
    write_subrecord(navi_body, "NVMI", make_nvmi(0x000103U, 100.0f, 200.0f, 0.0f, {}, {0x000201U}, 0U, 0x000500U));
    write_subrecord(navi_body, "NVMI", make_nvmi(0x000104U, 9000.0f, 0.0f, 0.0f, {0x000100U}, {}, 0x00003CU, 0U));
    append(master_bytes, make_grup("NAVI", 0U, make_record("NAVI", 0U, 0x0000FFU, navi_body)));

    // WRLD group containing nested NAVM (compressed) and REFR (door teleport)
    std::vector<std::uint8_t> wrld_content;
    {
        std::vector<std::uint8_t> navm_body;
        write_subrecord(navm_body, "NVNM", make_nvnm(0x00003CU, 0U, {0x000102U, 0x009999U}));  // 0x009999 is dangling
        append(wrld_content, make_record("NAVM", 0U, 0x000101U, navm_body, true));
    }
    {
        std::vector<std::uint8_t> refr_body;
        write_subrecord(refr_body, "XTEL", make_xtel(0x000201U));
        append(wrld_content, make_record("REFR", 0U, 0x000200U, refr_body));
    }
    append(master_bytes, make_grup("WRLD", 0U, wrld_content));

    const auto master_path = tmp / "Fallout4.esm";
    check(write_file(master_path, master_bytes), "Write synthetic Fallout4.esm");

    // Override plugin Patch.esp: deletes navmesh 0x000104 (master index 0).
    std::vector<std::uint8_t> patch_bytes;
    append(patch_bytes, make_tes4(0U, {"Fallout4.esm"}));
    append(patch_bytes, make_grup("WRLD", 0U, make_record("NAVM", 0x00000020U, 0x000104U, {})));
    const auto patch_path = tmp / "Patch.esp";
    check(write_file(patch_path, patch_bytes), "Write synthetic Patch.esp");

    // Light plugin Addon.esl: adds interior navmesh 0x01000801 in interior cell 0x01000810 linked to 0x000103 via NVMI.
    std::vector<std::uint8_t> esl_bytes;
    append(esl_bytes, make_tes4(0x00000200U, {"Fallout4.esm"}));
    {
        std::vector<std::uint8_t> esl_navi;
        write_subrecord(esl_navi, "NVER", nver);
        write_subrecord(esl_navi, "NVMI", make_nvmi(0x01000801U, 300.0f, 400.0f, 0.0f, {0x000103U}, {}, 0U, 0x01000810U));
        append(esl_bytes, make_grup("NAVI", 0U, make_record("NAVI", 0U, 0x01000800U, esl_navi)));
    }
    const auto esl_path = tmp / "Addon.esl";
    check(write_file(esl_path, esl_bytes), "Write synthetic Addon.esl");

    // Read all three plugins in load order.
    const std::vector<NavmeshLinks::Plugin> plugins{
        {"Fallout4.esm", master_path},
        {"Patch.esp", patch_path},
        {"Addon.esl", esl_path},
    };
    const auto parsed = NavmeshLinks::read(plugins);
    check(!parsed.stopped && parsed.plugins_read == 3U && parsed.plugins_failed == 0U && parsed.records_failed == 0U,
          "Read 3 synthetic plugins cleanly");
    check(parsed.deleted.contains(pack_form_key(0U, 0x000104U)), "Deleted NAVM tracked");
    check(parsed.teleports.size() == 1U, "XTEL teleport parsed");

    const auto assembled = BglNavGraph::assemble(parsed);
    check(assembled.nodes.size() == 5U, "Deleted navmesh excluded, 5 surviving nodes");
    check(assembled.door_links == 1U, "1 door portal link assembled");

    const auto built = BglNavGraph::build(assembled);
    check(built.has_value(), "Build graph succeeded");
    check(built->signature.size() == 16U, "16-hex signature generated");
    check(built->node_count == 5U, "5 nodes in built graph");
    check(built->frame_count == 3U, "3 frames (Commonwealth, master interior, esl interior)");
    check(built->edge_count == 4U, "4 total edges (3 navmesh links + 1 door)");
    check(built->door_edge_count == 1U, "1 door edge");
    check(built->dangling_links == 1U, "1 dangling link counted and dropped");
    check(built->components == 1U && built->largest_component == 5U, "All 5 nodes connected into 1 component");
    check(built->commonwealth_nodes == 3U && built->commonwealth_largest == 3U, "3 Commonwealth nodes connected");

    // Verify JSON structure matches One Frame Contract.
    const auto json_doc = synth::json::parse(built->body, {65536U, 6U, 4096U, 64U, 32U});
    check(json_doc.find("type")->as_string() == "bgl.nav.graph", "JSON type is bgl.nav.graph");
    check(json_doc.find("signature")->as_string() == built->signature, "JSON signature matches");
    check(json_doc.find("plugins")->as_array().size() == 3U, "JSON plugins has 3 entries");
    check(json_doc.find("frames")->as_array().size() == 3U, "JSON frames has 3 entries");
    const auto& f0 = json_doc.find("frames")->as_array()[0];
    check(f0.find("plugin")->as_string() == "fallout4.esm"
              && f0.find("local")->as_uint64() == 0x3CU
              && !f0.find("interior")->as_bool(),
          "Frame 0 matches One Frame Contract");
    check(json_doc.find("nodes")->as_array().size() == 20U, "20 ints for 5 nodes");
    check(json_doc.find("edges")->as_array().size() == 6U, "6 ints for 3 navmesh links");
    check(json_doc.find("doors")->as_array().size() == 2U, "2 ints for 1 door link");

    // Verify binary cache round-trip & invalidation.
    const auto cache_file = tmp / "synth_navmesh_links.bin";
    const auto key = BglNavGraph::compute_cache_key({"Fallout4.esm", "Patch.esp", "Addon.esl"},
                                                    {master_path, patch_path, esl_path});
    check(!key.empty(), "Cache key computed");
    const auto key_hash = BglNavGraph::fnv1a_64(key);
    check(BglNavGraph::write_cache(cache_file, key_hash, assembled), "Write cache succeeded");
    const auto cached = BglNavGraph::read_cache(cache_file, key_hash);
    check(cached.has_value() && cached->nodes.size() == assembled.nodes.size(), "Read cache matches");
    const auto built_from_cache = BglNavGraph::build(*cached);
    check(built_from_cache.has_value() && built_from_cache->signature == built->signature,
          "Cached graph builds identical signature");
    check(!BglNavGraph::read_cache(cache_file, key_hash ^ 1ULL).has_value(), "Wrong cache key rejected");

    // Verify HTTP sync_remote contract with mock transport.
    struct MockTransport final : public synth::client::IHttpTransport {
        std::vector<synth::client::HttpRequest> sent;
        std::vector<synth::client::HttpResult> replies;
        synth::client::HttpResult send(const synth::client::HttpRequest& req,
                                       const synth::client::Cancelled&) override {
            sent.push_back(req);
            if (replies.empty()) return {synth::client::TransportFailure::server_unavailable, {}};
            auto next = replies.front();
            replies.erase(replies.begin());
            return next;
        }
        void cancel_all() noexcept override {}
    };

    // Case 1: check returns known: false -> uploads graph with X-Synth-Request: bgl-nav-graph.
    {
        MockTransport http;
        http.replies.push_back({synth::client::TransportFailure::none,
                                {200, "application/json",
                                 R"({"type":"bgl.nav.graph.status","signature":")" + built->signature + R"(","known":false})"}});
        http.replies.push_back({synth::client::TransportFailure::none,
                                {200, "application/json",
                                 R"({"type":"bgl.nav.graph.stored","signature":")" + built->signature + R"(","known":true,"nodes":5,"edges":4})"}});
        const auto res = BglNavGraph::sync_remote(http, *built);
        check(res.ok && res.known && res.uploaded && res.nodes == 5U && res.edges == 4U,
              "sync_remote uploads when check returns known=false");
        check(http.sent.size() == 2U, "2 HTTP calls made (check + upload)");
        check(http.sent[0].target == "/api/v1/bgl/nav-graph"
                  && http.sent[0].request_marker == "bgl-nav-graph"
                  && http.sent[0].send_server_origin,
              "Check request carries target, X-Synth-Request marker, and Origin");
        check(http.sent[1].target == "/api/v1/bgl/nav-graph"
                  && http.sent[1].request_marker == "bgl-nav-graph"
                  && http.sent[1].body == built->body,
              "Upload request carries target, X-Synth-Request marker, and exact body");
    }

    // Case 2: check returns known: true -> skips upload.
    {
        MockTransport http;
        http.replies.push_back({synth::client::TransportFailure::none,
                                {200, "application/json",
                                 R"({"type":"bgl.nav.graph.status","signature":")" + built->signature + R"(","known":true})"}});
        const auto res = BglNavGraph::sync_remote(http, *built);
        check(res.ok && res.known && !res.uploaded && http.sent.size() == 1U,
              "sync_remote skips upload when check returns known=true");
    }

    // Case 3: server refuses with 403 -> returns failure cleanly.
    {
        MockTransport http;
        http.replies.push_back({synth::client::TransportFailure::none,
                                {403, "application/json", R"({"ok":false,"code":"forbidden"})"}});
        const auto res = BglNavGraph::sync_remote(http, *built);
        check(!res.ok && res.http_status == 403 && http.sent.size() == 1U,
              "sync_remote handles 403 refusal cleanly");
    }

    // Verify plugin name validation rejects traversal and bad extensions.
    check(NavmeshLinks::is_valid_plugin_name("Fallout4.esm"), "Accepts Fallout4.esm");
    check(NavmeshLinks::is_valid_plugin_name("Addon.esl"), "Accepts Addon.esl");
    check(!NavmeshLinks::is_valid_plugin_name("../Fallout4.esm"), "Rejects path traversal");
    check(!NavmeshLinks::is_valid_plugin_name("Bad:Name.esp"), "Rejects colon in plugin name");
    check(!NavmeshLinks::is_valid_plugin_name("Notes.txt"), "Rejects non-plugin extension");

    // Verify early stop token halts reading.
    {
        std::atomic_bool stop{true};
        const auto stopped = NavmeshLinks::read(plugins, &stop);
        check(stopped.stopped && stopped.plugins_read == 0U, "Stop flag cancels plugin read immediately");
    }

    // Verify mixed light (.esl) and full (.esp) plugins respect load order (last-wins).
    {
        auto make_override_plugin = [&](std::uint32_t tes4_flags, float x, float y, float z) {
            std::vector<std::uint8_t> bytes;
            append(bytes, make_tes4(tes4_flags, {"Fallout4.esm"}));
            std::vector<std::uint8_t> navi;
            std::vector<std::uint8_t> nver(4U, 0U);
            nver[0] = 15U;
            write_subrecord(navi, "NVER", nver);
            // Master index 0 (0x00xxxxxx) overrides Fallout4.esm:0x000100.
            write_subrecord(navi, "NVMI", make_nvmi(0x00000100U, x, y, z, {}, {}, 0x0000003CU, 0U));
            append(bytes, make_grup("NAVI", 0U, make_record("NAVI", 0U, 0x01000800U, navi)));
            return bytes;
        };

        const auto light_path = tmp / "EarlyLight.esl";
        const auto full_path = tmp / "LateFull.esp";
        check(write_file(light_path, make_override_plugin(0x00000200U, 111.0f, 222.0f, 333.0f)),
              "Wrote EarlyLight.esl");
        check(write_file(full_path, make_override_plugin(0x00000000U, 999.0f, 888.0f, 777.0f)),
              "Wrote LateFull.esp");

        // Order A: light plugin before full plugin -> full plugin must win.
        const auto order_a = NavmeshLinks::read({
            {"Fallout4.esm", master_path},
            {"EarlyLight.esl", light_path},
            {"LateFull.esp", full_path},
        });
        const auto nav_key = pack_form_key(0U, 0x000100U);
        const auto it_a = order_a.navigation.find(nav_key);
        check(it_a != order_a.navigation.end() && it_a->second.x == 999.0f && it_a->second.y == 888.0f,
              "Full plugin loaded after light plugin wins override");

        // Order B: full plugin before light plugin -> light plugin must win.
        const auto order_b = NavmeshLinks::read({
            {"Fallout4.esm", master_path},
            {"LateFull.esp", full_path},
            {"EarlyLight.esl", light_path},
        });
        const auto it_b = order_b.navigation.find(nav_key);
        check(it_b != order_b.navigation.end() && it_b->second.x == 111.0f && it_b->second.y == 222.0f,
              "Light plugin loaded after full plugin wins override");
    }

    // Verify >512 plugins build without silent truncation, and >4096 plugins are refused cleanly.
    {
        NavmeshGraphData many;
        many.plugins.reserve(520U);
        for (std::size_t i = 0; i < 520U; ++i) {
            many.plugins.push_back("mod" + std::to_string(i) + (i % 2U == 0U ? ".esl" : ".esp"));
        }
        NavmeshNode n;
        n.id = pack_form_key(519U, 0x000100U);
        n.frame = pack_form_key(0U, 0x00003CU);
        n.interior = false;
        n.x = 1.0f;
        n.y = 2.0f;
        n.z = 3.0f;
        many.nodes.push_back(n);
        const auto built_many = BglNavGraph::build(many);
        check(built_many.has_value() && built_many->node_count == 1U,
              "Load order with 520 plugins builds without 512-plugin cutoff");

        NavmeshGraphData too_many = many;
        while (too_many.plugins.size() <= BglNavGraph::kMaxPlugins) {
            too_many.plugins.push_back("extra" + std::to_string(too_many.plugins.size()) + ".esl");
        }
        check(!BglNavGraph::build(too_many).has_value(),
              "Load order exceeding 4096 plugins is refused by build()");

        std::vector<std::string> logged;
        BglNavGraph::instance().start(too_many.plugins, tmp, std::nullopt, [&](std::string_view msg) {
            logged.emplace_back(msg);
        });
        bool refused_logged = false;
        for (const auto& line : logged) {
            if (line.find("bgl_nav_graph_refused reason=too_many_plugins") != std::string::npos) {
                refused_logged = true;
            }
        }
        check(refused_logged, "start() logs refusal when plugin count exceeds 4096");
    }

    // Verify cache write failure returns error reason and worker logs bgl_nav_links_cache_failed,
    // and verify stop() during wait returns cleanly without hanging across repeated cycles.
    {
        const auto unwritable_cache = tmp / "cache_is_a_directory";
        std::filesystem::create_directories(unwritable_cache, ec);
        check(write_file(unwritable_cache / "sentinel.bin", {0x01U}), "Wrote non-empty directory sentinel");
        std::string write_err;
        check(!BglNavGraph::write_cache(unwritable_cache, key_hash, assembled, &write_err) && !write_err.empty(),
              "write_cache returns false with non-empty reason when target is a directory");

        for (int cycle = 0; cycle < 5; ++cycle) {
            std::mutex log_mu;
            std::condition_variable log_cv;
            bool ready = false;
            bool cache_fail_logged = false;
            BglNavGraph::instance().start(
                {"Fallout4.esm", "Patch.esp"},
                tmp,
                cycle == 0 ? std::optional<std::filesystem::path>{unwritable_cache} : std::nullopt,
                [&](std::string_view msg) {
                    std::scoped_lock lock{log_mu};
                    if (msg.find("bgl_nav_links_cache_failed") != std::string_view::npos) {
                        cache_fail_logged = true;
                    }
                    if (msg.find("bgl_nav_graph_ready") != std::string_view::npos) {
                        ready = true;
                        log_cv.notify_all();
                    }
                });
            {
                std::unique_lock lock{log_mu};
                log_cv.wait_for(lock, std::chrono::seconds(5), [&]() { return ready; });
            }
            check(ready, "Worker reached ready/wait state before stop()");
            if (cycle == 0) {
                check(cache_fail_logged, "Worker logged bgl_nav_links_cache_failed on unwritable cache path");
            }
            BglNavGraph::instance().stop();
        }

        // Overlapping start() during stop() must stay rejected until the previous worker has joined.
        for (int cycle = 0; cycle < 5; ++cycle) {
            std::mutex log_mu;
            std::condition_variable log_cv;
            bool ready = false;
            BglNavGraph::instance().start(
                {"Fallout4.esm", "Patch.esp"},
                tmp,
                std::nullopt,
                [&](std::string_view msg) {
                    if (msg.find("bgl_nav_graph_ready") != std::string_view::npos) {
                        std::scoped_lock lock{log_mu};
                        ready = true;
                        log_cv.notify_all();
                    }
                });
            {
                std::unique_lock lock{log_mu};
                log_cv.wait_for(lock, std::chrono::seconds(5), [&]() { return ready; });
            }
            check(ready, "Worker reached ready/wait state before overlapping start/stop");

            std::atomic_bool keep_hammering{true};
            std::thread starter([&]() {
                while (keep_hammering.load(std::memory_order_acquire)) {
                    BglNavGraph::instance().start({"Fallout4.esm", "Patch.esp"}, tmp, std::nullopt);
                }
            });
            BglNavGraph::instance().stop();
            keep_hammering.store(false, std::memory_order_release);
            starter.join();
            // Ensure clean state after any post-stop restart from starter thread.
            BglNavGraph::instance().stop();
        }
    }

    std::filesystem::remove_all(tmp, ec);
}

void run_real_fo4_verification(const std::filesystem::path& data_dir) {
    const std::vector<std::string> base_names = {"Fallout4.esm"};
    std::vector<NavmeshLinks::Plugin> base_plugins;
    for (const auto& name : base_names) {
        base_plugins.push_back({name, data_dir / name});
    }
    const auto base_parsed = NavmeshLinks::read(base_plugins);
    check(!base_parsed.stopped && base_parsed.plugins_read == 1U && base_parsed.plugins_failed == 0U
              && base_parsed.records_failed == 0U,
          "Real Fallout4.esm read with 0 failed records");
    const auto base_assembled = BglNavGraph::assemble(base_parsed);
    const auto base_built = BglNavGraph::build(base_assembled);
    check(base_built.has_value(), "Real Fallout4.esm graph built");
    if (base_built) {
        std::cout << "REAL Fallout4.esm: sig=" << base_built->signature
                  << " nodes=" << base_built->node_count
                  << " frames=" << base_built->frame_count
                  << " edges=" << base_built->edge_count
                  << " doors=" << base_built->door_edge_count
                  << " dangling=" << base_built->dangling_links
                  << " components=" << base_built->components
                  << " largest=" << base_built->largest_component
                  << " cw_nodes=" << base_built->commonwealth_nodes
                  << " cw_largest=" << base_built->commonwealth_largest
                  << " bytes=" << base_built->body.size() << "\n";
        // Match verified Fallout4.esm metrics (NavmeshReader.php README: 7799 nodes, 324 frames, 10402 edges, 425 doors, 988 components, 6407 largest).
        check(base_built->node_count == 7799U, "Real Fallout4.esm node count == 7799");
        check(base_built->frame_count == 324U, "Real Fallout4.esm frame count == 324");
        check(base_built->edge_count == 10402U, "Real Fallout4.esm edge count == 10402");
        check(base_built->door_edge_count == 425U, "Real Fallout4.esm door edge count == 425");
        check(base_built->components == 988U, "Real Fallout4.esm components == 988");
        check(base_built->largest_component == 6407U, "Real Fallout4.esm largest component == 6407");
    }

    // Also test full DLC load order when present on disk.
    const std::vector<std::string> dlc_names = {
        "Fallout4.esm", "DLCRobot.esm", "DLCworkshop01.esm", "DLCCoast.esm",
        "DLCworkshop02.esm", "DLCworkshop03.esm", "DLCNukaWorld.esm",
    };
    std::vector<NavmeshLinks::Plugin> full_plugins;
    for (const auto& name : dlc_names) {
        std::error_code ec;
        if (std::filesystem::is_regular_file(data_dir / name, ec)) {
            full_plugins.push_back({name, data_dir / name});
        }
    }
    if (full_plugins.size() == dlc_names.size()) {
        const auto full_parsed = NavmeshLinks::read(full_plugins);
        check(!full_parsed.stopped && full_parsed.plugins_read == dlc_names.size()
                  && full_parsed.plugins_failed == 0U && full_parsed.records_failed == 0U,
              "Real full Fallout 4 + DLC load order read with 0 failed records");
        const auto full_built = BglNavGraph::build(BglNavGraph::assemble(full_parsed));
        check(full_built.has_value(), "Real full DLC graph built");
        if (full_built) {
            std::cout << "REAL Full DLC: sig=" << full_built->signature
                      << " nodes=" << full_built->node_count
                      << " frames=" << full_built->frame_count
                      << " edges=" << full_built->edge_count
                      << " doors=" << full_built->door_edge_count
                      << " dangling=" << full_built->dangling_links
                      << " components=" << full_built->components
                      << " largest=" << full_built->largest_component
                      << " bytes=" << full_built->body.size() << "\n";
            // Verified real Fallout 4 + 6 DLC counts: 12305 nodes, 401 frames, 15871 edges, 519 doors, 5 dangling.
            check(full_built->node_count == 12305U, "Real full DLC node count == 12305");
            check(full_built->frame_count == 401U, "Real full DLC frame count == 401");
            check(full_built->edge_count == 15871U, "Real full DLC edge count == 15871");
            check(full_built->door_edge_count == 519U, "Real full DLC door edge count == 519");
            check(full_built->dangling_links == 5U, "Real full DLC dangling links == 5");
        }
    }
}

}  // namespace

int main(int argc, char** argv) {
    test_synthetic_plugins_cache_and_http_sync();

    if (argc >= 3 && std::string_view{argv[1]} == "--fo4-data") {
        run_real_fo4_verification(argv[2]);
    }

    if (failures > 0) {
        std::cerr << failures << " test(s) failed.\n";
        return 1;
    }
    std::cout << "synth-bgl-nav-graph-tests passed.\n";
    return 0;
}
