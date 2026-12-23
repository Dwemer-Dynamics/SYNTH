// The in-game chat panel's shared state and its three HTTP bodies. See ChatPanel.h.

#include "features/chat/ChatPanel.h"

#include "protocol/json.hpp"

#include <algorithm>
#include <stdexcept>
#include <utility>
#include <variant>

namespace synth {

    namespace {

        // The same id rule the server checks (playthrough and session ids).
        bool validId(std::string_view argValue) {
            if (argValue.empty() || argValue.size() > 128) return false;
            for (std::size_t index = 0; index < argValue.size(); ++index) {
                const auto c = static_cast<unsigned char>(argValue[index]);
                const bool alnum = (c >= '0' && c <= '9') || (c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z');
                if (!alnum && (index == 0 || (c != '.' && c != '_' && c != ':' && c != '-'))) return false;
            }
            return true;
        }

        json::Value::Object ids(std::string_view argType, std::string_view argPlaythroughId, std::string_view argSessionId) {
            if (!validId(argPlaythroughId) || !validId(argSessionId)) throw std::invalid_argument{"chat panel ids are not valid"};
            return {{"type", std::string{argType}}, {"playthrough_id", std::string{argPlaythroughId}},
                    {"session_id", std::string{argSessionId}}};
        }

        // A positive safe integer, or 0.
        std::uint64_t positive(const json::Value* argValue) {
            if (!argValue) return 0;
            std::uint64_t number = 0;
            if (const auto* unsignedValue = std::get_if<std::uint64_t>(&argValue->storage())) number = *unsignedValue;
            else if (const auto* signedValue = std::get_if<std::int64_t>(&argValue->storage()); signedValue && *signedValue > 0)
                number = static_cast<std::uint64_t>(*signedValue);
            return number <= 9007199254740991ULL ? number : 0;
        }

        // A string member, "" when absent or null; nullopt when it has another type or is too long.
        std::optional<std::string> text(const json::Value& argObject, std::string_view argKey, std::size_t argLimit) {
            const auto* found = argObject.find(argKey);
            if (!found || found->is_null()) return std::string{};
            if (!found->is_string() || found->as_string().size() > argLimit) return std::nullopt;
            return found->as_string();
        }

        // The parsed answer when it is an ok object of argType.
        std::optional<json::Value> answer(std::string_view argBody, std::string_view argType) {
            if (argBody.empty() || argBody.size() > 256U * 1024U) return std::nullopt;
            auto value = json::parse(argBody);
            const auto* ok = value.find("ok");
            const auto* type = value.find("type");
            if (!ok || !ok->is_bool() || !ok->as_bool() || !type || !type->is_string() || type->as_string() != argType)
                return std::nullopt;
            return value;
        }

    }

    ChatPanel& ChatPanel::get() {
        static ChatPanel instance;
        return instance;
    }

    void ChatPanel::bind(std::uint64_t argGeneration) {
        std::scoped_lock lock{mutex};
        if (generation == argGeneration) return;
        generation = argGeneration;
        waiting.reset();
        current = View{};
        recentLines = {};
    }

    void ChatPanel::addRecent(std::uint64_t argGeneration, bool argVanilla, std::string_view argSpeaker,
                              std::string_view argText, core::CancellationToken argOwner) noexcept {
        if (!argVanilla && (argOwner.generation().value() != argGeneration || argOwner.is_cancelled())) return;
        if (!argGeneration || argText.empty() || argText.size() > 8192 || argSpeaker.size() > 256) return;
        try {
            auto line = std::make_shared<const RecentLine>(RecentLine{argVanilla, argOwner, std::string{argSpeaker}, std::string{argText}});
            std::scoped_lock lock{mutex};
            if (generation != argGeneration) return;
            std::rotate(recentLines.rbegin(), recentLines.rbegin() + 1, recentLines.rend());
            recentLines.front() = std::move(line);
        } catch (...) {
            // Optional presentation must never interrupt speech or vanilla observation.
        }
    }

    void ChatPanel::clearRecent(std::uint64_t argGeneration) {
        std::scoped_lock lock{mutex};
        if (generation == argGeneration) recentLines = {};
    }

    std::string ChatPanel::spaced(std::string_view argText) {
        std::string result;
        bool gap = false;
        for (const char c : argText) {
            if (c == ' ' || c == '\t' || c == '\r' || c == '\n' || c == '\v' || c == '\f') {
                gap = !result.empty();
                continue;
            }
            if (gap) result += ' ';
            gap = false;
            result += c;
        }
        return result;
    }

    bool ChatPanel::sentenceOf(std::string_view argLine, std::string_view argPart) {
        // A sentence ends in . ! ? or an ellipsis, optionally followed by a closing quote or bracket.
        const auto ends = [](std::string_view argText) {
            while (!argText.empty()) {
                if (argText.ends_with("\"") || argText.ends_with("'") || argText.ends_with(")")) argText.remove_suffix(1);
                else if (argText.ends_with("\xE2\x80\x9D") || argText.ends_with("\xE2\x80\x99")) argText.remove_suffix(3);
                else break;
            }
            return argText.ends_with('.') || argText.ends_with('!') || argText.ends_with('?') || argText.ends_with("\xE2\x80\xA6");
        };
        if (argPart.empty() || argPart.size() >= argLine.size()) return false;
        for (auto at = argLine.find(argPart); at != std::string_view::npos; at = argLine.find(argPart, at + 1)) {
            const auto after = at + argPart.size();
            const bool opens = at == 0 || (argLine[at - 1] == ' ' && ends(argLine.substr(0, at - 1)));
            const bool closes = after == argLine.size() || (argLine[after] == ' ' && ends(argPart));
            if (opens && closes) return true;
        }
        return false;
    }

    void ChatPanel::removeRecent(std::uint64_t argGeneration, std::string_view argSpeaker, std::string_view argText,
                                 std::uint64_t argOccurrence) {
        const auto wanted = spaced(argText);
        if (wanted.empty()) return;
        std::scoped_lock lock{mutex};
        if (generation != argGeneration) return;
        // Counted over the captions recent() shows, newest first, as the page counted them.
        for (auto& line : recentLines) {
            if (!line) return;
            if (line->vanilla || line->owner.is_cancelled() || line->speaker != argSpeaker || spaced(line->text) != wanted) continue;
            if (argOccurrence--) continue;
            line.reset();
            std::rotate(&line, &line + 1, recentLines.data() + recentLines.size());
            return;
        }
    }

    ChatPanel::Recent ChatPanel::recent(std::uint64_t argGeneration) const {
        std::scoped_lock lock{mutex};
        if (argGeneration && generation != argGeneration) return {};
        // Spectator can withdraw an already displayed caption after the original admission.
        Recent visible{};
        std::size_t count = 0;
        const bool vanilla = showVanilla.load();
        for (const auto& line : recentLines) {
            if (!line) break;
            if (line->vanilla ? vanilla : !line->owner.is_cancelled()) visible[count++] = line;
        }
        return visible;
    }

    bool ChatPanel::request(Order argOrder, std::uint64_t argEventId, std::uint32_t argFormId, std::string argText) {
        std::scoped_lock lock{mutex};
        if (generation == 0 || waiting) return false;
        if (argOrder == Order::save_note && (argText.empty() || argText.size() > NOTE_LIMIT * 4)) return false;
        if (argOrder == Order::delete_line && argEventId == 0) return false;
        waiting = Request{generation, argOrder, argEventId, argFormId, std::move(argText)};
        // A delayed refresh must never overwrite a newer save or clear.
        if (argOrder != Order::continue_speaking) waiting->noteSequence = ++noteSequence;
        current.pending = true;
        if (argOrder != Order::save_note && argOrder != Order::clear_note) current.message.clear();
        return true;
    }

    std::optional<ChatPanel::Request> ChatPanel::take(std::uint64_t argGeneration) {
        std::scoped_lock lock{mutex};
        if (!waiting) return std::nullopt;
        auto taken = std::move(waiting);
        waiting.reset();
        if (taken->generation != argGeneration || generation != argGeneration) {
            current.pending = false;
            return std::nullopt;
        }
        return taken;
    }

    void ChatPanel::publishHistory(std::uint64_t argGeneration, History argHistory) {
        std::scoped_lock lock{mutex};
        if (argGeneration != generation) return;
        current.history_loaded = true;
        current.history = std::move(argHistory);
        current.pending = false;
    }

    void ChatPanel::publishNote(const Request& argRequest, Note argNote) {
        std::scoped_lock lock{mutex};
        if (argRequest.generation != generation || argRequest.noteSequence != noteSequence) return;
        current.noteError.clear();
        current.note = std::move(argNote);
        current.pending = false;
    }

    void ChatPanel::publishNoteError(const Request& argRequest, std::string argError) {
        std::scoped_lock lock{mutex};
        if (argRequest.generation != generation || argRequest.noteSequence != noteSequence) return;
        current.noteError = std::move(argError);
        current.pending = false;
    }

    void ChatPanel::publishMessage(std::uint64_t argGeneration, std::string argMessage) {
        std::scoped_lock lock{mutex};
        if (argGeneration != generation) return;
        current.message = std::move(argMessage);
        current.pending = false;
    }

    ChatPanel::View ChatPanel::view() const {
        std::scoped_lock lock{mutex};
        return current;
    }

    void ChatPanel::publishStatus(Status argStatus) {
        std::scoped_lock lock{mutex};
        hud = std::move(argStatus);
    }

    ChatPanel::Status ChatPanel::status() const {
        std::scoped_lock lock{mutex};
        return hud;
    }

    std::string ChatPanel::statusLine(const Status& argStatus) {
        // Short sentences instead of pipes, ASCII only so every HUD font can show it.
        if (!argStatus.session) return "SYNTH: No game loaded.";
        std::string line = argStatus.connected ? "SYNTH connected." : "SYNTH not connected.";
        if (!argStatus.speaker.empty()) line += " " + argStatus.speaker + " is speaking.";
        if (argStatus.pending != 0) line += " " + std::to_string(argStatus.pending) + (argStatus.pending == 1 ? " reply" : " replies") + " pending.";
        if (argStatus.queued != 0) line += " " + std::to_string(argStatus.queued) + (argStatus.queued == 1 ? " request" : " requests") + " waiting.";
        return line;
    }

    std::string ChatPanel::encodeHistoryRead(std::string_view argPlaythroughId, std::string_view argSessionId) {
        auto body = ids("history.read", argPlaythroughId, argSessionId);
        body.emplace_back("limit", json::Value{static_cast<std::uint64_t>(HISTORY_LIMIT)});
        return json::write(json::Value{std::move(body)});
    }

    std::string ChatPanel::encodeHistoryDelete(std::string_view argPlaythroughId, std::string_view argSessionId, std::uint64_t argEventId) {
        if (argEventId == 0 || argEventId > 9007199254740991ULL) throw std::invalid_argument{"history event id is not valid"};
        auto body = ids("history.delete", argPlaythroughId, argSessionId);
        body.emplace_back("event_ids", json::Value{json::Value::Array{json::Value{argEventId}}});
        return json::write(json::Value{std::move(body)});
    }

    std::string ChatPanel::encodeNote(std::string_view argType, std::string_view argPlaythroughId, std::string_view argSessionId,
                                      std::uint64_t argGeneration, std::string_view argContextRequestId, std::string_view argText) {
        const bool save = argType == "scene.note.save";
        if (!save && argType != "scene.note.read" && argType != "scene.note.clear") throw std::invalid_argument{"scene note type"};
        if (save == argText.empty()) throw std::invalid_argument{"scene note text"};
        if (argGeneration == 0 || argGeneration > 9007199254740991ULL || !validId(argContextRequestId))
            throw std::invalid_argument{"scene note context"};
        auto body = ids(argType, argPlaythroughId, argSessionId);
        body.emplace_back("generation", json::Value{argGeneration});
        body.emplace_back("context_request_id", json::Value{std::string{argContextRequestId}});
        if (save) body.emplace_back("text", json::Value{std::string{argText}});
        return json::write(json::Value{std::move(body)});
    }

    std::optional<ChatPanel::History> ChatPanel::decodeHistory(std::string_view argBody, std::string_view argSessionId) {
        try {
            const auto value = answer(argBody, "history.result");
            if (!value) return std::nullopt;
            const auto* session = value->find("session_id");
            const auto* messages = value->find("messages");
            const auto target = text(*value, "target", 256);
            const auto mood = text(*value, "mood", 32);
            if (!session || !session->is_string() || session->as_string() != argSessionId || !messages || !messages->is_array() ||
                messages->as_array().size() > HISTORY_LIMIT || !target || !mood)
                return std::nullopt;
            History history{*target, *mood, {}};
            for (const auto& item : messages->as_array()) {
                const auto* role = item.find("role");
                const auto* deletable = item.find("deletable");
                const auto speaker = text(item, "speaker", 256);
                const auto line = text(item, "text", 2048);
                const auto id = positive(item.find("id"));
                if (id == 0 || !role || !role->is_string() || !deletable || !deletable->is_bool() || !speaker || !line) return std::nullopt;
                history.lines.push_back(Line{id, role->as_string(), *speaker, *line, deletable->as_bool()});
            }
            return history;
        } catch (const std::exception&) {
            return std::nullopt;
        }
    }

    std::optional<std::string> ChatPanel::decodeDeleted(std::string_view argBody, std::uint64_t argEventId) {
        try {
            const auto value = answer(argBody, "history.deleted");
            if (!value) return std::nullopt;
            const auto* deleted = value->find("deleted");
            const auto* kept = value->find("kept");
            if (!deleted || !deleted->is_array() || !kept || !kept->is_array()) return std::nullopt;
            for (const auto& id : deleted->as_array())
                if (positive(&id) == argEventId) return std::string{};
            for (const auto& item : kept->as_array()) {
                const auto reason = text(item, "reason", 32);
                if (positive(item.find("id")) == argEventId && reason && !reason->empty()) return *reason;
            }
            return std::string{"absent"};
        } catch (const std::exception&) {
            return std::nullopt;
        }
    }

    std::optional<ChatPanel::Note> ChatPanel::decodeNote(std::string_view argBody) {
        try {
            const auto value = answer(argBody, "scene.note");
            if (!value) return std::nullopt;
            const auto* note = value->find("text");
            const auto* expires = value->find("expires_in");
            if (!note || !expires || !std::holds_alternative<std::uint64_t>(expires->storage())) return std::nullopt;
            const auto seconds = expires->as_uint64();
            if (note->is_null() && seconds == 0) return Note{};
            if (!note->is_string() || !seconds || seconds > 3600) return std::nullopt;
            const auto& content = note->as_string();
            // The JSON parser validates UTF-8. Count only leading bytes for the server's character limit.
            if (content.empty() || content.size() > NOTE_LIMIT * 4 ||
                std::count_if(content.begin(), content.end(), [](unsigned char c) { return (c & 0xc0) != 0x80; }) > NOTE_LIMIT)
                return std::nullopt;
            return Note{content, static_cast<std::uint32_t>(seconds)};
        } catch (const std::exception&) {
            return std::nullopt;
        }
    }

}
