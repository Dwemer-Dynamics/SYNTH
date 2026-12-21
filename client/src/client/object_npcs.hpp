#pragma once

#include "client/synth_client.hpp"
#include "context/context.hpp"
#include "core/cancellation.hpp"
#include "core/snapshot.hpp"
#include "core/talking_object.hpp"
#include "core/task_lanes.hpp"
#include "protocol/json.hpp"
#include "protocol/v1_codec.hpp"

#include <algorithm>
#include <atomic>
#include <cctype>
#include <charconv>
#include <chrono>
#include <cstddef>
#include <cstdio>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::client {

// Object NPCs for one flat runtime session (npc.object.v1, server NpcRegistration\ObjectNpcWire): `/npc make <name> | <bio>`
// turns the one item the player aims at or holds into a public NPC, and lines go to it while that exact item is aimed at or
// held (PlayerDialogue asks aimed() before its actor fallback). The playthrough's object NPCs are listed once per session, so
// they keep answering after a load. The command is never player speech or history.
//
// Threads: parse, make, pump, aimed and locate run on the game thread with copied values; requests run on the session's
// network lane, which the session joins before this object is destroyed. A new runtime generation is a new object.
class ObjectNpcs final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Notify = std::function<void(std::string)>;

    static constexpr std::size_t max_name_characters = 64;
    static constexpr std::size_t max_bio_characters = 1000;

    struct Dependencies final {
        SynthClient& client;
        tasks::TaskLanes& network;
        const std::atomic_bool& terminal;
        core::CancellationToken session;
        Notify notify;
    };

    struct Command final {
        bool malformed{true};
        std::string name, bio;
        bool is_private{};
        std::string voice_id;
    };

    explicit ObjectNpcs(Dependencies dependencies)
        : client_{dependencies.client}, network_{dependencies.network}, terminal_{dependencies.terminal},
          session_{std::move(dependencies.session)}, notify_{std::move(dependencies.notify)} {
        if (!notify_) throw std::invalid_argument{"object npcs require a notification sink"};
    }

    ObjectNpcs(const ObjectNpcs&) = delete;
    ObjectNpcs& operator=(const ObjectNpcs&) = delete;

    // `/npc make [--private] [--voice <voice_id>] <name>` or `... <name> | <bio>`: a name of 1 to 64 and a bio of up to
    // 1000 characters of UTF-8 text without control characters. Optional leading flags are case-insensitive; voice_id is
    // validated token text (`[A-Za-z0-9_.-]+`, 1-128 chars, no `..`). Anything else starting with `/npc` is malformed.
    [[nodiscard]] static std::optional<Command> parse(std::string_view text) {
        constexpr std::string_view space{" \t\r\n\v\f"}, token{"/npc"};
        const auto trim = [&](std::string_view value) {
            const auto begin = value.find_first_not_of(space);
            return begin == std::string_view::npos ? std::string_view{} : value.substr(begin, value.find_last_not_of(space) - begin + 1);
        };
        const auto lower = [](std::string_view value) {
            std::string out;
            out.reserve(value.size());
            for (const unsigned char ch : value) out.push_back(static_cast<char>(std::tolower(ch)));
            return out;
        };
        text = trim(text);
        if (!text.starts_with(token) || (text.size() > token.size() && space.find(text[token.size()]) == std::string_view::npos))
            return std::nullopt;
        auto rest = trim(text.substr(token.size()));
        if (!rest.starts_with("make") || (rest.size() > 4 && space.find(rest[4]) == std::string_view::npos)) return Command{};
        rest = trim(rest.substr(4));
        bool is_private{};
        bool saw_private{}, saw_voice{};
        std::string voice_id;
        while (rest.starts_with("--")) {
            const auto sep = rest.find_first_of(space);
            const auto flag = lower(sep == std::string_view::npos ? rest : rest.substr(0, sep));
            rest = sep == std::string_view::npos ? std::string_view{} : trim(rest.substr(sep));
            if (flag == "--private") {
                if (saw_private) return Command{};
                saw_private = true;
                is_private = true;
            } else if (flag == "--voice") {
                if (saw_voice || rest.empty()) return Command{};
                const auto vsep = rest.find_first_of(space);
                const auto value = vsep == std::string_view::npos ? rest : rest.substr(0, vsep);
                if (value.starts_with("--") || value.find('|') != std::string_view::npos ||
                    !protocol_native::valid_object_npc_voice_id(value))
                    return Command{};
                saw_voice = true;
                voice_id = std::string{value};
                rest = vsep == std::string_view::npos ? std::string_view{} : trim(rest.substr(vsep));
            } else {
                return Command{};
            }
        }
        const auto bar = rest.find('|');
        const auto name = trim(rest.substr(0, bar));
        const auto bio = bar == std::string_view::npos ? std::string_view{} : trim(rest.substr(bar + 1));
        if (name.empty() || !clean(name, max_name_characters) || !clean(bio, max_bio_characters)) return Command{};
        return Command{false, std::string{name}, std::string{bio}, is_private, std::move(voice_id)};
    }

    // Game thread: register the aimed or held item. Actors are never candidates, stacks and runtime-created (0xFF) items are
    // refused, and so is an item that already is a talking object or an object NPC.
    void make(Snapshot snapshot, Command command, const std::vector<protocol_native::NarratorObjectRef>& talking_objects) {
        std::string refusal;
        if (command.malformed)
            refusal = "Use /npc make [--private] [--voice <voice_id>] <name> | <short bio> while looking at one item";
        else if (!client_.uses_object_npc_contract()) refusal = "SYNTH object NPCs are not available in this game version";
        else if (!client_.object_npcs_ready() || terminal_.load(std::memory_order_acquire))
            refusal = "SYNTH object NPCs are not available on this server";
        else if (!snapshot || snapshot->generation() != session_.generation()) refusal = "SYNTH object NPCs: try again";
        std::optional<core::TalkingObjectCandidate> item;
        if (refusal.empty()) {
            const auto scan = core::scan_talking_object(*snapshot);
            if (scan.status == core::TalkingObjectScanStatus::ambiguous) refusal = "SYNTH sees more than one object; aim at a single item";
            else if (!scan.object || scan.object->kind != core::TalkingObjectKind::item)
                refusal = "SYNTH sees no single item to make an NPC; look at one item (not a stack or a person)";
            else item = scan.object;
        }
        if (refusal.empty() && item->identity.runtime_created())
            refusal = "SYNTH cannot make an NPC of an item the game created at runtime yet";
        const auto binding = item ? wire(item->identity) : protocol_native::NarratorObjectRef{};
        if (refusal.empty() && std::ranges::find(talking_objects, binding) != talking_objects.end())
            refusal = "SYNTH " + item->display_name + " is a talking object; it cannot also be an NPC";
        if (refusal.empty()) {
            std::scoped_lock lock{mutex_};
            if (std::ranges::any_of(entries_, [&](const auto& entry) { return entry.binding == binding; }))
                refusal = "SYNTH " + item->display_name + " is already an NPC";
        }
        if (refusal.empty() && busy_.exchange(true, std::memory_order_acq_rel)) refusal = "SYNTH is already making an NPC";
        if (!refusal.empty()) { notify_(std::move(refusal)); return; }
        char form_id[11]{};
        std::snprintf(form_id, sizeof(form_id), "0x%08X", item->form_id);
        const auto playthrough = snapshot->player().playthrough_id();
        protocol_native::Identity actor{form_id, *item->identity.ref_plugin, playthrough, command.name};
        const auto accepted = network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{30}, session_,
            [this, release = std::make_shared<Release>(busy_), actor = std::move(actor), binding, playthrough,
             bio = std::move(command.bio), is_private = command.is_private, voice_id = std::move(command.voice_id)](
                const core::CancellationToken& cancellation) {
                if (!stopped(cancellation)) register_item(actor, binding, playthrough, bio, is_private, voice_id, cancellation);
            });
        if (accepted != tasks::SubmitResult::accepted) notify_("SYNTH network queue is full; the NPC was not made");
    }

    // Game thread, once per frame: list the playthrough's object NPCs once per session (retried every 15 seconds until the
    // session is active in the playthrough).
    void pump(const std::string& playthrough) {
        if (playthrough.empty() || !client_.object_npcs_ready() || terminal_.load(std::memory_order_acquire) || listed_.load() ||
            listing_.load(std::memory_order_acquire) || tasks::TaskLanes::Clock::now() < next_listing_) return;
        listing_.store(true, std::memory_order_release);
        next_listing_ = tasks::TaskLanes::Clock::now() + std::chrono::seconds{15};
        const auto accepted = network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{30}, session_,
            [this, release = std::make_shared<Release>(listing_), playthrough](const core::CancellationToken& cancellation) {
                if (!stopped(cancellation)) list(playthrough);
            });
        (void)accepted;
    }

    // Game thread: the object NPC the player aims at or holds now, as the target of a typed or push-to-talk line.
    [[nodiscard]] std::optional<context::TargetContext> aimed(const core::RuntimeSnapshot& snapshot,
                                                              bool* is_private = nullptr) const {
        if (is_private) *is_private = false;
        std::scoped_lock lock{mutex_};
        if (entries_.empty()) return std::nullopt;
        const auto item = core::aimed_bound_item(snapshot, [&](const core::TalkingObjectIdentity& identity) {
            return find_entry(wire(identity)) != nullptr;
        });
        if (!item) return std::nullopt;
        const auto* entry = find_entry(wire(item->identity));
        if (!entry) return std::nullopt;
        if (is_private) *is_private = entry->is_private;
        return target(snapshot, *item, entry->name);
    }

    // Game thread: the same object NPC reference, still held or within talking-object reach (a push-to-talk line may end
    // after the player looks away). Never adopts another reference.
    [[nodiscard]] std::optional<context::TargetContext> locate(const core::RuntimeSnapshot& snapshot,
                                                               const context::ActorIdentity& identity,
                                                               bool* is_private = nullptr) const {
        if (is_private) *is_private = false;
        std::scoped_lock lock{mutex_};
        for (const auto& candidate : core::talking_object_candidates(snapshot)) {
            if (candidate.kind != core::TalkingObjectKind::item || candidate.form_id != identity.form().form_id() ||
                !candidate.identity.ref_plugin || *candidate.identity.ref_plugin != identity.form().plugin() ||
                (!candidate.held && candidate.distance > core::talking_object_address_range)) continue;
            if (const auto* entry = find_entry(wire(candidate.identity))) {
                if (is_private) *is_private = entry->is_private;
                return target(snapshot, candidate, entry->name);
            }
        }
        return std::nullopt;
    }

    // Any thread: true when the wire identity matches a known private object NPC of this session.
    [[nodiscard]] bool is_private_actor(const protocol_native::Identity& actor) const {
        if (actor.form_id.size() != 10 || !actor.form_id.starts_with("0x") || actor.origin_plugin.empty()) return false;
        std::uint32_t form{};
        const auto parsed = std::from_chars(actor.form_id.data() + 2, actor.form_id.data() + actor.form_id.size(), form, 16);
        if (parsed.ec != std::errc{} || parsed.ptr != actor.form_id.data() + actor.form_id.size() || (form >> 24) == 0xFF) return false;
        const auto local = (form >> 24) == 0xFE ? (form & 0x00000FFFu) : (form & 0x00FFFFFFu);
        const auto wire_local = core::talking_object_wire_id(local);
        const auto equal_ci = [](std::string_view a, std::string_view b) {
            return std::ranges::equal(a, b, [](unsigned char x, unsigned char y) { return std::tolower(x) == std::tolower(y); });
        };
        std::scoped_lock lock{mutex_};
        return std::ranges::any_of(entries_, [&](const Entry& entry) {
            return entry.is_private && entry.binding.ref_plugin && equal_ci(*entry.binding.ref_plugin, actor.origin_plugin) &&
                equal_ci(entry.binding.ref_id, wire_local);
        });
    }

private:
    // Owned by a submitted task: a rejected, expired, cancelled or finished task clears its in-flight flag once.
    struct Release final {
        explicit Release(std::atomic_bool& value) noexcept : busy{value} {}
        Release(const Release&) = delete;
        Release& operator=(const Release&) = delete;
        ~Release() { busy.store(false, std::memory_order_release); }
        std::atomic_bool& busy;
    };

    struct Entry final {
        protocol_native::NarratorObjectRef binding;
        std::string name;
        bool is_private{};
    };

    [[nodiscard]] static bool clean(std::string_view value, std::size_t maximum) {
        if (!json::detail::valid_utf8(value)) return false;
        std::size_t characters{};
        for (const auto ch : value) {
            const auto byte = static_cast<unsigned char>(ch);
            if (byte < 0x20 || byte == 0x7F) return false;
            if ((byte & 0xC0) != 0x80) ++characters;
        }
        return characters <= maximum;
    }

    [[nodiscard]] static protocol_native::NarratorObjectRef wire(const core::TalkingObjectIdentity& identity) {
        return {identity.ref_plugin, core::talking_object_wire_id(identity.ref_id), identity.base_plugin,
                core::talking_object_wire_id(identity.base_id)};
    }

    // Caller holds mutex_.
    [[nodiscard]] const Entry* find_entry(const protocol_native::NarratorObjectRef& binding) const {
        const auto found = std::ranges::find_if(entries_, [&](const auto& entry) { return entry.binding == binding; });
        return found == entries_.end() ? nullptr : &*found;
    }

    [[nodiscard]] static std::optional<context::TargetContext> target(const core::RuntimeSnapshot& snapshot,
                                                                      const core::TalkingObjectCandidate& item, const std::string& name) {
        try {
            return context::TargetContext{context::ActorIdentity{context::FormIdentity{item.form_id, *item.identity.ref_plugin},
                context::PlaythroughIdentity{snapshot.player().playthrough_id()}}, name, item.position, item.distance,
                snapshot.generation(), snapshot.frame()};
        } catch (const std::exception&) {
            return std::nullopt;
        }
    }

    [[nodiscard]] bool stopped(const core::CancellationToken& cancellation) const noexcept {
        return cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire);
    }

    // Network worker, the only registration in flight.
    void register_item(const protocol_native::Identity& actor, const protocol_native::NarratorObjectRef& binding,
                       const std::string& playthrough, const std::string& bio, bool is_private, const std::string& voice_id,
                       const core::CancellationToken& cancellation) {
        RequestOutcome outcome;
        try {
            outcome = client_.send_npc_add([&](const protocol_native::EventContext& event) {
                return protocol_native::encode_npc_add_register(event, playthrough, actor, binding, bio, is_private, voice_id);
            });
        } catch (const std::exception&) {
            if (!stopped(cancellation)) notify_("SYNTH could not send the new NPC; nothing changed");
            return;
        }
        if (stopped(cancellation)) return;
        const protocol_native::Status* status{};
        for (const auto& line : outcome.lines)
            if (const auto* found = std::get_if<protocol_native::Status>(&line.payload)) status = found;
        if (outcome.status == RequestStatus::complete && status) {
            if (auto entry = protocol_native::object_npc_entry(*status); entry && entry->binding == binding) {
                {
                    std::scoped_lock lock{mutex_};
                    entries_.push_back({entry->binding, entry->name, entry->is_private});
                }
                notify_(entry->name + (entry->is_private ? " is now a private NPC. Look at it or hold it to talk"
                                                         : " is now an NPC. Look at it or hold it to talk"));
                return;
            }
        }
        const auto code = status ? std::string_view{status->code} : std::string_view{};
        const auto& name = actor.display_name;
        if (code == "object_npc_exists") notify_("SYNTH that item is already an NPC");
        else if (code == "object_npc_talking_object") notify_("SYNTH that item is a talking object; it cannot also be an NPC");
        else if (code == "object_npc_limit") notify_("SYNTH this playthrough already has the most object NPCs (32)");
        else if (code == "object_npc_runtime_reference") notify_("SYNTH cannot make an NPC of an item the game created at runtime yet");
        else if (code == "object_npc_unavailable") notify_("SYNTH object NPCs: the server is not ready for this save yet; try again");
        else if (code == "object_npc_invalid") notify_("SYNTH could not make " + name + " an NPC: the item or name was refused");
        else notify_("SYNTH could not confirm the new NPC " + name + "; check the server's NPC list");
    }

    // Network worker: replaces the known object NPCs with the playthrough's listing.
    void list(const std::string& playthrough) {
        try {
            const auto outcome = client_.send_npc_add([&](const protocol_native::EventContext& event) {
                return protocol_native::encode_npc_add_list(event, playthrough);
            });
            if (outcome.status != RequestStatus::complete) return;
            std::vector<Entry> listed;
            for (const auto& line : outcome.lines)
                if (const auto* status = std::get_if<protocol_native::Status>(&line.payload))
                    if (auto entry = protocol_native::object_npc_entry(*status))
                        listed.push_back({entry->binding, entry->name, entry->is_private});
            {
                std::scoped_lock lock{mutex_};
                // A registration that finished meanwhile is already in the listing or is kept.
                for (auto& entry : entries_)
                    if (std::ranges::none_of(listed, [&](const auto& seen) { return seen.binding == entry.binding; }))
                        listed.push_back(std::move(entry));
                entries_ = std::move(listed);
            }
            listed_.store(true, std::memory_order_release);
        } catch (const std::exception&) {
        }
    }

    SynthClient& client_;
    tasks::TaskLanes& network_;
    const std::atomic_bool& terminal_;
    const core::CancellationToken session_;
    const Notify notify_;
    std::atomic_bool busy_{}, listing_{}, listed_{};
    tasks::TaskLanes::Clock::time_point next_listing_{};  // Game thread only.
    mutable std::mutex mutex_;
    std::vector<Entry> entries_;
};

}  // namespace synth::client
