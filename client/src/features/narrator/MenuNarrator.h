// The chat Scene drawer's Narrator tab (CHIM 4 chat screens 26-28 and 41) for one flat menu opening: the narrator list the
// save applied, who typed chat is talking to, and the editor of the private narrator library. Talking, Make Active,
// Retire and Comment On This Scene reuse the private narrator owner (client/private_narrator.hpp), so they behave exactly
// like the `/narrator` commands. The editor reads and saves through POST /api/v1/narrator/native, which runs the Narration
// page's own library code (managers/Narrator/NativeNarratorEditor).
//
// The page never sends a revision: a save of a shown narrator takes the revision of this opening's last library read, so a
// change made on the web page in between comes back as a conflict and nothing is written.
//
// Threads: start and poll run on the game thread; the request runs on the session's network lane and hands its answer
// back through a shared slot. A closed opening drops a late answer.
#pragma once

#include "client/menu_bridge_codec.hpp"
#include "core/cancellation.hpp"
#include "protocol/json.hpp"
#include "protocol/v1_codec.hpp"

#include <algorithm>
#include <atomic>
#include <chrono>
#include <cmath>
#include <memory>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::client {

// The library read or save, bound to the menu's acknowledged context like the Background Life reads.
struct NarratorLibraryRequest {
    std::uint64_t opening{}, ticket{};
    bool save{};
    std::optional<std::string> definition;  // the narrator whose text to show or save; none: the first, or a new one
    std::uint64_t expected{};               // a save of a shown narrator: the revision this opening read
    std::string name, personality, background, style, voice;
    std::uint64_t profile{};                // 0 is the server default

    template<class Receipt>
    json::Value::Object owner(const Receipt& argReceipt) const {
        return {{"type", save ? "narrator.library.save.v1" : "narrator.library.v1"}, {"session_id", argReceipt.session_id},
            {"playthrough_id", argReceipt.playthrough_id}, {"context_request_id", argReceipt.context_request_id},
            {"generation", argReceipt.generation.value()}, {"context_sequence", argReceipt.sequence},
            {"opening", opening}, {"request_id", ticket}};
    }

    template<class Receipt>
    json::Value request(const Receipt& argReceipt) const {
        auto body = owner(argReceipt);
        body.emplace_back("definition_id", definition ? json::Value{*definition} : json::Value{});
        if (save) {
            body.emplace_back("expected_revision", definition ? json::Value{expected} : json::Value{});
            body.emplace_back("name", name);
            body.emplace_back("personality", personality);
            body.emplace_back("background", background);
            body.emplace_back("style", style);
            body.emplace_back("voice", voice);
            body.emplace_back("profile_id", profile ? json::Value{profile} : json::Value{});
        }
        return body;
    }
};

// One checked library answer: every live narrator's name and revision, and the full text of the one shown.
struct NarratorLibraryAnswer {
    struct Row {
        std::string id, name;
        std::uint64_t revision{};
    };
    struct Text {
        std::string id;
        std::uint64_t revision{};
        std::string name, personality, background, style, voice;
        std::uint64_t profile{};
    };
    // read, saved, created, conflict or refused from the server; refused or not_sent from the host when the server
    // answered no library (rows and max then stay empty).
    std::string outcome, message, saved;
    std::vector<Row> rows;
    std::optional<Text> shown;
    std::vector<std::pair<std::uint64_t, std::string>> profiles;
    std::uint64_t max{};

    // Throws on anything but this request's well-formed answer.
    static NarratorLibraryAnswer decode(std::string_view argBody, const json::Value::Object& argExpected, bool argSave,
                                        const std::optional<std::string>& argAsked) {
        const auto reply = json::parse(argBody, {262144, 4, 20000, 256, 20});
        const auto field = [](const json::Value& argObj, std::string_view argKey) -> const json::Value& {
            const auto* value = argObj.find(argKey);
            if (!value) throw std::invalid_argument{"missing narrator library field"};
            return *value;
        };
        // The server counts characters; four bytes each is the most a character takes.
        const auto text = [&](const json::Value& argObj, std::string_view argKey, std::size_t argCharacters, bool argRequired = false) {
            const auto& value = field(argObj, argKey).as_string();
            if ((argRequired && value.empty()) || value.size() > argCharacters * 4 || value.find('\0') != std::string::npos)
                throw std::invalid_argument{"invalid narrator library text"};
            return value;
        };
        const auto id = [&](const json::Value& argValue, double argMaximum) {
            const auto number = argValue.is_number() ? argValue.as_double() : 0.0;
            if (number != std::floor(number) || number < 1 || number > argMaximum)
                throw std::invalid_argument{"invalid narrator library number"};
            return static_cast<std::uint64_t>(number);
        };
        const auto definition = [&](const json::Value& argObj) {
            const auto& value = field(argObj, "definition_id").as_string();
            if (!protocol_native::narrator_definition_id(value)) throw std::invalid_argument{"invalid narrator id"};
            return value;
        };
        for (const auto& [key, value] : argExpected)
            if (field(reply, key) != value) throw std::invalid_argument{"wrong narrator library owner"};
        NarratorLibraryAnswer result;
        result.outcome = field(reply, "outcome").as_string();
        const bool written = result.outcome == "saved" || result.outcome == "created";
        const bool refused = result.outcome == "conflict" || result.outcome == "refused";
        if (!field(reply, "ok").as_bool() || (argSave ? !(written || refused) : result.outcome != "read") ||
            reply.as_object().size() != argExpected.size() + 6 + (refused ? 1U : 0U) + (written ? 1U : 0U))
            throw std::invalid_argument{"invalid narrator library reply"};
        if (refused) result.message = text(reply, "message", 200, true);
        if (written) result.saved = definition(reply);
        result.max = id(field(reply, "max"), 256);
        const auto& rows = field(reply, "narrators").as_array();
        if (rows.size() > 256) throw std::invalid_argument{"too many narrators"};
        for (const auto& row : rows) {
            Row item{definition(row), text(row, "name", 64, true), id(field(row, "revision_id"), 9007199254740991.0)};
            if (row.as_object().size() != 3 || std::ranges::any_of(result.rows, [&](const Row& other) { return other.id == item.id; }))
                throw std::invalid_argument{"invalid narrator row"};
            result.rows.push_back(std::move(item));
        }
        // The shown text belongs to the saved narrator, else the one asked for, and matches its row.
        const auto& shown = field(reply, "shown");
        const auto want = written ? std::optional{result.saved} : argAsked;
        if (!shown.is_null()) {
            Text item{definition(shown), id(field(shown, "revision_id"), 9007199254740991.0), text(shown, "name", 64, true),
                      text(shown, "personality", 4000), text(shown, "background", 4000), text(shown, "style", 2000),
                      text(shown, "voice", 128), 0};
            const auto& profile = field(shown, "profile_id");
            if (!profile.is_null()) item.profile = id(profile, 2147483647.0);
            const auto row = std::ranges::find(result.rows, item.id, &Row::id);
            if (shown.as_object().size() != 8 || !want || item.id != *want || row == result.rows.end() || row->revision != item.revision)
                throw std::invalid_argument{"invalid shown narrator"};
            result.shown = std::move(item);
        } else if (written) {
            throw std::invalid_argument{"saved narrator missing"};
        }
        const auto& profiles = field(reply, "profiles").as_array();
        if (profiles.size() > 256) throw std::invalid_argument{"too many profiles"};
        for (const auto& row : profiles) {
            if (row.as_object().size() != 2) throw std::invalid_argument{"invalid narrator profile"};
            result.profiles.emplace_back(id(field(row, "id"), 2147483647.0), text(row, "label", 128));
        }
        return result;
    }
};

// Read-only preview of the selected narrator's last generated dynamic profile fields on this save (#710).
struct NarratorDynamicPreview final {
    std::string personality;
    std::string style;
    std::string goals;

    [[nodiscard]] bool empty() const noexcept {
        return personality.empty() && style.empty() && goals.empty();
    }
    bool operator==(const NarratorDynamicPreview&) const = default;
};

class MenuNarrator final {
    using Clock = std::chrono::steady_clock;
    using Action = MenuBridgeCodec::NarratorAction;
    struct Result {
        std::optional<NarratorLibraryAnswer> answer;
        std::atomic_bool done{};
    };
    std::shared_ptr<Result> pending;
    std::unique_ptr<core::CancellationSource> child;
    Clock::time_point deadline{};
    Action current;
    std::uint64_t opening{};
    bool saving{};
    // Each narrator's revision as this opening last read it: what a save of a shown narrator must still match.
    std::vector<NarratorLibraryAnswer::Row> library;

public:
    std::shared_ptr<const void> receipt;

    void cancel() {
        if (child) child->cancel();
        child.reset();
        pending.reset();
    }
    // A new opening starts without a library.
    void reset() {
        cancel();
        library.clear();
        receipt.reset();
    }
    ~MenuNarrator() { cancel(); }

    // Game thread: one library read or save at a time. False when the action cannot be sent; the caller answers it.
    template<class Owner>
    bool startLibrary(Owner& argOwner, const Action& argAction, const core::CancellationToken& argSession, std::uint64_t argOpening) {
        if (pending || !receipt || argSession.is_cancelled() || !argOwner.narrator_menu_ready() ||
            argOwner.diary_receipt(argSession) != receipt) return false;
        NarratorLibraryRequest request{argOpening, argAction.request, argAction.act == "save"};
        if (!argAction.narrator.empty()) request.definition = argAction.narrator;
        if (request.save) {
            if (request.definition) {
                // Only a narrator this opening read, at the revision it read.
                const auto shown = std::ranges::find(library, argAction.narrator, &NarratorLibraryAnswer::Row::id);
                if (shown == library.end()) return false;
                request.expected = shown->revision;
            }
            request.name = argAction.name;
            request.personality = argAction.personality;
            request.background = argAction.background;
            request.style = argAction.style;
            request.voice = argAction.voice;
            request.profile = argAction.profile;
        }
        child = std::make_unique<core::CancellationSource>(argSession);
        pending = std::make_shared<Result>();
        current = argAction;
        opening = argOpening;
        saving = request.save;
        // Under the page's 22 s watch: up to 8 s queued plus the 8 s request.
        deadline = Clock::now() + std::chrono::seconds{18};
        if (!argOwner.narrator_library(std::move(request), receipt, child->token(),
                [slot = pending](std::optional<NarratorLibraryAnswer> argAnswer) {
                    slot->answer = std::move(argAnswer);
                    slot->done.store(true, std::memory_order_release);
                })) {
            // Never queued, so nothing was sent.
            cancel();
            return false;
        }
        return true;
    }

    // Game thread: publish one finished read or save. A lost save answer is "unknown": the page rereads before it retries.
    template<class Owner, class Codec>
    bool pollLibrary(Owner& argOwner, const core::CancellationToken& argSession, Codec& argCodec, std::string& argReply) {
        if (!pending) return true;
        if (argSession.is_cancelled()) return false;
        if (argCodec.opening().serial != opening) {
            cancel();
            return true;
        }
        const bool expired = Clock::now() >= deadline;
        if (!expired && !pending->done.load(std::memory_order_acquire)) return true;
        const auto now = argOwner.diary_receipt(argSession);
        if (!now && !expired) return true;
        auto answer = !expired && now && *now == receipt ? std::move(pending->answer) : std::nullopt;
        const auto action = current;
        const bool save = saving;
        cancel();
        const auto lost = save ? "unknown" : "failed";
        if (!answer) {
            argReply = argCodec.narrator_library(action, lost, {}, {}, {}, {}, 0);
            return !argReply.empty();
        }
        if (!answer->max) {
            // The server answered no library: a refusal or a request that never left the game.
            argReply = argCodec.narrator_library(action, answer->outcome, answer->message, {}, {}, {}, 0);
            return !argReply.empty();
        }
        library = answer->rows;
        json::Value::Array rows, profiles;
        for (const auto& row : answer->rows)
            rows.emplace_back(json::Value::Object{{"id", row.id}, {"revision", row.revision}, {"name", row.name}});
        json::Value shown{};
        if (const auto& text = answer->shown)
            shown = json::Value::Object{{"id", text->id}, {"revision", text->revision}, {"name", text->name},
                {"personality", text->personality}, {"background", text->background}, {"style", text->style},
                {"voice", text->voice}, {"profile", text->profile}};
        for (const auto& [id, label] : answer->profiles) profiles.emplace_back(json::Value::Object{{"id", id}, {"label", label}});
        argReply = argCodec.narrator_library(action, answer->outcome, answer->message, std::move(rows), std::move(profiles),
                                             std::move(shown), answer->max);
        if (argReply.empty()) argReply = argCodec.narrator_library(action, lost, {}, {}, {}, {}, 0);
        return !argReply.empty();
    }
};

}  // namespace synth::client
