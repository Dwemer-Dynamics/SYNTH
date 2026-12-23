#include "features/settings/NativeGlobals.h"
#include "features/settings/NativeStars.h"
#include "features/settings/StarBridge.h"
#include "features/settings/StarSession.h"
#include "core/cancellation.hpp"
#include "core/task_lanes.hpp"

#include <atomic>
#include <chrono>
#include <iostream>
#include <stdexcept>
#include <string>
#include <thread>
#include <vector>

namespace {

using namespace std::chrono_literals;
using namespace synth::client;
namespace json = synth::json;

int assertions = 0;

#define CHECK(condition)                                                                        \
    do {                                                                                        \
        ++assertions;                                                                           \
        if (!(condition)) {                                                                     \
            throw std::runtime_error{std::string{"CHECK failed: "} + #condition + " at " +     \
                                     __FILE__ + ":" + std::to_string(__LINE__)};                \
        }                                                                                       \
    } while (false)

template <class Exception, class Function>
void check_throws(Function&& function) {
    ++assertions;
    try {
        std::forward<Function>(function)();
    } catch (const Exception&) {
        return;
    }
    throw std::runtime_error{"expected exception was not thrown"};
}

json::Value::Object defaultValues() {
    json::Value::Object v;
    for (auto key : globalSwitches) v.emplace_back(std::string{key}, false);
    for (const auto& s : globalSettings) {
        if (s.flag) v.emplace_back(std::string{s.key}, false);
        else if (!s.options.front().empty()) v.emplace_back(std::string{s.key}, std::string{s.options.front()});
        else v.emplace_back(std::string{s.key}, s.minimum);
    }
    return v;
}

std::string hex64(char ch) { return std::string(64, ch); }

std::vector<std::string> defaultFavorites18() {
    return {
        "CHAT_MODE", "REPLY_LANGUAGE", "PLAYER_TTS", "PLAYER_VOICE_ID", "PLAYER_RESPEECH",
        "PLAYER_MENU_VOICE", "NARRATOR_INLINE_NARRATION_MODE", "RECHAT_P", "RECHAT_H",
        "CONVERSATIONS_BACKGROUND", "RPG_COMMENTS_MAX_PER_10_MINUTES",
        "RPG_COMMENTS_COMPANION_CHANCE", "BORED_EVENT", "SPEECH_OPEN_MIC",
        "SPEECH_OPEN_MIC_NPC_POLICY", "SPEECH_OPEN_MIC_COMBAT_PAUSE",
        "VISION_BACKGROUND_PLACES", "VISION_BACKGROUND_NPCS",
    };
}

json::Value::Array toArray(const std::vector<std::string>& items) {
    json::Value::Array out;
    for (const auto& item : items) out.emplace_back(item);
    return out;
}

void test_native_globals_42_settings_and_favorites_v2() {
    CHECK(globalSwitches.size() == 8);
    CHECK(globalSettings.size() == 34);

    // Valid & invalid favorite key syntax.
    CHECK(NativeGlobals::validFavoriteKey("CHAT_MODE"));
    CHECK(NativeGlobals::validFavoriteKey("FEATURES@MEMORY_EMBEDDING@ENABLED"));
    CHECK(NativeGlobals::validFavoriteKey(std::string(64, 'A')));
    CHECK(!NativeGlobals::validFavoriteKey(""));
    CHECK(!NativeGlobals::validFavoriteKey(std::string(65, 'A')));
    CHECK(!NativeGlobals::validFavoriteKey("lowercase"));
    CHECK(!NativeGlobals::validFavoriteKey("1_LEADING_DIGIT"));
    CHECK(!NativeGlobals::validFavoriteKey("TRAILING@"));
    CHECK(!NativeGlobals::validFavoriteKey("DOUBLE@@AT"));
    CHECK(!NativeGlobals::validFavoriteKey("BAD@1DIGIT"));
    CHECK(!NativeGlobals::validFavoriteKey("<script>alert(1)</script>"));

    // Encode & project round-trip covering all 12 new settings including REPLY_LANGUAGE index 11 ('ko').
    auto values = defaultValues();
    auto setVal = [&](std::string_view key, json::Value val) {
        for (auto& [k, v] : values) {
            if (k == key) { v = std::move(val); return; }
        }
        throw std::runtime_error{"key not found"};
    };
    setVal("BGL_ENABLED", true);
    setVal("REPLY_LANGUAGE", "ko");
    setVal("RECHAT_P", std::uint64_t{75});
    setVal("RECHAT_H", std::uint64_t{4});
    setVal("CONVERSATIONS_BACKGROUND", true);
    setVal("RPG_COMMENTS_MAX_PER_10_MINUTES", std::uint64_t{12});
    setVal("RPG_COMMENTS_COMPANION_CHANCE", std::uint64_t{55});
    setVal("BORED_EVENT", std::uint64_t{25});
    setVal("SPEECH_OPEN_MIC", "on");
    setVal("SPEECH_OPEN_MIC_NPC_POLICY", "ignore");
    setVal("SPEECH_OPEN_MIC_COMBAT_PAUSE", true);
    setVal("VISION_BACKGROUND_PLACES", true);
    setVal("VISION_BACKGROUND_NPCS", true);

    const std::string code = NativeGlobals::encode(json::Value{values});
    CHECK(NativeGlobals::validCode(code));
    CHECK(NativeGlobals::project(code) == values);

    // Out-of-range REPLY_LANGUAGE index 12 rejected.
    CHECK(!NativeGlobals::validCode("00000000:0:0:0:0:0:0:0:0:0:1:0:0:0:0:0:0:1:1:1:0:0:0:12:0:0:0:0:0:0:0:0:0:0:0"));

    // Decode a large keys-v2 response (>4096 bytes with 60 long keys) proving 12288-byte / 60-item / 80-member headroom.
    std::vector<std::string> sixtyLong;
    for (int i = 0; i < 60; ++i) {
        std::string key = "WORLDKNOWLEDGE_SETTING_LONG_KEY_NUMBER_";
        if (i < 10) key += '0';
        key += std::to_string(i);
        key.append(55 - key.size(), 'X');
        sixtyLong.push_back(key);
    }
    json::Value::Object expected{
        {"type", "settings.globals.v1"}, {"opening", std::uint64_t{1}}, {"request_id", std::uint64_t{1}},
        {"generation", std::uint64_t{1}}, {"context_sequence", std::uint64_t{1}},
        {"session_id", "sess-1"}, {"playthrough_id", "save:1"}, {"context_request_id", "ctx-1"}};
    auto bodyObj = expected;
    bodyObj.emplace_back("ok", true);
    bodyObj.emplace_back("revision", hex64('a'));
    bodyObj.emplace_back("edit", hex64('b'));
    bodyObj.emplace_back("favorites_keys", toArray(sixtyLong));
    bodyObj.emplace_back("values", values);
    const std::string bigBody = json::write(bodyObj);
    CHECK(bigBody.size() > 4096 && bigBody.size() < 12288);

    NativeGlobals ng{1, 1, 1};
    const std::string decoded = ng.decode(bigBody, expected);
    const auto parsed = json::parse(decoded);
    CHECK(parsed.find("ok")->as_bool());
    CHECK(parsed.find("favorites_keys")->as_array().size() == 60);
    CHECK(parsed.find("favorites") == nullptr);

    // Reject duplicate keys in favorites_keys, invalid keys, and ambiguous favorites + favorites_keys.
    auto dupObj = bodyObj;
    dupObj[11].second = toArray({"CHAT_MODE", "CHAT_MODE"});
    check_throws<std::invalid_argument>([&] { (void)ng.decode(json::write(dupObj), expected); });

    auto badKeyObj = bodyObj;
    badKeyObj[11].second = toArray({"<script>"});
    check_throws<std::invalid_argument>([&] { (void)ng.decode(json::write(badKeyObj), expected); });

    auto bothObj = expected;
    bothObj.emplace_back("ok", true);
    bothObj.emplace_back("revision", hex64('a'));
    bothObj.emplace_back("favorites", "1");
    bothObj.emplace_back("favorites_keys", toArray({"CHAT_MODE"}));
    bothObj.emplace_back("values", values);
    check_throws<std::invalid_argument>([&] { (void)ng.decode(json::write(bothObj), expected); });

    // Legacy positions-v1 decode still succeeds.
    auto v1Obj = expected;
    v1Obj.emplace_back("ok", true);
    v1Obj.emplace_back("revision", hex64('a'));
    v1Obj.emplace_back("favorites", "13");
    v1Obj.emplace_back("values", values);
    const auto v1Decoded = json::parse(ng.decode(json::write(v1Obj), expected));
    CHECK(v1Decoded.find("favorites")->as_string() == "13");
    CHECK(v1Decoded.find("favorites_keys") == nullptr);
}

void test_star_bridge_keys_v2_and_capacity() {
    synth::tasks::TaskLanes lanes{{synth::tasks::LaneConfig{"network", 8, 1, 3}}, 1};
    std::atomic_size_t globalsWrites{}, profileWrites{};
    synth::core::CancellationSource session{synth::core::RuntimeGeneration::initial()};
    auto pub = std::make_shared<int>(42);
    auto live = [&]() -> StarSession::Owner {
        return {pub, "sess-v2", "save:v2", "ctx-v2", {}, 1, 1, 1, true};
    };

    auto storedValues = defaultValues();
    std::vector<std::string> storedFavs = defaultFavorites18();
    int editGen = 0;
    int starGen = 0;
    bool forceCapacity = false;
    std::string activeStarReceipt;

    StarSession::Exchange exchange = [&](const StarSession::Request& req) -> StarSession::Reply {
        const auto doc = json::parse(req.body);
        const auto type = doc.find("type")->as_string();
        json::Value::Object resp{
            {"type", type},
            {"opening", doc.find("opening")->as_uint64()},
            {"request_id", doc.find("request_id")->as_uint64()},
            {"generation", doc.find("generation")->as_uint64()},
            {"context_sequence", doc.find("context_sequence")->as_uint64()},
            {"session_id", doc.find("session_id")->as_string()},
            {"playthrough_id", doc.find("playthrough_id")->as_string()},
            {"context_request_id", doc.find("context_request_id")->as_string()},
            {"ok", true},
        };
        if (type == "settings.globals.v1") {
            ++editGen;
            const std::string edit = hex64(static_cast<char>('a' + (editGen % 6)));
            const std::string offer = hex64(static_cast<char>('0' + (editGen % 9)));
            resp.emplace_back("revision", hex64('f'));
            resp.emplace_back("edit", edit);
            resp.emplace_back("favorites_keys", toArray(storedFavs));
            resp.emplace_back("stars", "independent-v2:" + offer);
            resp.emplace_back("values", storedValues);
            return {200, json::write(resp)};
        }
        if (type == "settings.globals.save.v1") {
            storedValues = NativeGlobals::project(doc.find("switches")->as_string());
            ++editGen;
            const std::string edit = hex64(static_cast<char>('a' + (editGen % 6)));
            resp.emplace_back("revision", hex64('e'));
            resp.emplace_back("edit", edit);
            resp.emplace_back("values", storedValues);
            return {200, json::write(resp)};
        }
        if (type == "settings.star.v2") {
            ++starGen;
            activeStarReceipt = hex64(static_cast<char>('9' - (starGen % 5)));
            resp.emplace_back("keys", toArray(storedFavs));
            resp.emplace_back("star", activeStarReceipt);
            return {200, json::write(resp)};
        }
        if (type == "settings.star.save.v2") {
            if (forceCapacity) return {422, R"({"ok":false,"error":"Common is full"})"};
            const auto key = doc.find("key")->as_string();
            const bool fav = doc.find("favorite")->as_bool();
            if (fav) storedFavs.push_back(key);
            else std::erase(storedFavs, key);
            resp.emplace_back("keys", toArray(storedFavs));
            return {200, json::write(resp)};
        }
        return {400, "{}"};
    };

    StarBridge bridge{lanes, globalsWrites, profileWrites, session.token(), live, exchange};
    const auto pumpUntil = [&]() -> json::Value {
        for (int i = 0; i < 400; ++i) {
            if (auto msg = bridge.pump()) return json::parse(*msg);
            std::this_thread::sleep_for(2ms);
        }
        throw std::runtime_error{"timed out waiting for StarBridge::pump()"};
    };

    // 1. Read globals -> receives 18 default favorites_keys and commonMode=keys-v2.
    const auto end = NativeStars::Clock::now() + 5s;
    CHECK(bridge.command(R"({"type":"settings.globals.v1","opening":"1","generation":"1","request":1})", end));
    const auto readMsg = pumpUntil();
    CHECK(readMsg.find("ok")->as_bool());
    CHECK(readMsg.find("commonMode")->as_string() == "keys-v2");
    CHECK(readMsg.find("favorites_keys")->as_array().size() == 18);
    const auto ticket1 = readMsg.find("commonTicket")->as_uint64();

    // 2. Read stars -> receives 18 keys and display token.
    CHECK(bridge.command(json::write(json::Value::Object{
        {"type", "settings.common.read.v1"}, {"opening", "1"}, {"generation", "1"},
        {"base", std::uint64_t{1}}, {"ticket", ticket1}}), end));
    const auto starRead1 = pumpUntil();
    CHECK(starRead1.find("ok")->as_bool());
    CHECK(starRead1.find("keys")->as_array().size() == 18);
    const auto disp1 = starRead1.find("display")->as_uint64();
    CHECK(disp1 > 0);

    // 3. Star a non-BGL setting via settings.common.set.v2.
    CHECK(bridge.command(json::write(json::Value::Object{
        {"type", "settings.common.set.v2"}, {"opening", "1"}, {"generation", "1"},
        {"base", std::uint64_t{1}}, {"ticket", ticket1 + 1}, {"display", disp1},
        {"key", "NPC_PERCEPTION_ENABLED"}, {"favorite", true}}), end));
    const auto starAdd = pumpUntil();
    CHECK(starAdd.find("ok")->as_bool());
    CHECK(starAdd.find("keys")->as_array().size() == 19);
    CHECK(starAdd.find("keys")->as_array().back().as_string() == "NPC_PERCEPTION_ENABLED");

    // 4. Re-read stars and unstar a Web-only setting (CHAT_MODE).
    CHECK(bridge.command(json::write(json::Value::Object{
        {"type", "settings.common.read.v1"}, {"opening", "1"}, {"generation", "1"},
        {"base", std::uint64_t{1}}, {"ticket", ticket1 + 2}}), end));
    const auto starRead2 = pumpUntil();
    CHECK(starRead2.find("ok")->as_bool());
    const auto disp2 = starRead2.find("display")->as_uint64();

    CHECK(bridge.command(json::write(json::Value::Object{
        {"type", "settings.common.set.v2"}, {"opening", "1"}, {"generation", "1"},
        {"base", std::uint64_t{1}}, {"ticket", ticket1 + 3}, {"display", disp2},
        {"key", "CHAT_MODE"}, {"favorite", false}}), end));
    const auto starRem = pumpUntil();
    CHECK(starRem.find("ok")->as_bool());
    CHECK(starRem.find("keys")->as_array().size() == 18);
    CHECK(starRem.find("keys")->as_array().front().as_string() == "REPLY_LANGUAGE");

    // 5. Capacity overflow (HTTP 422) propagates capacity=true.
    CHECK(bridge.command(json::write(json::Value::Object{
        {"type", "settings.common.read.v1"}, {"opening", "1"}, {"generation", "1"},
        {"base", std::uint64_t{1}}, {"ticket", ticket1 + 4}}), end));
    const auto starRead3 = pumpUntil();
    const auto disp3 = starRead3.find("display")->as_uint64();
    forceCapacity = true;
    CHECK(bridge.command(json::write(json::Value::Object{
        {"type", "settings.common.set.v2"}, {"opening", "1"}, {"generation", "1"},
        {"base", std::uint64_t{1}}, {"ticket", ticket1 + 5}, {"display", disp3},
        {"key", "BGL_ENABLED"}, {"favorite", true}}), end));
    const auto capResp = pumpUntil();
    CHECK(!capResp.find("ok")->as_bool());
    CHECK(capResp.find("capacity") && capResp.find("capacity")->as_bool());

    lanes.shutdown(synth::tasks::ShutdownMode::drain);
}

void test_star_bridge_positions_v1_fallback() {
    synth::tasks::TaskLanes lanes{{synth::tasks::LaneConfig{"network", 8, 1, 3}}, 1};
    std::atomic_size_t globalsWrites{}, profileWrites{};
    synth::core::CancellationSource session{synth::core::RuntimeGeneration::initial()};
    auto pub = std::make_shared<int>(7);
    auto live = [&]() -> StarSession::Owner {
        return {pub, "sess-v1", "save:v1", "ctx-v1", {}, 1, 1, 1, true};
    };

    const auto storedValues = defaultValues();
    std::string storedPos = "13";
    StarSession::Exchange exchange = [&](const StarSession::Request& req) -> StarSession::Reply {
        const auto doc = json::parse(req.body);
        const auto type = doc.find("type")->as_string();
        json::Value::Object resp{
            {"type", type},
            {"opening", doc.find("opening")->as_uint64()},
            {"request_id", doc.find("request_id")->as_uint64()},
            {"generation", doc.find("generation")->as_uint64()},
            {"context_sequence", doc.find("context_sequence")->as_uint64()},
            {"session_id", doc.find("session_id")->as_string()},
            {"playthrough_id", doc.find("playthrough_id")->as_string()},
            {"context_request_id", doc.find("context_request_id")->as_string()},
            {"ok", true},
        };
        if (type == "settings.globals.v1") {
            resp.emplace_back("revision", hex64('a'));
            resp.emplace_back("edit", hex64('b'));
            resp.emplace_back("favorites", storedPos);
            resp.emplace_back("stars", "independent-v1:" + hex64('c'));
            resp.emplace_back("values", storedValues);
            return {200, json::write(resp)};
        }
        if (type == "settings.star.v1") {
            resp.emplace_back("positions", storedPos);
            resp.emplace_back("star", hex64('d'));
            return {200, json::write(resp)};
        }
        if (type == "settings.star.save.v1") {
            const auto pos = static_cast<char>('0' + doc.find("position")->as_uint64());
            if (doc.find("favorite")->as_bool()) storedPos += pos;
            else std::erase(storedPos, pos);
            resp.emplace_back("positions", storedPos);
            return {200, json::write(resp)};
        }
        return {400, "{}"};
    };

    StarBridge bridge{lanes, globalsWrites, profileWrites, session.token(), live, exchange};
    const auto pumpUntil = [&]() -> json::Value {
        for (int i = 0; i < 400; ++i) {
            if (auto msg = bridge.pump()) return json::parse(*msg);
            std::this_thread::sleep_for(2ms);
        }
        throw std::runtime_error{"timed out waiting for StarBridge::pump()"};
    };

    const auto end = NativeStars::Clock::now() + 5s;
    CHECK(bridge.command(R"({"type":"settings.globals.v1","opening":"1","generation":"1","request":1})", end));
    const auto readMsg = pumpUntil();
    CHECK(readMsg.find("ok")->as_bool());
    CHECK(readMsg.find("favorites")->as_string() == "13");
    CHECK(readMsg.find("commonMode") == nullptr);
    const auto ticket = readMsg.find("commonTicket")->as_uint64();

    CHECK(bridge.command(json::write(json::Value::Object{
        {"type", "settings.common.read.v1"}, {"opening", "1"}, {"generation", "1"},
        {"base", std::uint64_t{1}}, {"ticket", ticket}}), end));
    const auto starRead = pumpUntil();
    CHECK(starRead.find("positions")->as_string() == "13");
    const auto disp = starRead.find("display")->as_uint64();

    // v2 command must be rejected in v1 mode.
    CHECK(!bridge.command(json::write(json::Value::Object{
        {"type", "settings.common.set.v2"}, {"opening", "1"}, {"generation", "1"},
        {"base", std::uint64_t{1}}, {"ticket", ticket + 1}, {"display", disp},
        {"key", "BGL_AUTO_ENROLL"}, {"favorite", true}}), end));

    // Legacy v1 command succeeds cleanly.
    CHECK(bridge.command(json::write(json::Value::Object{
        {"type", "settings.common.set.v1"}, {"opening", "1"}, {"generation", "1"},
        {"base", std::uint64_t{1}}, {"ticket", ticket + 1}, {"display", disp},
        {"position", std::uint64_t{2}}, {"favorite", true}}), end));
    const auto starSave = pumpUntil();
    CHECK(starSave.find("ok")->as_bool());
    CHECK(starSave.find("positions")->as_string() == "132");

    lanes.shutdown(synth::tasks::ShutdownMode::drain);
}

}  // namespace

int main() {
    try {
        test_native_globals_42_settings_and_favorites_v2();
        test_star_bridge_keys_v2_and_capacity();
        test_star_bridge_positions_v1_fallback();
        std::cout << "native_common_settings_tests: ok (" << assertions << " assertions)\n";
        return 0;
    } catch (const std::exception& ex) {
        std::cerr << "FAILED: " << ex.what() << "\n";
        return 1;
    }
}
