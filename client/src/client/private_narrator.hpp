#pragma once

#include "client/dialogue_requests.hpp"
#include "client/synth_client.hpp"
#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include "core/talking_object.hpp"
#include "media_fetch/media_fetch.hpp"
#include "presentation/dialogue_presentation.hpp"
#include "protocol/v1_codec.hpp"
#include "core/task_lanes.hpp"
#include "ui/narrator_transcript.hpp"

#include <algorithm>
#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <utility>
#include <variant>
#include <vector>

namespace synth::client {

// Private narrator owner for one runtime session, shared by flat and VR and free of engine types: whether typed and
// push-to-talk input goes to the narrator or to NPCs, the last private state the server returned, the one live
// narrator turn, its reply receipt and the save checkpoint a private change makes due. The server owns definitions,
// revisions, the transcript and its save branching; this object only mirrors the latest acknowledged view.
//
// Threads: entry points run on the game thread and copy their snapshot; requests, receipts and checkpoints run on
// the session's network lane, which the session joins before this object is destroyed. Each of those tasks is
// counted by the session's borrowed DialogueRequests response accounting from admission until it is destroyed. The
// reply's terminal hook runs in playback/presentation teardown and only enqueues a copy. A new runtime generation is a new session and object.
class PrivateNarrator final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Notify = std::function<void(std::string)>;
    using TerminalHook = std::function<void(presentation::DialogueDelivery, bool)>;
    // Network worker, holding begin_context_turn(): publish the copied snapshot and return its exact binding.
    using Publish = std::function<RequestOutcome(const Snapshot&, core::CancellationToken)>;
    // Network worker: hand one reply to speech delivery with a caption hook for its terminal delivery.
    using Present = std::function<void(const protocol_native::Line&, const protocol_native::Dialogue&, const Snapshot&,
                                       const core::CancellationToken&, TerminalHook)>;
    // Network worker: a committed private change must be covered by a later saved context ACK.
    using Changed = std::function<void(std::uint64_t, const core::CancellationToken&)>;
    // Network worker, after the reply was handed to speech: queue one player-confirmed action line for the confirm box.
    using Act = std::function<void(const protocol_native::Line&, const Snapshot&, const core::CancellationToken&)>;

    struct Dependencies final {
        SynthClient& client;
        tasks::TaskLanes& network;
        DialogueRequests& requests;
        const std::atomic_bool& terminal;
        core::CancellationToken session;
        Publish publish;
        Present present;
        Changed changed;
        Notify notify;
        std::uint32_t timeout_ms{30'000};
        Act act;
    };

    enum class Command { help, list, select, talk, npcs, scene, transcript, older, cancel, object, retire, accept, decline, wait, read, chorus };
    struct TextCommand final {
        Command command{Command::help};
        std::string argument;
    };

    struct View final {
        bool available{};
        bool talking{};
        bool busy{};
        bool loaded{};
        protocol_native::NarratorState state;
        // Who typed chat goes to while routed (the chat Narrator tab's Talking row): an unselected roster narrator, else
        // the chorus or a talking object, else the selected narrator.
        std::string addressed;
        bool chorus{}, object{};
    };

    explicit PrivateNarrator(Dependencies dependencies)
        : client_{dependencies.client}, network_{dependencies.network}, requests_{dependencies.requests},
          terminal_{dependencies.terminal},
          session_{std::move(dependencies.session)}, publish_{std::move(dependencies.publish)},
          present_{std::move(dependencies.present)}, changed_{std::move(dependencies.changed)},
          notify_{std::move(dependencies.notify)}, timeout_ms_{dependencies.timeout_ms}, act_{std::move(dependencies.act)},
          transcript_lease_{ui::narrator_transcript.claim()} {
        if (!publish_ || !present_ || !changed_ || !notify_ || timeout_ms_ == 0)
            throw std::invalid_argument{"private narrator requires publication, presentation, frontier and notification sinks"};
    }

    PrivateNarrator(const PrivateNarrator&) = delete;
    PrivateNarrator& operator=(const PrivateNarrator&) = delete;

    // `/narrator` alone shows the controls; anything else that does not start with `/narrator` is not a command.
    [[nodiscard]] static std::optional<TextCommand> parse(std::string_view text) {
        const auto trim = [](std::string_view value) {
            const auto begin = value.find_first_not_of(" \t\r\n");
            if (begin == std::string_view::npos) return std::string_view{};
            return value.substr(begin, value.find_last_not_of(" \t\r\n") - begin + 1);
        };
        text = trim(text);
        if (text != "/narrator" && !text.starts_with("/narrator ")) return std::nullopt;
        auto rest = trim(text.substr(9));
        const auto space = rest.find(' ');
        const auto word = rest.substr(0, space);
        const auto argument = space == std::string_view::npos ? std::string_view{} : trim(rest.substr(space));
        // Talking objects: `/narrator object [status | bind <number or name> | talk]`; the argument is parsed later.
        if (word == "object") return TextCommand{Command::object, std::string{argument}};
        // `/narrator read`, `/narrator read next` or `/narrator read stop`.
        if (word == "read") {
            if (argument.empty() || argument == "next" || argument == "stop") return TextCommand{Command::read, std::string{argument}};
            return TextCommand{Command::help, {}};
        }
        constexpr std::pair<std::string_view, Command> words[]{{"", Command::help}, {"help", Command::help},
            {"list", Command::list}, {"select", Command::select}, {"talk", Command::talk}, {"npcs", Command::npcs},
            {"npc", Command::npcs}, {"scene", Command::scene}, {"transcript", Command::transcript},
            {"older", Command::older},
            {"cancel", Command::cancel}, {"retire", Command::retire}, {"accept", Command::accept}, {"decline", Command::decline},
            {"wait", Command::wait}, {"chorus", Command::chorus}};
        // `/narrator talk` alone returns to the selected narrator; `/narrator talk <number or name>` addresses another one.
        for (const auto& [name, command] : words)
            if (word == name && (command == Command::talk ||
                (command == Command::select || command == Command::retire || command == Command::wait) == !argument.empty()))
                return TextCommand{command, std::string{argument}};
        return TextCommand{Command::help, {}};
    }

    [[nodiscard]] static constexpr std::string_view help_text() noexcept {
        return "SYNTH private narrator: /narrator list, /narrator select <number or name>, /narrator retire <number or name>, "
               "/narrator talk [number or name], /narrator chorus, /narrator npcs, /narrator scene, /narrator transcript, /narrator older, /narrator cancel, /narrator object, "
               "/narrator accept, /narrator decline, /narrator wait <what happens while you wait>, /narrator read [next | stop]";
    }

    [[nodiscard]] bool ready() const noexcept { return client_.private_narrator_ready() && !terminal_.load(std::memory_order_acquire); }
    // Typed chat and push-to-talk go to the private lane: the selected narrator, one addressed roster narrator (who sets
    // talking_) or one addressed object.
    [[nodiscard]] bool talking() const noexcept {
        return ready() && (talking_.load(std::memory_order_acquire) || address().has_value());
    }
    // The addressed talking object, if any (game thread / workers; a copy).
    [[nodiscard]] std::optional<std::string> addressed_object_name() const {
        const auto current = address();
        return current ? std::optional{current->display_name} : std::nullopt;
    }

    [[nodiscard]] View view() const {
        std::scoped_lock lock{mutex_};
        const bool available = ready();
        const bool routed = available && (talking_.load(std::memory_order_acquire) || address_.has_value());
        return View{available, routed, turn_.has_value() && !turn_->is_cancelled(), known_.has_value(), state_,
                    narrator_address_ ? narrator_address_->definition_id : std::string{}, chorus_, address_.has_value()};
    }

    // Game thread. Routing preference only; it never touches the network.
    bool set_talking(bool narrator) {
        if (narrator && !ready()) { notify_("SYNTH private narrator is unavailable on this server"); return false; }
        clear_address();
        talking_.store(narrator, std::memory_order_release);
        if (!narrator) { cancel_local(); notify_("SYNTH is talking to NPCs"); return true; }
        const auto selected = view().state.selected;
        notify_(selected ? "SYNTH is talking privately to " + selected->display_name
                         : "SYNTH is talking privately to the narrator; select one with /narrator select <number>");
        return true;
    }

    // Game thread: a `/narrator` command, or ordinary text while talking to the narrator. False leaves the text to NPCs.
    [[nodiscard]] bool handle_text(Snapshot snapshot, std::string_view text) {
        auto parsed = parse(text);
        if (!parsed) return talking() && say(std::move(snapshot), std::string{text});
        if (!ready()) { notify_("SYNTH private narrator is unavailable on this server"); return true; }
        switch (parsed->command) {
        case Command::help: notify_(std::string{help_text()}); (void)refresh(std::move(snapshot)); break;
        case Command::list: (void)refresh(std::move(snapshot), true); break;
        case Command::select: (void)select_named(std::move(snapshot), parsed->argument); break;
        case Command::chorus: (void)talk_chorus(std::move(snapshot)); break;
        case Command::talk:
            if (parsed->argument.empty()) (void)set_talking(true);
            else (void)talk_named(std::move(snapshot), parsed->argument);
            break;
        case Command::npcs: (void)set_talking(false); break;
        case Command::scene: (void)scene(std::move(snapshot)); break;
        // While a roster narrator is addressed, the transcript pages that narrator's own chain.
        case Command::transcript: (void)submit_command(std::move(snapshot), protocol_native::NarratorAction::transcript, addressed_narrator_id(), false); break;
        case Command::older:
            if (const auto cursor = view().state.next_cursor; !cursor.empty())
                (void)submit_command(std::move(snapshot), protocol_native::NarratorAction::transcript, addressed_narrator_id(), false, cursor);
            else notify_("No older transcript page; use /narrator transcript to start again");
            break;
        case Command::cancel: (void)cancel(std::move(snapshot)); break;
        case Command::object: object_command(std::move(snapshot), parsed->argument); break;
        case Command::retire: (void)retire_named(std::move(snapshot), parsed->argument); break;
        case Command::accept: (void)answer_offer(std::move(snapshot), true); break;
        case Command::decline: (void)answer_offer(std::move(snapshot), false); break;
        case Command::wait: (void)hold_wait(parsed->argument); break;
        case Command::read: (void)read_aloud(std::move(snapshot), parsed->argument); break;
        }
        return true;
    }

    // Game thread. `/narrator object` reports the object in view, `bind` writes its one immutable binding to an unbound
    // object definition, and `talk` addresses a bound object. The choice is made from the copied snapshot alone and
    // never guesses between two nearby objects.
    void object_command(Snapshot snapshot, std::string_view argument) {
        if (!snapshot || !ready()) { notify_("SYNTH private narrator is unavailable on this server"); return; }
        if (!client_.private_narrator_object_ready()) { notify_("SYNTH talking objects are unavailable on this server"); return; }
        const auto space = argument.find(' ');
        const auto word = argument.substr(0, space);
        const auto start = space == std::string_view::npos ? std::string_view::npos : argument.find_first_not_of(' ', space);
        const auto rest = start == std::string_view::npos ? std::string_view{} : argument.substr(start);
        if (!word.empty() && word != "status" && word != "bind" && word != "talk") {
            notify_("SYNTH talking objects: /narrator object, /narrator object bind <number or name>, /narrator object talk");
            return;
        }
        const auto scan = core::scan_talking_object(*snapshot);
        if (scan.status == core::TalkingObjectScanStatus::none) { notify_("SYNTH sees no object to talk to; look at one first"); return; }
        if (scan.status == core::TalkingObjectScanStatus::ambiguous) { notify_("SYNTH sees more than one object; aim at a single one"); return; }
        const auto& object = *scan.object;
        const auto wire = to_wire(object.identity);
        const auto state = view().state;
        const auto bound = std::ranges::find_if(state.objects, [&](const auto& entry) { return entry.object == wire; });
        if (word == "bind") {
            if (bound != state.objects.end()) { notify_("SYNTH " + object.display_name + " already has a narrator; bindings never change"); return; }
            const auto definition = unbound_object_definition(state, rest);
            if (!definition) {
                notify_("SYNTH object narrator not found; create an object narrator on the server Narrator page, then /narrator object bind <number>");
                (void)refresh(std::move(snapshot));
                return;
            }
            (void)submit_command(std::move(snapshot), protocol_native::NarratorAction::bind_object, *definition, false, {}, wire);
            return;
        }
        if (word == "talk") {
            if (bound == state.objects.end()) { notify_("SYNTH " + object.display_name + " has no narrator yet; /narrator object bind <number>"); return; }
            cancel_local();
            {
                std::scoped_lock lock{mutex_};
                address_ = Address{bound->definition_id, object.identity, wire, object.display_name};
                narrator_address_.reset();
                chorus_ = false;
            }
            talking_.store(false, std::memory_order_release);
            notify_("SYNTH is talking privately to " + object.display_name + "; /narrator npcs to stop");
            return;
        }
        notify_("SYNTH sees " + object.display_name + (bound == state.objects.end() ? ": no narrator bound; /narrator object bind <number>" : ": bound; /narrator object talk"));
    }

    [[nodiscard]] bool refresh(Snapshot snapshot, bool announce = false) {
        return submit_command(std::move(snapshot), protocol_native::NarratorAction::state, {}, announce);
    }

    [[nodiscard]] bool select(Snapshot snapshot, std::string definition_id) {
        if (!protocol_native::narrator_definition_id(definition_id)) return false;
        cancel_local();
        {
            // A new selection ends a private talk with another roster narrator.
            std::scoped_lock lock{mutex_};
            narrator_address_.reset();
        }
        return submit_command(std::move(snapshot), protocol_native::NarratorAction::select, std::move(definition_id), true);
    }

    // 1-based number from the last list, else a case-insensitive name.
    [[nodiscard]] bool select_named(Snapshot snapshot, std::string_view argument) {
        const auto state = view().state;
        const auto lower = [](std::string_view value) {
            std::string out{value};
            std::ranges::transform(out, out.begin(), [](unsigned char ch) { return static_cast<char>(ch >= 'A' && ch <= 'Z' ? ch + 32 : ch); });
            return out;
        };
        std::optional<std::string> found;
        std::size_t number{};
        for (const auto ch : argument) {
            if (ch < '0' || ch > '9' || number > 99) { number = 0; break; }
            number = number * 10 + static_cast<std::size_t>(ch - '0');
        }
        if (number >= 1 && number <= state.available.size()) found = state.available[number - 1].definition_id;
        for (const auto& definition : state.available)
            if (!found && lower(definition.display_name) == lower(argument)) found = definition.definition_id;
        if (!found) {
            notify_("SYNTH private narrator not found; use /narrator list");
            (void)refresh(std::move(snapshot));
            return false;
        }
        return select(std::move(snapshot), *found);
    }

    // `/narrator retire`: removes a narrator this save applied (1-based number from the last list, else a name). The
    // library keeps it and older saves still have it; only a server that sends its trigger list knows the command.
    [[nodiscard]] bool retire_named(Snapshot snapshot, std::string_view argument) {
        const auto state = view().state;
        if (!state.triggers_known) { notify_("SYNTH private narrator: this server cannot retire narrators from a save"); return false; }
        const auto found = roster_definition(state, argument);
        if (!found) {
            notify_("SYNTH private narrator: that narrator is not in this save; use /narrator list");
            return false;
        }
        cancel_local();
        return submit_command(std::move(snapshot), protocol_native::NarratorAction::retire, found->definition_id, true);
    }

    // `/narrator talk <number or name>` (on narrator.roster.v1): typed chat, push-to-talk and scene commentary go privately
    // to a roster narrator that is not selected, for this session only. The selection stays and keeps its automatic
    // lines; naming the selected narrator simply talks to it. Selecting, retiring that narrator or `/narrator npcs` ends it.
    bool talk_named(Snapshot snapshot, std::string_view argument) {
        if (!client_.private_narrator_address_ready()) { notify_("SYNTH: talking to another narrator is unavailable on this server"); return false; }
        const auto current = view();
        if (!current.loaded) {
            notify_("SYNTH private narrator: state not loaded yet; try /narrator list");
            (void)refresh(std::move(snapshot));
            return false;
        }
        const auto found = roster_definition(current.state, argument);
        if (!found) { notify_("SYNTH private narrator: that narrator is not in this save; use /narrator list"); return false; }
        if (current.state.selected && current.state.selected->definition_id == found->definition_id) return set_talking(true);
        cancel_local();
        {
            std::scoped_lock lock{mutex_};
            address_.reset();
            narrator_address_ = NarratorAddress{found->definition_id, found->display_name};
            chorus_ = false;
        }
        // Clearing the address falls back to the selected narrator, not to NPCs.
        talking_.store(true, std::memory_order_release);
        notify_("Speaking privately to " + found->display_name + "; /narrator talk returns to the selected narrator");
        return true;
    }

    // `/narrator chorus` (on narrator.conversation.v1): typed chat and push-to-talk go to the whole chorus, the selected
    // narrator (the lead voice) and the narrators the server's conversation settings invite, for this session only. A line
    // that opens with a member's name goes to that member; otherwise the server picks, else the lead voice answers. The
    // selection never changes. `/narrator talk`, `/narrator npcs` or talking to an object leaves the chorus.
    bool talk_chorus(Snapshot snapshot) {
        if (!client_.private_narrator_chorus_ready()) { notify_("SYNTH: the narrator chorus is unavailable on this server"); return false; }
        const auto current = view();
        if (!current.loaded) {
            notify_("SYNTH private narrator: state not loaded yet; try /narrator list");
            (void)refresh(std::move(snapshot));
            return false;
        }
        if (!current.state.selected || current.state.definitions.size() < 2) {
            notify_("SYNTH narrator chorus needs a selected narrator and a second narrator in this save, invited on the server Narrator page");
            return false;
        }
        cancel_local();
        {
            std::scoped_lock lock{mutex_};
            address_.reset();
            narrator_address_.reset();
            chorus_ = true;
        }
        talking_.store(true, std::memory_order_release);
        notify_("SYNTH is talking to the narrator chorus led by " + current.state.selected->display_name +
                "; start a line with a name to choose who answers; /narrator talk returns to " + current.state.selected->display_name);
        return true;
    }

    // `/narrator accept` or `/narrator decline`: the player's answer to the Narration page update this state shows.
    [[nodiscard]] bool answer_offer(Snapshot snapshot, bool accept) {
        const auto offer = view().state.offer;
        if (!offer) { notify_("SYNTH: no narrator update is waiting; send one from the server Narration page"); return false; }
        if (accept) cancel_local();
        return submit_command(std::move(snapshot), accept ? protocol_native::NarratorAction::accept_offer
                                                           : protocol_native::NarratorAction::decline_offer, {}, false, {}, std::nullopt, offer->offer_id);
    }

    // The automatic line kinds the server switched on, once its state is loaded; empty when it sent none.
    [[nodiscard]] std::optional<std::vector<std::string>> trigger_kinds() const {
        std::scoped_lock lock{mutex_};
        if (!known_ || !state_.triggers_known) return std::nullopt;
        return state_.triggers;
    }

    // Any thread: false when the save has no selected narrator, so a script's line could never be spoken. Before the state
    // is known it can still turn out to have one.
    [[nodiscard]] bool can_speak() const {
        std::scoped_lock lock{mutex_};
        return ready() && (!known_ || (state_.selected && state_.triggers_known));
    }

    // Game thread: offers the selected narrator one automatic cue. Nothing is sent without a selection, while a narrator
    // turn is live, or for a kind the server switched off (a script's line, kind automation, has no switch of its own); a
    // refusal or failure is never shown to the player.
    [[nodiscard]] bool trigger(Snapshot snapshot, protocol_native::NarratorTrigger cue) {
        {
            std::scoped_lock lock{mutex_};
            if (!known_ || !state_.selected || (turn_ && !turn_->is_cancelled()) ||
                (cue.kind != "automation" && std::ranges::find(state_.triggers, cue.kind) == state_.triggers.end())) return false;
        }
        if (address()) return false; // Talking to an object: the narrator keeps quiet.
        return submit_turn(std::move(snapshot), protocol_native::NarratorTurnKind::trigger, {}, {}, std::move(cue));
    }

    // `/narrator read [next | stop]` (flat): the selected narrator reads the terminal entry, mod book or shared
    // note the player opened last aloud, one passage per command, word for word. The server keeps the place and the text;
    // nothing here is player speech or NPC history. Stop silences the passage at once.
    [[nodiscard]] bool read_aloud(Snapshot snapshot, std::string_view argument) {
        if (!client_.private_narrator_reading_ready()) { notify_("SYNTH private narrator: reading aloud needs the flat game with reading capture or note sharing"); return false; }
        if (argument == "stop") cancel_local();
        return submit_command(std::move(snapshot), protocol_native::NarratorAction::read, {}, false, {}, std::nullopt, 0,
                              argument.empty() ? std::string{"start"} : std::string{argument});
    }

    // Cancel Reply: the live turn and its playback stop locally at once; the server retires every unfinished reply.
    [[nodiscard]] bool cancel(Snapshot snapshot) {
        cancel_local();
        return submit_command(std::move(snapshot), protocol_native::NarratorAction::cancel, {}, false);
    }

    [[nodiscard]] bool scene(Snapshot snapshot) {
        return submit_turn(std::move(snapshot), protocol_native::NarratorTurnKind::scene, {}, {});
    }

    [[nodiscard]] bool say(Snapshot snapshot, std::string text) {
        if (text.empty() || text.size() > 4096) return false;
        return submit_turn(std::move(snapshot), protocol_native::NarratorTurnKind::typed, std::move(text), {});
    }

    [[nodiscard]] bool say_voice(Snapshot snapshot, std::vector<std::byte> wave) {
        if (wave.empty()) return false;
        return submit_turn(std::move(snapshot), protocol_native::NarratorTurnKind::voice, {}, std::move(wave));
    }

    // Dialogue Stop, combat interruption or hard halt: the live narrator turn ends locally; nothing is sent.
    void cancel_local() {
        std::scoped_lock lock{mutex_};
        if (turn_) turn_->cancel();
        turn_.reset();
    }

    void show_transcript() {
        const auto current = view();
        if (!current.loaded) { notify_("SYNTH private narrator transcript is not loaded yet; try /narrator list"); return; }
        if (current.state.transcript.empty()) { notify_("SYNTH private narrator transcript is empty"); return; }
        ui::NarratorTranscript::Page page;
        page.older = !current.state.next_cursor.empty();
        for (const auto& entry : current.state.transcript) page.entries.emplace_back(entry.display_name, entry.text);
        ui::narrator_transcript.show(transcript_lease_, std::move(page));
        notify_("Private transcript is in the chat window; /narrator older opens the previous page");
    }

    // Smart Wait (narrator.smart_wait.v1, flat): the player's description waits this long for a wait to begin.
    static constexpr std::chrono::minutes smart_wait_window{5};
    // A wait that began in time may still be running when the window closes.
    static constexpr std::chrono::minutes smart_wait_grace{1};
    static constexpr std::size_t smart_wait_bytes = 500;

    // The description as one line (white space runs become one space), or nothing when it is empty, over
    // smart_wait_bytes or holds a control character, C1 controls included, as the server's \p{Cc} refuses them.
    [[nodiscard]] static std::optional<std::string> smart_wait_line(std::string_view text) {
        std::string line;
        bool space = false;
        unsigned char previous = 0;
        for (const unsigned char ch : text) {
            if (ch == ' ' || ch == '\t' || ch == '\r' || ch == '\n') { space = !line.empty(); previous = ch; continue; }
            if (ch < 0x20 || ch == 0x7F || (previous == 0xC2 && ch >= 0x80 && ch <= 0x9F)) return std::nullopt;
            previous = ch;
            if (space) { line.push_back(' '); space = false; }
            line.push_back(static_cast<char>(ch));
        }
        if (line.empty() || line.size() > smart_wait_bytes) return std::nullopt;
        return line;
    }

    // Game thread. `/narrator wait <text>`: keeps the description for this session's next wait. Only a selected
    // narrator on a server that switched Smart Wait on for this client can tell it; nothing is sent now. When the
    // narrator tells what happened, the server gives that account—never the player's description itself—to the NPCs
    // who were nearby so they remember how the time was spent.
    bool hold_wait(std::string_view argument) {
        const auto current = view();
        if (!current.available || !current.loaded || !current.state.selected) {
            notify_("SYNTH Smart Wait is told by your private narrator; select one first (/narrator list, /narrator select <number>)");
            return false;
        }
        if (std::ranges::find(current.state.triggers, "smart_wait") == current.state.triggers.end()) {
            notify_("SYNTH Smart Wait is off; switch it on under When it speaks on the server Narration page");
            return false;
        }
        auto line = smart_wait_line(argument);
        if (!line) { notify_("SYNTH Smart Wait: describe the wait in one short line"); return false; }
        {
            std::scoped_lock lock{mutex_};
            smart_wait_ = HeldWait{std::move(*line), std::chrono::steady_clock::now() + smart_wait_window};
        }
        notify_("SYNTH Smart Wait ready: sit down and wait within five minutes; " + current.state.selected->display_name +
                " will tell you what happened");
        return true;
    }

    [[nodiscard]] bool wait_held() const {
        std::scoped_lock lock{mutex_};
        return smart_wait_.has_value();
    }

    // Game thread, at the safe pump after the game reported rest starts. A held description goes, once, only with a
    // wait that reached the end the player chose (waited_hours); a sleep, a cut-short or unreadable wait, or an expired
    // hold drops it and the player is told.
    void rested(Snapshot snapshot, bool slept, std::optional<double> waited_hours) {
        std::optional<HeldWait> held;
        {
            std::scoped_lock lock{mutex_};
            held.swap(smart_wait_);
        }
        if (!held) return;
        const char* dropped = slept ? "a sleep is not a Smart Wait"
            : std::chrono::steady_clock::now() > held->expires + smart_wait_grace ? "no wait began within five minutes"
            : !waited_hours ? "the wait was cut short" : nullptr;
        if (!dropped && trigger(std::move(snapshot), {"smart_wait", {}, std::move(held->text), std::min(*waited_hours, 24.0)})) return;
        notify_(std::string{"SYNTH Smart Wait description dropped: "} + (dropped ? dropped : "the narrator is busy"));
    }

    // Game thread: one bounded background drain of copied reply receipts.
    void pump(std::uint64_t generation) {
        bool expired = false;
        {
            std::scoped_lock lock{mutex_};
            if (smart_wait_ && std::chrono::steady_clock::now() > smart_wait_->expires + smart_wait_grace) {
                smart_wait_.reset();
                expired = true;
            }
        }
        if (expired) notify_("SYNTH Smart Wait description dropped: no wait began within five minutes");
        std::deque<PendingReceipt> pending;
        {
            std::scoped_lock lock{mutex_};
            if (receipts_.empty() || draining_) return;
            for (auto& value : receipts_) if (value.generation == generation) pending.push_back(std::move(value));
            receipts_.clear();
            if (pending.empty()) return;
            draining_ = true;
        }
        // Owned by the submitted task: a rejected, expired, cancelled or finished drain releases the slot once.
        struct Release final {
            explicit Release(PrivateNarrator* value) noexcept : owner{value} {}
            Release(const Release&) = delete;
            Release& operator=(const Release&) = delete;
            ~Release() { std::scoped_lock lock{owner->mutex_}; owner->draining_ = false; }
            PrivateNarrator* owner;
        };
        auto release = std::make_shared<Release>(this);
        const auto accepted = network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{10}, session_,
            requests_.track_response([this, release, pending = std::move(pending)](const core::CancellationToken& cancellation) {
                for (const auto& value : pending) {
                    if (stopped(cancellation) || value.generation != cancellation.generation().value()) break;
                    try { send_receipt(value, cancellation); } catch (const std::exception&) {}
                }
            }));
        (void)accepted;
    }

    // Native adapters capture only when a private change still needs a covering saved ACK.
    [[nodiscard]] bool checkpoint_due() const {
        std::scoped_lock lock{mutex_};
        return changed_serial_ > covered_serial_ && !checkpointing_ && tasks::TaskLanes::Clock::now() >= next_checkpoint_;
    }

    [[nodiscard]] bool checkpoint(Snapshot snapshot) {
        std::uint64_t serial{};
        {
            std::scoped_lock lock{mutex_};
            if (changed_serial_ <= covered_serial_ || checkpointing_) return false;
            serial = changed_serial_;
            checkpointing_ = true;
            next_checkpoint_ = tasks::TaskLanes::Clock::now() + std::chrono::seconds{5};
        }
        struct Release final {
            explicit Release(PrivateNarrator* value) : owner{value} {}
            PrivateNarrator* owner;
            ~Release() { std::scoped_lock lock{owner->mutex_}; owner->checkpointing_ = false; }
        };
        auto release = std::make_shared<Release>(this);
        const auto accepted = network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{timeout_ms_}, session_,
            requests_.track_response([this, release, serial, snapshot = std::move(snapshot)](const core::CancellationToken& cancellation) {
                bool saved{};
                try {
                    if (!stopped(cancellation)) {
                        const auto context_turn = client_.begin_context_turn();
                        saved = publish_(snapshot, cancellation).save_checkpoint_acknowledged;
                    }
                } catch (const std::exception&) {}
                std::scoped_lock lock{mutex_};
                if (saved && !stopped(cancellation)) covered_serial_ = std::max(covered_serial_, serial);
            }));
        if (accepted != tasks::SubmitResult::accepted) {
            return false;
        }
        return true;
    }

private:
    struct PendingReceipt final {
        std::uint64_t generation{};
        ContextBinding binding;
        protocol_native::NarratorReceipt receipt;
        Snapshot snapshot;
        core::CancellationToken owner;
        std::vector<std::string> guests;
    };

    [[nodiscard]] bool stopped(const core::CancellationToken& cancellation) const noexcept {
        return cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire);
    }

    [[nodiscard]] bool admissible(const Snapshot& snapshot) {
        if (!snapshot || snapshot->generation() != session_.generation() || session_.is_cancelled()) return false;
        if (!ready()) { notify_("SYNTH private narrator is unavailable on this server"); return false; }
        return true;
    }

    struct Address final {
        std::string definition_id;
        core::TalkingObjectIdentity identity;
        protocol_native::NarratorObjectRef wire;
        std::string display_name;
    };
    // An unselected roster narrator spoken to privately (`/narrator talk`); never together with an object address.
    struct NarratorAddress final {
        std::string definition_id;
        std::string display_name;
    };

    [[nodiscard]] std::optional<Address> address() const {
        std::scoped_lock lock{mutex_};
        return address_;
    }
    [[nodiscard]] std::string addressed_narrator_id() const {
        std::scoped_lock lock{mutex_};
        return narrator_address_ ? narrator_address_->definition_id : std::string{};
    }
    void clear_address() {
        std::scoped_lock lock{mutex_};
        address_.reset();
        narrator_address_.reset();
        chorus_ = false;
    }

    // A narrator this save applied: its exact definition id (the chat Narrator tab), a 1-based number from the last list,
    // else a case-insensitive name. A save may still apply a narrator the library has since retired, so its own roster
    // names count too.
    [[nodiscard]] static std::optional<protocol_native::NarratorRef> roster_definition(const protocol_native::NarratorState& state,
                                                                                    std::string_view argument) {
        if (protocol_native::narrator_definition_id(argument)) {
            const auto exact = std::ranges::find(state.definitions, argument, &protocol_native::NarratorRef::definition_id);
            return exact == state.definitions.end() ? std::nullopt : std::optional{*exact};
        }
        const auto lower = [](std::string_view value) {
            std::string out{value};
            std::ranges::transform(out, out.begin(), [](unsigned char ch) { return static_cast<char>(ch >= 'A' && ch <= 'Z' ? ch + 32 : ch); });
            return out;
        };
        std::optional<std::string> found;
        std::size_t number{};
        for (const auto ch : argument) {
            if (ch < '0' || ch > '9' || number > 99) { number = 0; break; }
            number = number * 10 + static_cast<std::size_t>(ch - '0');
        }
        if (number >= 1 && number <= state.available.size()) found = state.available[number - 1].definition_id;
        for (const auto* names : {&state.available, &state.definitions})
            for (const auto& definition : *names)
                if (!found && lower(definition.display_name) == lower(argument)) found = definition.definition_id;
        const auto applied = std::ranges::find_if(state.definitions, [&](const auto& ref) { return found && ref.definition_id == *found; });
        if (applied == state.definitions.end()) return std::nullopt;
        return *applied;
    }

    [[nodiscard]] static protocol_native::NarratorObjectRef to_wire(const core::TalkingObjectIdentity& identity) {
        return {identity.ref_plugin, core::talking_object_wire_id(identity.ref_id), identity.base_plugin,
                core::talking_object_wire_id(identity.base_id)};
    }

    // 1-based number into the object definitions not yet bound to an object in this state, else a case-insensitive name.
    [[nodiscard]] static std::optional<std::string> unbound_object_definition(const protocol_native::NarratorState& state,
                                                                              std::string_view argument) {
        std::vector<const protocol_native::NarratorRef*> unbound;
        for (const auto& definition : state.object_definitions)
            if (std::ranges::none_of(state.objects, [&](const auto& bound) { return bound.definition_id == definition.definition_id; }))
                unbound.push_back(&definition);
        const auto lower = [](std::string_view value) {
            std::string out{value};
            std::ranges::transform(out, out.begin(), [](unsigned char ch) { return static_cast<char>(ch >= 'A' && ch <= 'Z' ? ch + 32 : ch); });
            return out;
        };
        std::size_t number{};
        for (const auto ch : argument) {
            if (ch < '0' || ch > '9' || number > 99) { number = 0; break; }
            number = number * 10 + static_cast<std::size_t>(ch - '0');
        }
        if (number >= 1 && number <= unbound.size()) return unbound[number - 1]->definition_id;
        for (const auto* definition : unbound)
            if (!argument.empty() && lower(definition->display_name) == lower(argument)) return definition->definition_id;
        return std::nullopt;
    }

    [[nodiscard]] bool submit_command(Snapshot snapshot, protocol_native::NarratorAction action, std::string definition_id,
                                      bool announce, std::string cursor = {},
                                      std::optional<protocol_native::NarratorObjectRef> bound_object = std::nullopt,
                                      std::uint64_t offer_id = 0, std::string read_op = {}) {
        if (!admissible(snapshot)) return false;
        // A passage read aloud is owned like a narrator turn, so Dialogue Stop, /narrator cancel or the next turn silences it.
        const auto reads = action == protocol_native::NarratorAction::read && read_op != "stop";
        auto owner = session_;
        if (reads) {
            std::scoped_lock lock{mutex_};
            if (turn_) turn_->cancel();
            turn_.emplace(session_);
            owner = turn_->token();
        }
        const auto accepted = network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{timeout_ms_}, owner,
            requests_.track_response([this, snapshot = std::move(snapshot), action, definition_id = std::move(definition_id), announce,
                                      cursor = std::move(cursor), bound_object = std::move(bound_object), offer_id,
                                      read_op = std::move(read_op), reads](const core::CancellationToken& cancellation) {
                if (stopped(cancellation)) return;
                try {
                    const auto context_turn = client_.begin_context_turn();
                    const auto context = publish_(snapshot, cancellation);
                    if (context.status != RequestStatus::complete) {
                        if (!stopped(cancellation)) notify_("SYNTH private narrator could not publish the scene: " + context.detail);
                        return;
                    }
                    const auto outcome = client_.send_narrator("narrator_command", context.context_binding,
                        [&](const protocol_native::EventContext& event) {
                            return protocol_native::encode_narrator_command(event, action, definition_id, cursor, bound_object, offer_id, read_op);
                        });
                    const auto mutating = action == protocol_native::NarratorAction::select || action == protocol_native::NarratorAction::bind_object ||
                        action == protocol_native::NarratorAction::retire || action == protocol_native::NarratorAction::accept_offer || reads;
                    if (failure_code(outcome) == "narrator_state_changed" && !stopped(cancellation))
                        resync(context.context_binding, cancellation);
                    if (!absorb(outcome, cancellation, mutating) || stopped(cancellation)) {
                        if (!stopped(cancellation)) notify_("SYNTH private narrator: " + failure(outcome));
                        return;
                    }
                    if (action == protocol_native::NarratorAction::read) present_reading(outcome, snapshot, cancellation);
                    else if (action == protocol_native::NarratorAction::cancel) notify_("SYNTH private narrator reply cancelled");
                    else if (action == protocol_native::NarratorAction::transcript) show_transcript();
                    else if (action == protocol_native::NarratorAction::bind_object) notify_("SYNTH object narrator bound; /narrator object talk");
                    else if (action == protocol_native::NarratorAction::retire) notify_("SYNTH narrator retired from this save; the library and older saves keep it");
                    else if (action == protocol_native::NarratorAction::accept_offer) notify_("SYNTH narrator update applied to this save");
                    else if (action == protocol_native::NarratorAction::decline_offer) notify_("SYNTH narrator update declined");
                    else if (announce) announce_state(action == protocol_native::NarratorAction::select);
                } catch (const std::exception& error) {
                    if (!stopped(cancellation)) notify_(std::string{"SYNTH private narrator: "} + error.what());
                }
            }));
        if (accepted != tasks::SubmitResult::accepted) { notify_("SYNTH network queue is full; narrator request discarded"); return false; }
        return true;
    }

    [[nodiscard]] bool submit_turn(Snapshot snapshot, protocol_native::NarratorTurnKind kind, std::string text,
                                   std::vector<std::byte> wave, std::optional<protocol_native::NarratorTrigger> cue = std::nullopt) {
        if (!admissible(snapshot)) return false;
        const auto automatic = kind == protocol_native::NarratorTurnKind::trigger;
        protocol_native::NarratorTurn turn{kind, {}, {}, std::move(text), std::nullopt};
        turn.trigger = std::move(cue);
        std::optional<core::CancellationToken> owner;
        // An addressed object takes typed and push-to-talk turns, never scene commentary (that is the narrator's). The
        // exact identity must still be in this snapshot within range; nothing else is ever adopted in its place.
        if (const auto current = address(); current && kind != protocol_native::NarratorTurnKind::scene && !automatic) {
            const auto found = core::locate_talking_object(*snapshot, current->identity);
            if (!found) {
                clear_address();
                notify_("SYNTH " + current->display_name + " is out of reach; look at it and use /narrator object talk again");
                return false;
            }
            bool loaded{};
            {
                std::scoped_lock lock{mutex_};
                loaded = known_.has_value();
                if (loaded) {
                    turn.definition_id = current->definition_id;
                    turn.state_id = state_.state_id;
                    turn.object = current->wire;
                    turn.object_name = found->display_name;
                    if (turn_) turn_->cancel();
                    turn_.emplace(session_);
                    owner = turn_->token();
                }
            }
            if (!loaded) {
                notify_("SYNTH private narrator: state not loaded yet; try /narrator list");
                return false;
            }
        } else {
            std::scoped_lock lock{mutex_};
            if (narrator_address_ && !automatic && known_) {
                // An addressed roster narrator takes typed, push-to-talk and scene turns; automatic lines stay the selected one's.
                turn.definition_id = narrator_address_->definition_id;
                turn.state_id = state_.state_id;
                turn.addressed = true;
                if (turn_) turn_->cancel();
                turn_.emplace(session_);
                owner = turn_->token();
            } else if (!known_ || !state_.selected) {
                // Selection belongs to the save; never guess one.
            } else {
                turn.definition_id = state_.selected->definition_id;
                turn.state_id = state_.state_id;
                // In the chorus the player's own typed and push-to-talk lines go to the whole chorus; the lead voice is named.
                turn.group = chorus_ && (kind == protocol_native::NarratorTurnKind::typed || kind == protocol_native::NarratorTurnKind::voice);
                // Automatic comments: the server's chorus settings may let another member speak an automatic cue.
                turn.speaker_choice = automatic && client_.private_narrator_chorus_ready();
                if (turn_) turn_->cancel();
                turn_.emplace(session_);
                owner = turn_->token();
            }
        }
        if (!owner) {
            if (automatic) return false;
            notify_("SYNTH private narrator: select a narrator first (/narrator list, then /narrator select <number>)");
            (void)refresh(std::move(snapshot));
            return false;
        }
        const auto accepted = network_.try_submit("network", tasks::TaskClass::current_turn,
            tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{timeout_ms_ * 2ULL}, *owner,
            requests_.track_response([this, snapshot = std::move(snapshot), turn = std::move(turn), wave = std::move(wave)](
                const core::CancellationToken& cancellation) mutable {
                if (stopped(cancellation)) return;
                const auto quiet_failure = turn.kind == protocol_native::NarratorTurnKind::trigger;
                try { run_turn(snapshot, std::move(turn), std::move(wave), cancellation); }
                catch (const std::exception& error) {
                    if (!stopped(cancellation) && !quiet_failure) notify_(std::string{"SYNTH private narrator: "} + error.what());
                }
            }));
        if (accepted != tasks::SubmitResult::accepted) {
            if (!automatic) notify_("SYNTH network queue is full; narrator input discarded");
            return false;
        }
        return true;
    }

    // Network worker: says where the reading stands and hands the passage to the narrator's voice. No receipt follows; the
    // server recorded the passage when it answered.
    void present_reading(const RequestOutcome& outcome, const Snapshot& snapshot, const core::CancellationToken& cancellation) {
        const auto state = view().state;
        if (!state.reading) return;
        const auto& reading = *state.reading;
        const auto part = "part " + std::to_string(reading.passage) + " of " + std::to_string(reading.passages);
        const auto reader = state.selected ? state.selected->display_name : std::string{"The narrator"};
        if (reading.status == "stopped") { notify_("SYNTH stopped reading " + reading.title + " at " + part); return; }
        notify_("SYNTH " + reader + " reads " + reading.title + ", " + part +
                (reading.status == "finished" ? " (the end)" : "; /narrator read next continues"));
        for (const auto& candidate : outcome.lines) {
            const auto* reply = std::get_if<protocol_native::NarratorReply>(&candidate.payload);
            if (!reply || stopped(cancellation)) continue;
            auto line = candidate;
            protocol_native::Dialogue dialogue{protocol_native::Narrator{"narrator", reply->narrator.display_name}, reply->text,
                                               std::nullopt, reply->speech, std::nullopt, false};
            line.payload = dialogue;
            present_(line, dialogue, snapshot, cancellation, [](presentation::DialogueDelivery, bool) {});
        }
    }

    // Network worker. Upload, publish and the turn share one context transaction; the player's input is recorded by the
    // server before its provider call, and the reply is presented only while this turn still owns the narrator.
    void run_turn(const Snapshot& snapshot, protocol_native::NarratorTurn turn, std::vector<std::byte> wave,
                  const core::CancellationToken& cancellation) {
        if (turn.kind == protocol_native::NarratorTurnKind::voice) {
            const auto sha256 = media_fetch::sha256_hex(wave);
            turn.media = protocol_native::Media{"media/" + sha256, "audio/wav", sha256, static_cast<std::uint64_t>(wave.size())};
            std::string body(reinterpret_cast<const char*>(wave.data()), wave.size());
            const auto upload = client_.upload_media(*turn.media, std::move(body), [this, cancellation] { return stopped(cancellation); });
            if (!upload.delivered() || upload.response.status < 200 || upload.response.status >= 300) {
                if (!stopped(cancellation)) notify_("SYNTH narrator microphone upload failed");
                return;
            }
        }
        const auto context_turn = client_.begin_context_turn();
        if (stopped(cancellation)) return;
        const auto automatic = turn.kind == protocol_native::NarratorTurnKind::trigger;
        const auto context = publish_(snapshot, cancellation);
        if (context.status != RequestStatus::complete) {
            if (!stopped(cancellation) && !automatic) notify_("SYNTH private narrator could not publish the scene: " + context.detail);
            return;
        }
        send_turn(snapshot, turn, context.context_binding, cancellation, {});
    }

    // Guests reuse the original turn and context. They cannot publish a new scene or supersede newer input.
    void send_turn(const Snapshot& snapshot, const protocol_native::NarratorTurn& turn, ContextBinding binding,
                   const core::CancellationToken& cancellation, std::vector<std::string> guests) {
        if (stopped(cancellation)) return;
        const bool joining = turn.kind == protocol_native::NarratorTurnKind::guest;
        binding.cancellation = cancellation;
        const auto outcome = client_.send_narrator("narrator_turn", binding, [&](const protocol_native::EventContext& event) {
            return protocol_native::encode_narrator_turn(event, turn);
        });
        if (!joining) (void)absorb(outcome, cancellation, true);
        if (stopped(cancellation)) return;
        const protocol_native::Line* reply_line{};
        for (const auto& line : outcome.lines)
            if (std::holds_alternative<protocol_native::NarratorReply>(line.payload)) reply_line = &line;
        if (outcome.status != RequestStatus::complete || !reply_line) {
            // An automatic cue the server skipped or could not voice stays silent; the player asked for nothing.
            if (!joining && turn.kind != protocol_native::NarratorTurnKind::trigger) notify_("SYNTH private narrator: " + failure(outcome));
            if (failure_code(outcome) == "narrator_state_changed" || failure_code(outcome) == "narrator_selection_changed")
                resync(binding, cancellation);
            // A narrator retired, selected or no longer addressable ends the private talk; the next line goes to the selection.
            if (const auto code = failure_code(outcome); turn.addressed && (code == "narrator_definition_unknown" ||
                code == "narrator_address_invalid" || code == "narrator_address_unavailable")) {
                std::scoped_lock lock{mutex_};
                if (narrator_address_ && narrator_address_->definition_id == turn.definition_id) narrator_address_.reset();
            }
            // A server whose conversation invites nobody refuses the chorus; the next line goes to the selected narrator.
            if (turn.group && failure_code(outcome) == "narrator_chorus_unavailable") {
                std::scoped_lock lock{mutex_};
                chorus_ = false;
            }
            return;
        }
        const auto& reply = std::get<protocol_native::NarratorReply>(reply_line->payload);
        // A chorus line, or an automatic cue that let the server pick its speaker, is answered by the member this turn's own
        // state names in routed_id; any other turn by its definition.
        std::string answering = turn.definition_id;
        if (turn.group || turn.speaker_choice)
            for (const auto& line : outcome.lines)
                if (const auto* state = std::get_if<protocol_native::NarratorState>(&line.payload); state && !state->routed_id.empty())
                    answering = state->routed_id;
        if (reply.narrator.definition_id != answering) return;
        if (joining) {
            std::scoped_lock lock{mutex_};
            if (state_.state_id != turn.state_id || reply.parent_state_id != turn.state_id ||
                std::ranges::none_of(state_.definitions, [&](const auto& ref) {
                    return ref.definition_id == turn.definition_id && ref.revision_id == reply.narrator.revision_id;
                })) return;
        }
        auto line = *reply_line;
        protocol_native::Dialogue dialogue{protocol_native::Narrator{"narrator", reply.narrator.display_name}, reply.text,
                                           std::nullopt, reply.speech, std::nullopt, false};
        line.payload = dialogue;
        PendingReceipt pending{line.generation, ContextBinding{line.generation, line.context_sequence, {}, outcome.turn_id},
                               {line.request_id, reply.narrator, reply.parent_state_id, {}},
                               !turn.object && !turn.addressed && (joining || turn.kind == protocol_native::NarratorTurnKind::typed ||
                                   turn.kind == protocol_native::NarratorTurnKind::voice) ? snapshot : Snapshot{},
                               cancellation, std::move(guests)};
        present_(line, dialogue, snapshot, cancellation,
            [this, pending = std::move(pending)](presentation::DialogueDelivery terminal, bool cancelled) mutable {
                using presentation::DialogueDelivery;
                if (terminal == DialogueDelivery::text_complete) return; // Text alone is never heard.
                pending.receipt.outcome = terminal == DialogueDelivery::spoken && !cancelled
                    ? protocol_native::NarratorReceiptOutcome::audio_completed
                    : cancelled ? protocol_native::NarratorReceiptOutcome::interrupted : protocol_native::NarratorReceiptOutcome::failed;
                try {
                    std::scoped_lock lock{mutex_};
                    if (receipts_.size() < 4) receipts_.push_back(std::move(pending));
                } catch (...) {}
            });
        // Player-confirmed actions offered after the reply (narrator.actions.v1) wait for the confirm box; the player
        // decides, and nothing runs before the reply has finished playing.
        if (!joining && act_)
            for (const auto& candidate : outcome.lines)
                if (std::holds_alternative<protocol_native::Action>(candidate.payload)) act_(candidate, snapshot, cancellation);
    }

    // Network worker. Receipts are never retried; only an exact accepted completed-audio receipt raises the frontier.
    void send_receipt(const PendingReceipt& value, const core::CancellationToken& cancellation) {
        const auto context_turn = client_.begin_context_turn();
        if (stopped(cancellation)) return;
        auto binding = value.binding;
        binding.cancellation = cancellation;
        const auto outcome = client_.send_narrator("narrator_receipt", binding, [&](const protocol_native::EventContext& event) {
            return protocol_native::encode_narrator_receipt(event, value.receipt);
        });
        const auto* status = outcome.lines.size() == 4 ? std::get_if<protocol_native::Status>(&outcome.lines[1].payload) : nullptr;
        const auto accepted = outcome.status == RequestStatus::complete && status && status->code == "narrator_receipt_accepted";
        const auto spoken = accepted && status->detail == "spoken" &&
            value.receipt.outcome == protocol_native::NarratorReceiptOutcome::audio_completed;
        if (failure_code(outcome) == "narrator_state_changed" && !stopped(cancellation)) {
            resync(binding, cancellation);
            return;
        }
        if (spoken && value.snapshot) {
            const auto* child = std::get_if<protocol_native::NarratorState>(&outcome.lines[2].payload);
            if (!child || child->state_id <= value.receipt.parent_state_id) return;
            {
                std::scoped_lock lock{mutex_};
                if (state_.state_id != value.receipt.parent_state_id || !state_.selected || !child->selected ||
                    state_.selected->definition_id != child->selected->definition_id ||
                    state_.selected->revision_id != child->selected->revision_id) return;
            }
            if (!absorb(outcome, cancellation, true) || stopped(value.owner) || stopped(cancellation) ||
                child->guest_id.empty() || value.guests.size() >= 3 ||
                std::ranges::find(value.guests, child->guest_id) != value.guests.end()) return;
            auto guests = value.guests;
            guests.push_back(child->guest_id);
            const protocol_native::NarratorTurn turn{protocol_native::NarratorTurnKind::guest, child->guest_id, child->state_id};
            send_turn(value.snapshot, turn, value.binding, value.owner, std::move(guests));
            return;
        }
        (void)absorb(outcome, cancellation, spoken);
        if (!accepted && !stopped(cancellation) && failure_code(outcome) == "narrator_reply_stale")
            notify_("SYNTH private narrator reply was superseded and is not in the transcript");
    }

    // Network worker, still in the refused turn's context transaction: reload the authoritative state under the same
    // acknowledged binding so the player's next attempt names the current checkpoint.
    void resync(ContextBinding binding, const core::CancellationToken& cancellation) {
        binding.cancellation = cancellation;
        binding.turn_id.clear();
        try {
            (void)absorb(client_.send_narrator("narrator_command", binding, [](const protocol_native::EventContext& event) {
                return protocol_native::encode_narrator_command(event, protocol_native::NarratorAction::state);
            }), cancellation, false);
        } catch (const std::exception&) {}
    }

    // Adopt the newest narrator_state of this generation. A mutating request whose state differs from the one this
    // client last saw committed a private change, which makes a covering checkpoint due.
    bool absorb(const RequestOutcome& outcome, const core::CancellationToken& cancellation, bool mutating) {
        const protocol_native::NarratorState* latest{};
        std::uint64_t generation{};
        for (const auto& line : outcome.lines)
            if (const auto* state = std::get_if<protocol_native::NarratorState>(&line.payload)) { latest = state; generation = line.generation; }
        if (!latest || generation != session_.generation().value() || stopped(cancellation)) return latest != nullptr;
        bool changed{};
        std::optional<protocol_native::NarratorOffer> fresh_offer;
        std::string unaddressed;
        {
            std::scoped_lock lock{mutex_};
            // A refresh can replace the selected revision while a previous speaker is still playing.
            if (turn_ && state_.selected && (!latest->selected ||
                state_.selected->definition_id != latest->selected->definition_id ||
                state_.selected->revision_id != latest->selected->revision_id)) turn_->cancel();
            // A Narration page update is announced once; the player answers with /narrator accept or decline.
            if (latest->offer && latest->offer->offer_id != announced_offer_) {
                announced_offer_ = latest->offer->offer_id;
                fresh_offer = latest->offer;
            }
            changed = mutating && (!known_ || *known_ != latest->state_id);
            known_ = latest->state_id;
            state_ = *latest;
            // The addressed roster narrator left the roster or became the selection: talk to the selection again.
            if (narrator_address_ && ((latest->selected && latest->selected->definition_id == narrator_address_->definition_id) ||
                std::ranges::none_of(latest->definitions, [&](const auto& ref) { return ref.definition_id == narrator_address_->definition_id; }))) {
                unaddressed = narrator_address_->display_name;
                narrator_address_.reset();
            }
            if (changed) {
                ++changed_serial_;
                next_checkpoint_ = tasks::TaskLanes::Clock::now();
            }
        }
        if (changed) changed_(generation, cancellation);
        if (!unaddressed.empty()) notify_("SYNTH is no longer speaking privately to " + unaddressed);
        if (fresh_offer)
            notify_(std::string{fresh_offer->switch_selection ? "SYNTH: switch to " : "SYNTH: update "} +
                    fresh_offer->narrator.display_name + " revision " +
                    std::to_string(fresh_offer->narrator.revision_id) + " for this save; /narrator accept or /narrator decline");
        return true;
    }

    void announce_state(bool selected) {
        const auto state = view().state;
        if (selected && state.selected) { notify_("SYNTH private narrator selected: " + state.selected->display_name); return; }
        if (state.triggers_known && !state.definitions.empty()) {
            std::string roster{"SYNTH narrators in this save:"};
            for (const auto& definition : state.definitions) roster += " " + definition.display_name;
            notify_(roster);
        }
        if (state.available.empty()) { notify_("SYNTH has no private narrators; create one on the server Narrator page"); return; }
        std::string list{"SYNTH private narrators:"};
        for (std::size_t index = 0; index < state.available.size(); ++index) {
            const auto& definition = state.available[index];
            list += " " + std::to_string(index + 1) + ". " + definition.display_name;
            if (state.selected && state.selected->definition_id == definition.definition_id) {
                list += state.selected->revision_id == definition.revision_id ? " (selected)" : " (selected, older revision)";
            }
        }
        notify_(list);
    }

    [[nodiscard]] static std::string failure_code(const RequestOutcome& outcome) {
        for (const auto& line : outcome.lines)
            if (const auto* status = std::get_if<protocol_native::Status>(&line.payload); status && status->code != "narrator_receipt_accepted")
                return status->code == "narrator_failed" && !status->detail.empty() ? status->detail : status->code;
        return {};
    }

    [[nodiscard]] static std::string failure(const RequestOutcome& outcome) {
        const auto code = failure_code(outcome);
        if (code == "narrator_not_selected") return "select a narrator first";
        if (code == "narrator_scene_unavailable") return "no current scene to comment on";
        if (code == "narrator_cursor_stale") return "the transcript changed; use /narrator transcript again";
        if (code == "narrator_save_definition_limit") return "this save already uses 16 narrator definitions";
        if (code == "narrator_definition_changed") return "the narrator was edited while replying; try again";
        if (code == "narrator_state_changed" || code == "narrator_selection_changed") return "the narrator changed; try again";
        if (code == "narrator_speech_unavailable" || code == "speech_unavailable") return "the narrator's profile has no voice";
        if (code == "narrator_provider_unsupported") return "the narrator's profile has no supported language model";
        if (code == "speech_not_recognized") return "speech was not recognized; try again";
        if (code == "narrator_object_unavailable") return "talking objects are not available on this server yet";
        if (code == "narrator_object_unbound") return "that object has no narrator; use /narrator object bind";
        if (code == "narrator_object_mismatch") return "that is not the object this narrator belongs to";
        if (code == "narrator_object_bound") return "that narrator or object is already bound";
        if (code == "narrator_not_applied") return "that narrator is not in this save";
        if (code == "narrator_definition_unknown") return "that narrator is no longer in this save";
        if (code == "narrator_address_invalid") return "that narrator cannot be spoken to privately; /narrator talk returns to the selected narrator";
        if (code == "narrator_address_unavailable") return "talking to another narrator is not available on this server";
        if (code == "narrator_chorus_unavailable") return "the chorus needs a second narrator invited on the server Narrator page; talking to the selected narrator";
        if (code == "reading_unavailable") return "open a terminal entry or mod book, or share a note, first";
        if (code == "reading_kind_unsupported") return "magazines and holotapes are not read aloud";
        if (code == "reading_none") return "nothing is being read; use /narrator read";
        if (code == "reading_busy") return "a companion is reading aloud; ask them to stop first";
        if (!code.empty()) return code;
        return outcome.detail.empty() ? std::string{"request failed"} : outcome.detail;
    }

    SynthClient& client_;
    tasks::TaskLanes& network_;
    DialogueRequests& requests_;
    const std::atomic_bool& terminal_;
    const core::CancellationToken session_;
    const Publish publish_;
    const Present present_;
    const Changed changed_;
    const Notify notify_;
    const std::uint32_t timeout_ms_;
    const Act act_;
    const std::uint64_t transcript_lease_;
    std::atomic_bool talking_{};
    std::optional<Address> address_;
    std::optional<NarratorAddress> narrator_address_;
    // `/narrator chorus`: the player's typed and push-to-talk lines go to the whole chorus (this session only).
    bool chorus_{};
    // One held Smart Wait description; this object lives for one runtime generation, so a load drops it.
    struct HeldWait final { std::string text; std::chrono::steady_clock::time_point expires; };
    std::optional<HeldWait> smart_wait_;
    mutable std::mutex mutex_;
    std::optional<std::uint64_t> known_;
    protocol_native::NarratorState state_;
    std::optional<core::CancellationSource> turn_;
    std::deque<PendingReceipt> receipts_;
    bool draining_{};
    bool checkpointing_{};
    std::uint64_t changed_serial_{}, covered_serial_{};
    std::uint64_t announced_offer_{};
    tasks::TaskLanes::Clock::time_point next_checkpoint_{};
};

}  // namespace synth::client
