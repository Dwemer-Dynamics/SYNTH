// The in-game chat panel's shared state (P48): conversation history with Delete, the addressed NPC's mood, the player's
// scene note, Continue Speaking and the status HUD. The flat chat window and status HUD draw it on the framework's render
// thread; the game thread takes the player's orders and network workers publish the server's answers. Plain data only:
// it holds no engine object, so both lanes share it (VR shows the status line and Continue through HUD messages).
//
// Staleness. The game thread binds the runtime generation every frame. An order carries the generation it was queued in
// and an answer the generation it was asked in; a load, new game or main menu clears everything, so nothing crosses a load.
// One order waits at a time: a second one is refused while the first is unread, so a slow consumer can neither lose nor
// double an order.

#pragma once

#include "core/cancellation.hpp"

#include <array>
#include <atomic>
#include <cstddef>
#include <cstdint>
#include <memory>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace synth {

    class ChatPanel {
    public:
        static constexpr std::size_t NOTE_LIMIT = 500;
        static constexpr std::size_t HISTORY_LIMIT = 100;

        enum class Order { refresh, delete_line, save_note, clear_note, continue_speaking };

        // One order from the chat window, handed to the game thread once.
        struct Request {
            std::uint64_t generation{};
            Order         order{Order::refresh};
            std::uint64_t eventId{};   // delete_line
            std::uint32_t formId{};    // continue_speaking: the window's target, 0 for the pointed NPC
            std::string   text;        // save_note
            std::uint64_t noteSequence{};
        };

        struct Line {
            std::uint64_t id{};
            std::string   role;     // player, npc or other
            std::string   speaker;  // may be empty
            std::string   text;
            bool          deletable{};
        };

        // Local display only. Copy the handles under the lock so the HUD never copies history or notes per frame.
        struct RecentLine {
            bool vanilla{};
            core::CancellationToken owner;
            std::string speaker;
            std::string text;
        };
        using Recent = std::array<std::shared_ptr<const RecentLine>, 12>;  // newest first

        // The server's history answer (POST /api/v1/context/history).
        struct History {
            std::string       target;  // empty while the session has no target
            std::string       mood;    // empty when unknown
            std::vector<Line> lines;   // oldest first
        };

        // The server's scene note answer (POST /api/v1/dialogue/scene-note).
        struct Note {
            std::string   text;  // empty: no note
            std::uint32_t expiresIn{};
        };

        // What the chat window draws, copied out under the lock.
        struct View {
            bool              history_loaded{};
            History           history;
            std::optional<Note> note;
            std::string       message;
            std::string       noteError;
            bool              pending{};
        };

        // What the status HUD draws, published by the game thread every frame.
        struct Status {
            bool        session{};    // a game is loaded and SYNTH has a session
            bool        connected{};  // the server answered the session's init
            std::string speaker;      // the NPC whose line is playing, if any
            std::size_t pending{};    // replies the server is still writing
            std::size_t queued{};     // requests waiting for a network worker
            bool        privateChat{};  // ordinary typed input goes to the private narrator or object
        };

        static ChatPanel& get();

        // Game thread, every frame: the current runtime generation (0 when no game is loaded). A new one clears all state.
        void bind(std::uint64_t argGeneration);

        // Render thread: queues one order. False when no game is loaded or an order is still unread.
        bool request(Order argOrder, std::uint64_t argEventId = 0, std::uint32_t argFormId = 0, std::string argText = {});

        // Game thread: the waiting order of argGeneration, once; an order of another generation is dropped.
        [[nodiscard]] std::optional<Request> take(std::uint64_t argGeneration);

        // Any thread: answers and refusals of argGeneration; another generation's are dropped.
        void publishHistory(std::uint64_t argGeneration, History argHistory);
        void publishNoteError(const Request& argRequest, std::string argError);
        void publishNote(const Request& argRequest, Note argNote);
        void publishMessage(std::uint64_t argGeneration, std::string argMessage);

        [[nodiscard]] View view() const;

        void addRecent(std::uint64_t argGeneration, bool argVanilla, std::string_view argSpeaker,
                       std::string_view argText, core::CancellationToken argOwner = {}) noexcept;
        void clearRecent(std::uint64_t argGeneration);
        // A deleted history line: takes out of argGeneration's display buffer the shown caption the player pressed, the
        // newest non-vanilla caption of argSpeaker with argText after skipping argOccurrence newer equal ones.
        void removeRecent(std::uint64_t argGeneration, std::string_view argSpeaker, std::string_view argText,
                          std::uint64_t argOccurrence);
        // argText trimmed, with each run of white space as one space: how captions and saved lines are compared.
        [[nodiscard]] static std::string spaced(std::string_view argText);
        // Whether argPart (spaced) is one or more whole sentences of argLine (spaced): it starts the line or follows a
        // sentence end and a space, and it ends the line or ends a sentence before a space.
        [[nodiscard]] static bool sentenceOf(std::string_view argLine, std::string_view argPart);
        [[nodiscard]] Recent recent(std::uint64_t argGeneration = 0) const;
        std::atomic_bool showVanilla{false};  // Display only, shared by the render and game threads.

        void publishStatus(Status argStatus);
        [[nodiscard]] Status status() const;
        // The flat chat panel and VR notification use the same status line.
        [[nodiscard]] static std::string statusLine(const Status& argStatus);

        // Request bodies and answer decoders for the three routes. Encoders throw std::invalid_argument on bad input;
        // decoders return nullopt for any answer that is not the expected, well-formed one.
        [[nodiscard]] static std::string encodeHistoryRead(std::string_view argPlaythroughId, std::string_view argSessionId);
        [[nodiscard]] static std::string encodeHistoryDelete(std::string_view argPlaythroughId, std::string_view argSessionId,
                                                             std::uint64_t argEventId);
        [[nodiscard]] static std::string encodeNote(std::string_view argType, std::string_view argPlaythroughId,
                                                    std::string_view argSessionId, std::uint64_t argGeneration,
                                                    std::string_view argContextRequestId, std::string_view argText = {});
        [[nodiscard]] static std::optional<History> decodeHistory(std::string_view argBody, std::string_view argSessionId);
        // The reason a line was kept, "" when it was deleted, nullopt for a bad answer.
        [[nodiscard]] static std::optional<std::string> decodeDeleted(std::string_view argBody, std::uint64_t argEventId);
        [[nodiscard]] static std::optional<Note> decodeNote(std::string_view argBody);

    private:
        mutable std::mutex     mutex;
        std::uint64_t          generation{};
        std::uint64_t          noteSequence{};
        std::optional<Request> waiting;
        View                   current;
        Status                 hud;
        Recent                 recentLines{};
    };

}
