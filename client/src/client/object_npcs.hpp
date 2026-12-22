#pragma once

#include "client/synth_client.hpp"
#include "context/context.hpp"
#include "core/cancellation.hpp"
#include "core/object_npc_store.hpp"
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
// turns the one item the player aims at or holds into an NPC. Lines go to it while that item is aimed at, grabbed, or carried
// in the player's inventory (when talk_while_carried is on; aimed world items always take priority over carried items).
//
// Server identity is always the original binding (ref_plugin + ref_id resolved through loaded_plugins); a dropped item's 0xFF
// reference is stored only as `moved` (guarded by custom display name against recycled 0xFF FormIDs) and supplies only the
// world location. The playthrough's object NPCs are listed once per session and refreshed live on wake hints.
//
// Threads: parse, make, pump, aimed, locate, on_dropped and request_refresh run on the game thread with copied values;
// requests run on the session's network lane, which the session joins before this object is destroyed. Creation hooks
// (rename + glow) are queued by the worker and drained on the game thread in pump().
class ObjectNpcs final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Notify = std::function<void(std::string)>;
    using CreatedHook = std::function<void(std::uint32_t ref_form_id, const std::string& name)>;

    static constexpr std::size_t max_name_characters = 64;
    static constexpr std::size_t max_bio_characters = 1000;

    struct DroppedItemCandidate final {
        std::uint32_t reference_form_id{};
        std::uint32_t base_form_id{};
        std::string display_name;
    };

    struct Dependencies final {
        SynthClient& client;
        tasks::TaskLanes& network;
        const std::atomic_bool& terminal;
        core::CancellationToken session;
        Notify notify;
        core::ObjectNpcStore* store{nullptr};
        CreatedHook on_created{};
    };

    struct Command final {
        bool malformed{true};
        std::string name, bio;
        bool is_private{};
        std::string voice_id;
    };

    explicit ObjectNpcs(Dependencies dependencies)
        : client_{dependencies.client}, network_{dependencies.network}, terminal_{dependencies.terminal},
          session_{std::move(dependencies.session)}, notify_{std::move(dependencies.notify)},
          store_{dependencies.store}, on_created_{std::move(dependencies.on_created)} {
        if (!notify_) throw std::invalid_argument{"object npcs require a notification sink"};
    }

    ObjectNpcs(const ObjectNpcs&) = delete;
    ObjectNpcs& operator=(const ObjectNpcs&) = delete;

    // Game thread: install or replace the flat creation hook (rename + glow) invoked after registration succeeds.
    void set_created_hook(CreatedHook hook) {
        std::scoped_lock lock{mutex_};
        on_created_ = std::move(hook);
    }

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
        if (!submit(*snapshot, std::move(command), *item, binding)) notify_("SYNTH network queue is full; the NPC was not made");
    }

    // The Item NPC panel (CHIM 4 screen 03) lists this many items at most, within this many game units of the player.
    static constexpr std::size_t max_menu_items = 24;
    static constexpr double menu_item_range = 1024.0;

    // Game thread: the items the Item NPC panel offers, the aimed or held item first, then single items within
    // menu_item_range, nearest first. Runtime-created items, talking objects and object NPCs are left out.
    [[nodiscard]] std::vector<core::TalkingObjectCandidate> menu_items(
        const core::RuntimeSnapshot& snapshot, const std::vector<protocol_native::NarratorObjectRef>& talking_objects) const {
        std::vector<core::TalkingObjectCandidate> out;
        const auto eligible = [&](const core::TalkingObjectCandidate& candidate) {
            if (candidate.kind != core::TalkingObjectKind::item || candidate.identity.runtime_created() ||
                candidate.display_name.empty() || !json::detail::valid_utf8(candidate.display_name) ||
                (!candidate.held && candidate.distance > menu_item_range)) return false;
            const auto binding = wire(candidate.identity);
            if (std::ranges::find(talking_objects, binding) != talking_objects.end()) return false;
            std::scoped_lock lock{mutex_};
            return std::ranges::none_of(entries_, [&](const Entry& entry) { return entry.binding == binding; }) &&
                std::ranges::none_of(out, [&](const auto& listed) { return listed.identity == candidate.identity; });
        };
        if (const auto scan = core::scan_talking_object(snapshot); scan.object && eligible(*scan.object)) out.push_back(*scan.object);
        auto nearby = core::talking_object_candidates(snapshot);
        std::ranges::stable_sort(nearby, {}, &core::TalkingObjectCandidate::distance);
        for (auto& candidate : nearby) {
            if (out.size() >= max_menu_items) break;
            if (eligible(candidate)) out.push_back(std::move(candidate));
        }
        return out;
    }

    // The Item NPC panel's Create NPC: name, bio and voice as typed, checked like `/npc make`. Line breaks in the bio
    // become spaces. Nothing when the name is empty or either text is too long or holds control characters.
    [[nodiscard]] static std::optional<Command> menu_command(std::string_view name, std::string bio, bool is_private,
                                                             std::string_view voice_id) {
        for (auto& ch : bio)
            if (ch == '\r' || ch == '\n' || ch == '\t') ch = ' ';
        constexpr std::string_view space{" \t\r\n\v\f"};
        const auto trim = [&](std::string_view value) {
            const auto begin = value.find_first_not_of(space);
            return begin == std::string_view::npos ? std::string_view{} : value.substr(begin, value.find_last_not_of(space) - begin + 1);
        };
        name = trim(name);
        const auto text = trim(bio);
        if (name.empty() || !clean(name, max_name_characters) || !clean(text, max_bio_characters) ||
            (!voice_id.empty() && !protocol_native::valid_object_npc_voice_id(voice_id)))
            return std::nullopt;
        return Command{false, std::string{name}, std::string{text}, is_private, std::string{voice_id}};
    }

    // Game thread: register the item the Item NPC panel chose (one of menu_items when the menu opened), found again by its
    // exact identity in this fresh snapshot. Returns the reason shown in the panel, or empty once the request is queued.
    [[nodiscard]] std::string make_chosen(Snapshot snapshot, Command command, const core::TalkingObjectIdentity& chosen,
                                          const std::vector<protocol_native::NarratorObjectRef>& talking_objects) {
        if (!client_.uses_object_npc_contract()) return "Item NPCs are not available in this game version.";
        if (!client_.object_npcs_ready() || terminal_.load(std::memory_order_acquire)) return "Item NPCs are not available on this server.";
        if (!snapshot || snapshot->generation() != session_.generation()) return "Try again.";
        const auto items = menu_items(*snapshot, talking_objects);
        const auto item = std::ranges::find(items, chosen, &core::TalkingObjectCandidate::identity);
        if (item == items.end()) return "That item is no longer here, or is already an NPC. Close the menu and open it again.";
        if (busy_.exchange(true, std::memory_order_acq_rel)) return "SYNTH is already making an NPC. Wait a moment.";
        if (!submit(*snapshot, std::move(command), *item, wire(item->identity))) return "SYNTH is busy. Try again in a moment.";
        return {};
    }

    // Any thread: schedule an immediate refresh from the server on the next game-thread pump (e.g. after a wake hint).
    void request_refresh() noexcept {
        refresh_requested_.store(true, std::memory_order_release);
        listed_.store(false, std::memory_order_release);
    }

    // Game thread: invoke the creation rename + glow hook for any registrations completed on the network lane.
    void drain_created() {
        std::vector<CreatedItem> pending;
        CreatedHook hook;
        {
            std::scoped_lock lock{mutex_};
            if (pending_created_.empty()) return;
            pending.swap(pending_created_);
            hook = on_created_;
        }
        if (!hook) return;
        for (const auto& item : pending) hook(item.ref_form_id, item.name);
    }

    // Game thread, once per frame: drain creation hooks and list the playthrough's object NPCs once per session
    // (retried every 15 seconds until listed, or immediately when request_refresh() fired).
    void pump(const std::string& playthrough) {
        drain_created();
        if (playthrough.empty() || !client_.object_npcs_ready() || terminal_.load(std::memory_order_acquire) ||
            listing_.load(std::memory_order_acquire))
            return;
        const bool refresh = refresh_requested_.load(std::memory_order_acquire);
        if (!refresh && (listed_.load(std::memory_order_acquire) || tasks::TaskLanes::Clock::now() < next_listing_)) return;
        refresh_requested_.store(false, std::memory_order_release);
        listing_.store(true, std::memory_order_release);
        next_listing_ = tasks::TaskLanes::Clock::now() + std::chrono::seconds{15};
        const auto accepted = network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{30}, session_,
            [this, release = std::make_shared<Release>(listing_), playthrough](const core::CancellationToken& cancellation) {
                if (!stopped(cancellation)) list(playthrough);
            });
        if (accepted != tasks::SubmitResult::accepted && refresh) {
            refresh_requested_.store(true, std::memory_order_release);
        }
    }

    [[nodiscard]] bool has_entries() const {
        std::scoped_lock lock{mutex_};
        return !entries_.empty();
    }

    // Game thread: names of registered object NPCs whose base form matches base_form_id in this load.
    [[nodiscard]] std::vector<std::string> candidate_names_for_base(std::uint32_t base_form_id,
                                                                    const std::vector<core::LoadedPlugin>& plugins) const {
        std::vector<std::string> names;
        if (base_form_id == 0) return names;
        std::scoped_lock lock{mutex_};
        for (const auto& entry : entries_) {
            const auto base_id = resolve_base_form_id(entry.binding, plugins);
            if (base_id && *base_id == base_form_id &&
                std::ranges::find(names, entry.name) == names.end())
                names.push_back(entry.name);
        }
        return names;
    }

    // Game thread: the current moved 0xFF world reference FormID for a binding, if any.
    [[nodiscard]] std::optional<std::uint32_t> moved_for(const protocol_native::NarratorObjectRef& binding) const {
        std::scoped_lock lock{mutex_};
        const auto* entry = find_entry(binding);
        return entry ? entry->moved : std::nullopt;
    }

    // Game thread: the player dropped an item of base_form_id, producing world candidates resolved from the event's
    // reference or nearby cell scan. Matches a registered object NPC by base + custom name and updates its `moved`
    // 0xFF location (or clears `moved` when dropped back onto the original reference). Never alters server identity.
    bool on_dropped(std::uint32_t base_form_id, const std::vector<core::LoadedPlugin>& plugins,
                    const std::vector<DroppedItemCandidate>& candidates,
                    const core::RuntimeSnapshot* snapshot = nullptr) {
        if (base_form_id == 0 || candidates.empty()) return false;
        std::optional<core::ObjectNpcBinding> store_binding;
        std::optional<std::uint32_t> store_moved;
        std::string store_name;
        {
            std::scoped_lock lock{mutex_};
            for (auto& entry : entries_) {
                const auto resolved_base = resolve_base_form_id(entry.binding, plugins);
                const auto original_ref = resolve_ref_form_id(entry.binding, plugins);
                if (!resolved_base || *resolved_base != base_form_id || !original_ref) continue;
                // An entry still carried in fresh inventory or still placed in fresh world items was not the one dropped.
                const bool fresh_inventory = snapshot && snapshot->player().inventory_observation() != "unavailable";
                const bool fresh_world = snapshot && snapshot->nearby_items_observation() != "cached" &&
                                         snapshot->nearby_items_observation() != "unavailable";
                if ((fresh_inventory && carried_in_inventory(*snapshot, entry)) ||
                    (fresh_world && find_world_item(*snapshot, entry, false).has_value()))
                    continue;
                const auto dropped = std::ranges::find_if(candidates, [&](const DroppedItemCandidate& candidate) {
                    return candidate.reference_form_id != 0 && candidate.base_form_id == base_form_id &&
                           candidate.display_name == entry.name;
                });
                if (dropped == candidates.end()) continue;
                if (dropped->reference_form_id == *original_ref) {
                    entry.moved.reset();
                } else if (core::valid_object_npc_moved_id(dropped->reference_form_id)) {
                    entry.moved = dropped->reference_form_id;
                } else {
                    continue;
                }
                store_binding = to_store_binding(entry.binding);
                store_moved = entry.moved;
                store_name = entry.name;
                break;
            }
        }
        if (!store_binding) return false;
        if (store_) (void)store_->set_moved(*store_binding, store_moved, store_name);
        return true;
    }

    // Game thread: the world object NPC the player actively aims at or holds now, as the target of a typed or
    // push-to-talk line. Never returns carried inventory items so human NPC targeting is never preempted.
    [[nodiscard]] std::optional<context::TargetContext> aimed(const core::RuntimeSnapshot& snapshot,
                                                              bool* is_private = nullptr) const {
        if (is_private) *is_private = false;
        std::scoped_lock lock{mutex_};
        if (entries_.empty()) return std::nullopt;

        struct WorldMatch final {
            const Entry* entry{};
            core::Vec3 position{};
            double distance{};
            bool held{};
        };
        std::optional<WorldMatch> best_world;
        for (const auto& entry : entries_) {
            const auto found = find_world_item(snapshot, entry, true);
            if (!found) continue;
            if (!best_world || (found->held && !best_world->held) ||
                (found->held == best_world->held && found->distance < best_world->distance)) {
                best_world = WorldMatch{&entry, found->position, found->distance, found->held};
            }
        }
        if (best_world) {
            auto result = target_for_entry(snapshot, *best_world->entry, best_world->position, best_world->distance);
            if (result) {
                if (is_private) *is_private = best_world->entry->is_private;
                return result;
            }
        }
        return std::nullopt;
    }

    // Game thread: a carried inventory object NPC with talk_while_carried enabled, used only as a fallback when
    // no aimed world object NPC and no human actor target is available.
    [[nodiscard]] std::optional<context::TargetContext> carried(const core::RuntimeSnapshot& snapshot,
                                                                bool* is_private = nullptr) const {
        if (is_private) *is_private = false;
        std::scoped_lock lock{mutex_};
        for (const auto& entry : entries_) {
            if (!entry.talk_while_carried || !carried_in_inventory(snapshot, entry)) continue;
            if (auto result = target_for_entry(snapshot, entry, snapshot.player().position(), 0.0)) {
                if (is_private) *is_private = entry.is_private;
                return result;
            }
        }
        return std::nullopt;
    }

    // Game thread: the same object NPC (matched by original server identity), still within world address range or
    // carried in inventory (when talk_while_carried is true). Never adopts another reference or recycled 0xFF FormID.
    [[nodiscard]] std::optional<context::TargetContext> locate(const core::RuntimeSnapshot& snapshot,
                                                               const context::ActorIdentity& identity,
                                                               bool* is_private = nullptr) const {
        if (is_private) *is_private = false;
        std::scoped_lock lock{mutex_};
        for (const auto& entry : entries_) {
            if (!entry.binding.ref_plugin || !equal_ci(*entry.binding.ref_plugin, identity.form().plugin())) continue;
            const auto server_id = resolve_ref_form_id(entry.binding, snapshot.loaded_plugins());
            if (!server_id || *server_id != identity.form().form_id()) continue;
            if (const auto world = find_world_item(snapshot, entry, false)) {
                if (world->held || world->distance <= core::talking_object_address_range) {
                    if (auto result = target_for_entry(snapshot, entry, world->position, world->distance)) {
                        if (is_private) *is_private = entry.is_private;
                        return result;
                    }
                }
            }
            if (entry.talk_while_carried && carried_in_inventory(snapshot, entry)) {
                if (auto result = target_for_entry(snapshot, entry, snapshot.player().position(), 0.0)) {
                    if (is_private) *is_private = entry.is_private;
                    return result;
                }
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
        bool talk_while_carried{true};
        // Non-persistent 0xFF world ref created when a carried item NPC is dropped; empty when still on original ref.
        std::optional<std::uint32_t> moved;
    };

    struct CreatedItem final {
        std::uint32_t ref_form_id{};
        std::string name;
    };

    struct WorldItemMatch final {
        core::Vec3 position{};
        double distance{};
        bool held{};
    };

    // Game thread, busy_ already claimed: queue the registration of item on the network lane. False when the lane refused it
    // (busy_ is then released by the dropped task).
    [[nodiscard]] bool submit(const core::RuntimeSnapshot& snapshot, Command command, const core::TalkingObjectCandidate& item,
                              const protocol_native::NarratorObjectRef& binding) {
        auto release = std::make_shared<Release>(busy_);
        char form_id[11]{};
        std::snprintf(form_id, sizeof(form_id), "0x%08X", item.form_id);
        const auto playthrough = snapshot.player().playthrough_id();
        protocol_native::Identity actor{form_id, *item.identity.ref_plugin, playthrough, command.name};
        const auto ref_form_id = item.form_id;
        return network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{30}, session_,
            [this, release = std::move(release), actor = std::move(actor), binding, playthrough,
             bio = std::move(command.bio), is_private = command.is_private, voice_id = std::move(command.voice_id),
             ref_form_id](const core::CancellationToken& cancellation) {
                if (!stopped(cancellation))
                    register_item(actor, binding, playthrough, bio, is_private, voice_id, ref_form_id, cancellation);
            }) == tasks::SubmitResult::accepted;
    }

    [[nodiscard]] static bool equal_ci(std::string_view a, std::string_view b) noexcept {
        return std::ranges::equal(a, b, [](unsigned char x, unsigned char y) {
            return std::tolower(x) == std::tolower(y);
        });
    }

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

    [[nodiscard]] static std::optional<std::uint32_t> parse_wire_id(std::string_view text) noexcept {
        if (text.size() != 10 || !text.starts_with("0x")) return std::nullopt;
        std::uint32_t value{};
        const auto [end, ec] = std::from_chars(text.data() + 2, text.data() + text.size(), value, 16);
        if (ec != std::errc{} || end != text.data() + text.size()) return std::nullopt;
        return value;
    }

    [[nodiscard]] static std::optional<std::uint32_t> plugin_local_ci(
        std::uint32_t runtime_form_id, std::string_view origin_plugin, const std::vector<core::LoadedPlugin>& plugins) noexcept {
        if (origin_plugin.empty()) return std::nullopt;
        const auto plugin = std::ranges::find_if(plugins, [&](const core::LoadedPlugin& value) {
            return equal_ci(value.name, origin_plugin);
        });
        if (plugin == plugins.end()) return std::nullopt;
        std::uint32_t local{};
        if (plugin->light) {
            if (plugin->partial_index > 0x0FFFU || (runtime_form_id >> 12) != (0xFE000U | plugin->partial_index))
                return std::nullopt;
            local = runtime_form_id & 0x0FFFU;
        } else {
            if (plugin->compile_index >= 0xFEU || (runtime_form_id >> 24) != plugin->compile_index) return std::nullopt;
            local = runtime_form_id & 0x00FFFFFFU;
        }
        return local == 0 ? std::nullopt : std::optional{local};
    }

    [[nodiscard]] static std::optional<std::uint32_t> resolve_plugin_form_id(
        std::string_view plugin_name, std::uint32_t local_id, const std::vector<core::LoadedPlugin>& plugins) noexcept {
        if (plugin_name.empty() || local_id == 0) return std::nullopt;
        const auto plugin = std::ranges::find_if(plugins, [&](const core::LoadedPlugin& value) {
            return equal_ci(value.name, plugin_name);
        });
        if (plugin == plugins.end()) return std::nullopt;
        if (plugin->light) {
            if (plugin->partial_index > 0x0FFFU || local_id > 0x0FFFU) return std::nullopt;
            return ((0xFE000U | static_cast<std::uint32_t>(plugin->partial_index)) << 12) | local_id;
        }
        if (plugin->compile_index >= 0xFEU || local_id > 0x00FFFFFFU) return std::nullopt;
        return (static_cast<std::uint32_t>(plugin->compile_index) << 24) | local_id;
    }

    [[nodiscard]] static std::optional<std::uint32_t> resolve_ref_form_id(
        const protocol_native::NarratorObjectRef& binding, const std::vector<core::LoadedPlugin>& plugins) noexcept {
        if (!binding.ref_plugin) return std::nullopt;
        const auto local = parse_wire_id(binding.ref_id);
        return local ? resolve_plugin_form_id(*binding.ref_plugin, *local, plugins) : std::nullopt;
    }

    [[nodiscard]] static std::optional<std::uint32_t> resolve_base_form_id(
        const protocol_native::NarratorObjectRef& binding, const std::vector<core::LoadedPlugin>& plugins) noexcept {
        const auto local = parse_wire_id(binding.base_id);
        return local ? resolve_plugin_form_id(binding.base_plugin, *local, plugins) : std::nullopt;
    }

    [[nodiscard]] static std::optional<core::ObjectNpcBinding> to_store_binding(
        const protocol_native::NarratorObjectRef& binding) {
        if (!binding.ref_plugin) return std::nullopt;
        const auto ref_local = parse_wire_id(binding.ref_id);
        const auto base_local = parse_wire_id(binding.base_id);
        if (!ref_local || !base_local) return std::nullopt;
        core::ObjectNpcBinding value{*binding.ref_plugin, *ref_local, binding.base_plugin, *base_local};
        return core::valid_object_npc_binding(value) ? std::optional{std::move(value)} : std::nullopt;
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

    // Matches the entry's current world placement in snapshot.nearby_items():
    // - when `moved` is set: exact 0xFF runtime ref, count == 1, matching base, AND display_name == entry.name
    //   (preventing a recycled 0xFF FormID from adopting another object);
    // - otherwise: exact original plugin binding, count == 1.
    [[nodiscard]] static std::optional<WorldItemMatch> find_world_item(const core::RuntimeSnapshot& snapshot,
                                                                       const Entry& entry, bool require_aim_or_hold) {
        const auto& plugins = snapshot.loaded_plugins();
        const auto base_local = parse_wire_id(entry.binding.base_id);
        const auto ref_local = parse_wire_id(entry.binding.ref_id);
        if (!base_local || !ref_local || !entry.binding.ref_plugin) return std::nullopt;

        std::optional<WorldItemMatch> best;
        for (const auto& item : snapshot.nearby_items()) {
            if (item.count != 1 || !item.valid()) continue;
            if (require_aim_or_hold && !item.held && !(item.looking_at && item.distance <= core::talking_object_look_range))
                continue;
            if (!equal_ci(item.base_origin_plugin, entry.binding.base_plugin)) continue;
            const auto item_base = plugin_local_ci(item.base_form_id, item.base_origin_plugin, plugins);
            if (!item_base || *item_base != *base_local) continue;

            bool matched = false;
            if (entry.moved) {
                matched = !item.reference_origin_plugin.has_value() && item.reference_id == *entry.moved &&
                          !entry.name.empty() && item.display_name == entry.name;
            } else {
                if (item.reference_origin_plugin && equal_ci(*item.reference_origin_plugin, *entry.binding.ref_plugin)) {
                    const auto item_ref = plugin_local_ci(item.reference_id, *item.reference_origin_plugin, plugins);
                    matched = item_ref && *item_ref == *ref_local;
                }
            }
            if (!matched) continue;
            if (!best || (item.held && !best->held) || (item.held == best->held && item.distance < best->distance))
                best = WorldItemMatch{item.position, item.distance, item.held};
        }
        return best;
    }

    // True when player inventory holds exactly one count-1 item matching the bound base and custom display name.
    [[nodiscard]] static bool carried_in_inventory(const core::RuntimeSnapshot& snapshot, const Entry& entry) {
        const auto base_local = parse_wire_id(entry.binding.base_id);
        if (!base_local || entry.name.empty()) return false;
        const auto& plugins = snapshot.loaded_plugins();
        std::size_t matches{};
        bool single{};
        for (const auto& item : snapshot.player().inventory()) {
            if (!item.valid()) continue;
            if (!equal_ci(item.origin_plugin, entry.binding.base_plugin)) continue;
            const auto local = plugin_local_ci(item.form_id, item.origin_plugin, plugins);
            if (!local || *local != *base_local) continue;
            if (item.display_name != entry.name) continue;
            ++matches;
            single = (item.count == 1);
            if (matches > 1) return false;
        }
        return matches == 1 && single;
    }

    // Always identifies the NPC by its original binding's resolved runtime FormID (never a moved 0xFF FormID),
    // while carrying the item's current world position/distance (or player position at distance 0 while carried).
    [[nodiscard]] static std::optional<context::TargetContext> target_for_entry(
        const core::RuntimeSnapshot& snapshot, const Entry& entry, core::Vec3 position, double distance) {
        if (!entry.binding.ref_plugin) return std::nullopt;
        const auto server_form_id = resolve_ref_form_id(entry.binding, snapshot.loaded_plugins());
        if (!server_form_id) return std::nullopt;
        try {
            return context::TargetContext{
                context::ActorIdentity{context::FormIdentity{*server_form_id, *entry.binding.ref_plugin},
                                       context::PlaythroughIdentity{snapshot.player().playthrough_id()}},
                entry.name, position, distance, snapshot.generation(), snapshot.frame()};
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
                       std::uint32_t ref_form_id, const core::CancellationToken& cancellation) {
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
                    const auto existing = std::ranges::find_if(entries_, [&](const Entry& value) {
                        return value.binding == entry->binding;
                    });
                    if (existing != entries_.end()) {
                        existing->name = entry->name;
                        existing->is_private = entry->is_private;
                        existing->talk_while_carried = entry->talk_while_carried;
                    } else {
                        entries_.push_back({entry->binding, entry->name, entry->is_private, entry->talk_while_carried, std::nullopt});
                    }
                    if (ref_form_id != 0) pending_created_.push_back({ref_form_id, entry->name});
                }
                if (store_) {
                    if (const auto sb = to_store_binding(entry->binding))
                        (void)store_->upsert(core::ObjectNpcRecord{*sb, std::nullopt, entry->name});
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

    // Network worker: replaces the known object NPCs with the playthrough's listing while preserving moved 0xFF refs.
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
                        listed.push_back({entry->binding, entry->name, entry->is_private, entry->talk_while_carried, std::nullopt});
            {
                std::scoped_lock lock{mutex_};
                for (auto& item : listed) {
                    if (const auto* prev = find_entry(item.binding); prev && prev->moved) {
                        item.moved = prev->moved;
                    } else if (store_) {
                        if (const auto sb = to_store_binding(item.binding)) item.moved = store_->moved_for(*sb);
                    }
                }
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
    core::ObjectNpcStore* store_{};
    std::atomic_bool busy_{}, listing_{}, listed_{}, refresh_requested_{};
    tasks::TaskLanes::Clock::time_point next_listing_{};  // Game thread only.
    mutable std::mutex mutex_;
    CreatedHook on_created_;
    std::vector<CreatedItem> pending_created_;
    std::vector<Entry> entries_;
};

}  // namespace synth::client
