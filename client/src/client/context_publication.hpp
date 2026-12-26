#pragma once

#include "client/actor_event_delivery.hpp"
#include "client/actor_state_combat.hpp"
#include "client/dialogue_observation_delivery.hpp"
#include "client/dialogue_requests.hpp"
#include "client/player_dialogue.hpp"
#include "client/quest_event_delivery.hpp"
#include "client/reading_event_delivery.hpp"
#include "client/world_event_delivery.hpp"
#include "client/save_checkpoint.hpp"
#include "client/social_task_delivery.hpp"
#include "client/synth_client.hpp"
#include "trade/confirmed_trade.hpp"
#include "client/order_action.hpp"
#include "client/npc_action.hpp"
#include "client/npc_schedule.hpp"
#include "client/wait_action.hpp"
#include "core/config.hpp"
#include "context/context.hpp"
#include "core/save_context.hpp"
#include "core/snapshot.hpp"
#include "core/vr_native_context.hpp"
#include "targeting/targeting.hpp"
#include "core/task_lanes.hpp"
#include "voice/voice_sample_worker.hpp"

#include <algorithm>
#include <atomic>
#include <chrono>
#include <concepts>
#include <cstdint>
#include <cstdio>
#include <exception>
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

// Owns one session's registration and context publication: capability construction, server
// initialization, full/delta context encoding and publication, the acknowledged world/quest frame,
// the SaveCheckpoint (exact save binding, write epoch, history frontier and wait notice),
// the acknowledged inventory frame, the world observation retry gate and the dynamic profile refresh
// that publishes its own context first. SaveContextStore stays
// the persisted-binding authority; this object only borrows it with the binding it was created for.
//
// Every publication runs on a network worker. Observation, profile refresh and session request tasks
// hold client_.begin_context_turn() across publish(); the manual publish_context() task does not, so only
// SynthClient's own request lock spans its HTTP exchange. world_context_mutex_ guards only copied
// observation values and is never held over HTTP or game work. Acknowledgement follows a complete, uncancelled, current-generation response:
// the world/quest frame never moves behind a newer frame of the same generation, the save ACK is
// tied to the binding epoch, and the history and inventory frontiers only rise.
//
// The session keeps cross-feature admission (context_observation_ready), producer scheduling,
// target selection policy, quest/player/actor delivery and the social/turn state. It reaches that
// state only through three synchronous hooks: select_target on the submitting thread over the
// copied snapshot (the host coordinator for initialization, where the result is unused, or the
// publish_context() and refresh_dynamic_profiles() callers), and hydrate_social plus
// invalidate_response on the publishing worker.
//
// Lifetimes: the borrowed configuration, client, network lane, response accounting, voice samples,
// quest delivery, flags and save store outlive this object; it is declared after all of them. The
// hooks capture the session. Network tasks queued here capture this object and copied snapshots
// only; the session joins the network lane in its destructor body before any member is destroyed,
// and a rejected, expired or discarded task is destroyed unrun with its counter guard released once.
// The invalidate_response closure placed in each ContextBinding captures this object; bindings live
// only inside network tasks and their line callbacks, which that same join retires.
class ContextPublication final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Notify = std::function<void(std::string)>;
    // Submitting-thread target over the copied snapshot; the worker never retargets.
    using SelectTarget = std::function<std::optional<protocol_native::Identity>(const core::RuntimeSnapshot&)>;
    // Runs on the publishing worker after a fresh, current, complete publication.
    using HydrateSocial = std::function<void(const RequestOutcome&, const core::RuntimeSnapshot&)>;
    // Owner-scoped rollback for a streaming response admitted under this publication.
    using InvalidateResponse = std::function<void(core::CancellationToken)>;
    // Public (non-private) Item NPC witnesses present within hearing radius; private Item NPCs must never be returned.
    using PublicObjectNpcs = std::function<std::vector<protocol_native::Identity>(const core::RuntimeSnapshot&, double)>;
    // Present Item NPC target check (world, moved 0xFF, or carried): prevents non-actor targets from throwing in actor-only targeting.
    using ObjectTargetPresent = std::function<bool(const core::RuntimeSnapshot&, const protocol_native::Identity&)>;
    // Flat-only nearby load doors for go_through (up to 12 ways out).
    using WaysOutProvider = std::function<std::vector<protocol_native::WayOut>(const core::RuntimeSnapshot&, const std::optional<protocol_native::Identity>&)>;
    // The player's settlements (context.settlements.v1), copied on the game thread; flat and VR.
    using SettlementsProvider = std::function<std::optional<protocol_native::Settlements>(const core::RuntimeSnapshot&)>;
    // Live merchant vendor-chest stock & caps (context.merchant_stock.v1), copied on the game thread; flat and VR.
    using MerchantStockProvider = std::function<std::optional<protocol_native::MerchantStock>(
        const core::RuntimeSnapshot&, const std::optional<protocol_native::Identity>&,
        const std::vector<protocol_native::Identity>&)>;
    // Detailed player Power Armor telemetry (context.power_armor_detail.v1), copied on the game thread; flat and VR.
    using PowerArmorDetailProvider = std::function<std::optional<protocol_native::PowerArmorDetail>(
        const core::RuntimeSnapshot&)>;
    // Real Fallout 4 Pip-Boy career Misc Stats (context.player_stats.v1), copied on the game thread; flat only.
    using PlayerStatsProvider = std::function<std::optional<protocol_native::PlayerStats>(
        const core::RuntimeSnapshot&)>;

    struct Dependencies final {
        const config::Config& configuration;
        SynthClient& client;
        tasks::TaskLanes& network;
        DialogueRequests& requests;
        voice::SampleWorker& voice_samples;
        QuestEventDelivery& quest_events;
        bool quest_events_enabled;
        const std::atomic_bool& terminal;
        const std::atomic_bool& runtime_paused;
        core::CancellationToken session;
        core::SaveContextStore* save_context;
        core::SaveContextStore::Binding save_binding;
        SelectTarget select_target;
        HydrateSocial hydrate_social;
        InvalidateResponse invalidate_response;
        Notify notify;
    };

    explicit ContextPublication(Dependencies dependencies)
        : configuration_{dependencies.configuration},
          client_{dependencies.client},
          network_{dependencies.network},
          requests_{dependencies.requests},
          voice_samples_{dependencies.voice_samples},
          quest_events_{dependencies.quest_events},
          quest_events_enabled_{dependencies.quest_events_enabled},
          terminal_{dependencies.terminal},
          runtime_paused_{dependencies.runtime_paused},
          session_{std::move(dependencies.session)},
          checkpoint_{dependencies.save_context, std::move(dependencies.save_binding), session_, terminal_},
          select_target_{std::move(dependencies.select_target)},
          hydrate_social_{std::move(dependencies.hydrate_social)},
          invalidate_response_{std::move(dependencies.invalidate_response)},
          notify_{std::move(dependencies.notify)} {
        if (!select_target_ || !hydrate_social_ || !invalidate_response_ || !notify_)
            throw std::invalid_argument{"context publication requires target, social, rollback and notification sinks"};
    }

    ContextPublication(const ContextPublication&) = delete;
    ContextPublication& operator=(const ContextPublication&) = delete;

    // Any thread: install or replace the public Item NPC witness provider (never includes private objects).
    void set_public_object_npcs(PublicObjectNpcs provider) {
        std::scoped_lock lock{public_object_npcs_mutex_};
        public_object_npcs_ = std::move(provider);
    }

    // Any thread: install or replace the present Item NPC target predicate (world, moved 0xFF, or carried).
    void set_object_target_present(ObjectTargetPresent predicate) {
        std::scoped_lock lock{public_object_npcs_mutex_};
        object_target_present_ = std::move(predicate);
    }

    // Any thread: install or replace the flat-only nearby load-door provider for context ways_out.
    void set_ways_out_provider(WaysOutProvider provider) {
        std::scoped_lock lock{public_object_npcs_mutex_};
        ways_out_provider_ = std::move(provider);
    }

    // Any thread: install or replace the settlements provider for context settlements.
    void set_settlements_provider(SettlementsProvider provider) {
        std::scoped_lock lock{public_object_npcs_mutex_};
        settlements_provider_ = std::move(provider);
    }

    // Any thread: install or replace the merchant stock provider for context merchant_stock.
    void set_merchant_stock_provider(MerchantStockProvider provider) {
        std::scoped_lock lock{public_object_npcs_mutex_};
        merchant_stock_provider_ = std::move(provider);
    }

    // Any thread: install or replace the Power Armor detail provider for context power_armor_detail.
    void set_power_armor_detail_provider(PowerArmorDetailProvider provider) {
        std::scoped_lock lock{public_object_npcs_mutex_};
        power_armor_detail_provider_ = std::move(provider);
    }

    // Any thread: install or replace the player career stats provider for context player_stats.
    void set_player_stats_provider(PlayerStatsProvider provider) {
        std::scoped_lock lock{public_object_npcs_mutex_};
        player_stats_provider_ = std::move(provider);
    }

    [[nodiscard]] static std::vector<std::string> capabilities(core::RuntimeVariant variant, bool rest_events_available,
                                                             bool quest_events_available, bool actor_events_available,
                                                             bool companion_comments = false,
                                                             bool observed_dialogue_available = false,
                                                             bool orders_available = false,
                                                             bool trade_confirmation_available = false,
                                                             bool reading_events_available = false,
                                                             bool location_catalog_available = false,
                                                             bool notify_wake = false,
                                                             bool game_rpc = false,
                                                             bool message_queue = false,
                                                             bool runtime_actors = false,
                                                             bool player_confirm_available = false,
                                                             bool world_events_available = false,
                                                             bool readable_notes = false,
                                                             bool plugin_actions = false,
                                                             bool paired_menu_routes = false,
                                                             bool filler_ready = false,
                                                             bool speech_gestures = false,
                                                             bool use_pipvision = false,
                                                             bool name_targeting = false,
                                                             bool background_places = false,
                                                             std::size_t capabilities_max = 128,
                                                             bool drunk_stumbles = false,
                                                             bool vr_equipment = false, bool vr_exchange = false, bool vr_wait = false,
                                                             bool vr_npc_actions = false,
                                                             bool vr_reading_text = false, bool vr_save_rollback = false,
                                                             bool vr_combat_awareness = false,
                                                             bool background_npcs = false,
                                                             bool npc_views = false,
                                                             bool vr_detail_events = false,
                                                             bool vr_frik = false,
                                                             bool vr_bring_npc = false,
                                                             bool vr_drunk_stumble = false,
                                                             bool vr_quest_reactions = false,
                                                             bool vr_hypnosis = false,
                                                             bool vr_pickup_events = false,
                                                             bool vr_discovery_events = false,
                                                             bool vr_object_npcs = false,
                                                             bool settlements = false) {
        bool vr_equipment_offered = false;
        std::vector<std::string> result{
            "dialogue.text", "dialogue.audio", "dialogue.turn_ownership", "dialogue.turn_cancel", "dialogue.rechat.ownership", "dialogue.rechat.scene", "dialogue.listener_identity", "dialogue.ambient_npc", "dialogue.native_turn", "control.menu", "control.player_mood", "dialogue.everyone",
            "dialogue.delivery_receipts", "dialogue.conversation",
            "runtime.retirement", "context.saved_anchor", "media.binary", "context.actor_identity",
            "media.image.upload", "visual_context.capture", "visual_context.describe",
            "visual_context.portrait",
            "profiles.dynamic.refresh", "diary.manual.npc", "diary.manual.narrator", "diary.manual.player", "diary.batch.status",
            "context.actor_state", "context.actor_stats", "context.actor_condition", "context.actor_factions", "context.combat_targets", "context.world",
            "context.loaded_plugins", "context.quests",
            "context.nearby_items", "context.points_of_interest", "agents.manage",
            "action.inspect_actor", "action.inspect_surroundings",
            "action.check_inventory", "action.read_quests", "action.end_conversation",
            "action.sheathe_weapon", "narrator.private.v1", "narrator.triggers.v1", "narrator.roster.v1", "narrator.offers.v1",
            // narrator.conversation.v1 also carries `/narrator chorus` (group turns); the full manifest has no room for its own entry.
            "narrator.conversation.v1",
            // Asks the server to advertise capabilities_max. Listed early so the optional tail below makes room for it; the
            // final clamp drops it before any other entry.
            "protocol.capabilities_max.v1"};
        append_wait_capabilities(result, variant);
        append_order_capabilities(result, variant, orders_available);
        append_npc_action_capabilities(result, variant);
        if (variant==core::RuntimeVariant::flat) result.push_back("action.attack");
        // The VR world snapshot carries the same decoded current location and bounded parent chain.
        if (variant == core::RuntimeVariant::vr) {
            result.push_back("context.location_identity");
            result.push_back("context.location_ancestry");
        }
        // Named chat modes are chosen from the flat Control menu; VR has no picker and keeps model slots.
        if (variant == core::RuntimeVariant::flat) result.push_back("control.chat_modes");
        if (variant == core::RuntimeVariant::flat && quest_events_available) result.push_back("context.quest_events");
        if (actor_events_available) result.push_back("context.actor_events");
        if (variant == core::RuntimeVariant::flat) {
            if (paired_menu_routes) {
                result.push_back("menu.profile_scene.v1");
                result.push_back("menu.portrait.v1");
                result.push_back("menu.profile_edit.v1");
                result.push_back("menu.profile_bgl.v1");
            }
            result.push_back("social.tasks.v1");
            result.push_back("context.location_identity");
            result.push_back("context.location_ancestry");
            result.push_back("context.combat_contacts");
            result.push_back("context.enemy_awareness");
            result.push_back("action.equip_item");
            result.push_back("action.unequip_item");
            result.push_back("action.inventory_observation");
            result.push_back("action.consume");
            result.push_back("action.consume_inventory");
            result.push_back("action.give_item_to");
            result.push_back("action.transfer_inventory");
            result.push_back("action.give_caps_to");
            result.push_back("action.caps_inventory");
            result.push_back("action.take_caps_from_player");
            result.push_back("action.player_caps_inventory");
            result.push_back("action.take_item_from_player");
            result.push_back("action.player_item_inventory");
            result.push_back("action.open_inventory");
            result.push_back("action.gift_menu_inventory");
            // Confirmed NPC sales need a confirmation presenter; without one the capability is never offered.
            if (trade_confirmation_available) {
                result.push_back("action.barter");
                result.push_back("action.trade_confirmation");
            }
            // The narrator's cheat actions run only after the player's Yes in a box, so they need a presenter too, and the
            // turn ownership listed above. VR lists them after its exchange block below.
            if (player_confirm_available) {
                result.push_back("action.player_confirm");
                result.push_back("action.director_command");
                result.push_back("action.spawn_caps");
                result.push_back("action.spawn_item");
                result.push_back("action.teleport_actor");
                result.push_back("action.kill_target");
                // The private narrator may offer spawn item, caps and fast travel after its reply (narrator.actions.v1).
                result.push_back("narrator.actions.v1");
            }
            result.push_back("context.inventory_512");
            result.push_back("context.player_events");
            result.push_back("dialogue.player_reactions");
            // The flat client offers several speakers for an event comment; VR never lists it.
            result.push_back("dialogue.event_comments");
            // Party join/leave remarks: listed so a server grants party_reactions only to a client that can decode it.
            result.push_back("dialogue.party_reactions");
            // Advertised only for the INI opt-in, so opt-out sessions keep the previous wire contract.
            if (companion_comments) result.push_back("dialogue.companion_combat_comments");
            // Only an audited flat sampler offers first-observed vanilla dialogue; VR never does.
            if (observed_dialogue_available) {
                result.push_back("context.observed_dialogue");
                result.push_back("context.dialogue_topic");
            }
            // Full reading capture is flat only. VR offers a restricted subset below.
            if (reading_events_available) result.push_back("context.reading_events");
            // Full world observation is flat only.
            if (world_events_available) result.push_back("context.world_events");
            // Only a flat adapter that can read the BGSLocation set offers the catalog export; VR never does yet.
            if (location_catalog_available) result.push_back("world.location_catalog");
            result.push_back("context.quest_tracking");
            // The flat F4SE adapter reports each finished save (kPostSaveGame); the server records it per playthrough.
            result.push_back("session.save_created");
            // After a load the flat client asks Keep or Delete about history recorded after that save, in the game's message box.
            // VR does not list it until the box's VR address is verified in a headset.
            result.push_back("session.save_rollback");
            // Daily routines: the flat game applies the server's list on its own clock (client/npc_schedule.hpp).
            result.push_back("npc.schedules");
            result.push_back("dialogue.quest_reactions");
            // Only the exact owned flat BookMenu capture can report a note the player opened.
            if (readable_notes) result.push_back("note.read.v1");
            if (readable_notes) result.push_back("note.share.v1");
        }
        // Server.WakeChannel (on by default): a server without the channel simply does not acknowledge it.
        if (notify_wake) result.push_back("notify.wake");
        // Game RPC rides the wake-up channel, so it is listed only together with it and only while Server.GameRpc is on.
        if (notify_wake && game_rpc) result.push_back("rpc.game");
        // Server.MessageQueue: the server may name a queued message id for speech and the client fetches it by that id.
        if (message_queue) result.push_back("message.queue");
        // The same setting puts dialogue turn replies through the queue: lost lines are read again and acknowledged (message.outbox).
        if (message_queue) result.push_back("message.outbox");
        // 0xFF actors named by a co-saved SYNTH id (flat and VR); granted only together with dialogue.turn_ownership.
        if (runtime_actors) result.push_back("identity.runtime_actors");
        // Actions other plugins registered through the public mod API (flat and VR); their declarations ride in the init.
        if (plugin_actions) result.push_back("action.plugin");
        // Spectator policy sync (flat and VR): the server binds it only once the policy has left revision 0 (SpectatorSync).
        result.push_back("dialogue.spectator.v1");
        if (variant == core::RuntimeVariant::vr) {
            result.push_back("runtime.hmd_pose");
            result.push_back("runtime.controller_pose");
            if (vr_equipment && result.size() + 3 <= capabilities_max) {
                vr_equipment_offered = true;
                result.push_back("action.inventory_observation");
                result.push_back("action.equip_item");
                result.push_back("action.unequip_item");
            }
        } else if (rest_events_available) {
            result.push_back("diary.automatic.sleep");
            result.push_back("diary.automatic.wait");
        }
        // Keep existing capabilities when the v2 manifest is full. The server then voices Auto Chat synchronously.
        if (message_queue && result.size() < capabilities_max) result.push_back("dialogue.autochat_ordered.v1");
        if (filler_ready && result.size() < capabilities_max) result.push_back("dialogue.filler.v1");
        // Keep the unfiltered directory when the manifest is full.
        if (variant == core::RuntimeVariant::flat && paired_menu_routes && result.size() < capabilities_max)
            result.push_back("menu.known_profiles.v2");
        // Smart Wait tells a wait only the exact flat rest observation can see.
        if (variant == core::RuntimeVariant::flat && rest_events_available && result.size() < capabilities_max)
            result.push_back("narrator.smart_wait.v1");
        // In-game Hypnosis asks the player in the confirmation box first, so it needs that presenter; VR never lists it.
        if (variant == core::RuntimeVariant::flat && player_confirm_available && result.size() < capabilities_max)
            result.push_back("npc.hypnosis.v1");
        // Object NPCs (npc.object.v1): flat always offers them; VR offers them only when VR rename/drop/cancel hooks are active.
        if ((variant == core::RuntimeVariant::flat || (variant == core::RuntimeVariant::vr && vr_object_npcs)) &&
            result.size() < capabilities_max)
            result.push_back("npc.object.v1");
        // A follower's remark on two overheard lines; the server grants it only while its chance is above 0. Listed last
        // so a full manifest drops it instead of an existing capability.
        if (variant == core::RuntimeVariant::flat && observed_dialogue_available && result.size() < capabilities_max)
            result.push_back("dialogue.overheard_reactions");
        // Gesture idles on a reply's first line ([Speech] Gestures); the server grants them only while DIALOGUE_GESTURES is
        // on. VR never lists them.
        if (variant == core::RuntimeVariant::flat && speech_gestures && result.size() < capabilities_max)
            result.push_back("speech.gesture.v1");
        // Voice name addressing ([Dialogue] NameAddressing); the server grants it only while SPEECH_NAME_TARGETING is on.
        // VR never lists it.
        if (variant == core::RuntimeVariant::flat && name_targeting && result.size() < capabilities_max)
            result.push_back("speech.name_targeting.v1");
        // Follow a named nearby actor, a fifth companion order ([Actions] CompanionOrders and the order adapter). Listed
        // last so a full manifest drops it instead of an existing capability.
        if (orders_available && result.size() < capabilities_max)
            result.push_back("action.follow");
        // Use PipVision ([Actions] UsePipVision): an NPC may choose one PipVision look on a direct player line. VR never
        // lists it (no proven headset capture for this path). Listed last so a full manifest drops it.
        if (variant == core::RuntimeVariant::flat && use_pipvision && result.size() < capabilities_max)
            result.push_back("action.use_pipvision");
        // The narrator's confirmed Bring here (narrator.actions.v1): the NPC editor's flat move behind the player's Yes. VR
        // never lists it. Listed last so a full manifest (128 entries) drops it; it fits once the server took 256.
        if (variant == core::RuntimeVariant::flat && player_confirm_available && result.size() < capabilities_max)
            result.push_back("action.bring_npc");
        // A dead NPC seen alive again (context.actor_events kind resurrected); the server grants it with actor_resurrections.
        if (actor_events_available && result.size() < capabilities_max)
            result.push_back("context.actor_events.resurrected.v1");
        if (variant == core::RuntimeVariant::vr && actor_events_available && result.size() < capabilities_max)
            result.push_back("context.actor_events.observed_death.v1");
        // Small deeds in world events (lock picked, terminal hacked, items crafted, location cleared): sent only after the
        // server's detail_events grant, since an older server refuses the whole list over one unknown kind. VR never lists it.
        if (variant == core::RuntimeVariant::flat && world_events_available && result.size() < capabilities_max)
            result.push_back("context.world_events.detail.v1");
        // Equipped-only gear of up to four nearby NPCs on a dialogue capture; the server grants it only while its prompt
        // subsection is on. VR never lists it. Listed last so a full manifest drops it.
        if (variant == core::RuntimeVariant::flat && result.size() < capabilities_max)
            result.push_back("context.nearby_equipment.v1");
        // Settlement work and gathering in world events (settlement_built, items_harvested): sent only after the server's
        // detail_events_v2 grant. Listed after nearby equipment, so only a server that took 256 capabilities sees it; VR never
        // lists it.
        if (variant == core::RuntimeVariant::flat && world_events_available && result.size() < capabilities_max)
            result.push_back("context.world_events.detail.v2");
        // Take Held Item: the NPC takes the item the player holds with the grab key, through the flat pickup adapter. The
        // server action is off by default. Listed after the 256-only entries, so a 128 manifest drops it; VR never lists it.
        if (variant == core::RuntimeVariant::flat && result.size() < capabilities_max)
            result.push_back("action.take_held_item");
        // The player getting addicted in world events (player_addicted): sent only after the server's detail_events_v3
        // grant. Same guarded tail, so only a server that took 256 capabilities sees it; VR never lists it.
        if (variant == core::RuntimeVariant::flat && world_events_available && result.size() < capabilities_max)
            result.push_back("context.world_events.detail.v3");
        // A switch, button or lever the player used (object_activated): sent only after the server's activation_events grant.
        // Listed after detail.v3, so only a server that took 256 capabilities sees it; VR never lists it.
        if (variant == core::RuntimeVariant::flat && world_events_available && result.size() < capabilities_max)
            result.push_back("context.world_events.activation.v1");
        // A perk the player took (player_perk_gained): sent only after the server's perk_events grant. Listed after
        // activation.v1, so only a server that took 256 capabilities sees it; VR never lists it.
        if (variant == core::RuntimeVariant::flat && world_events_available && result.size() < capabilities_max)
            result.push_back("context.world_events.perk.v1");
        // A combat order decided before the reply (COMBAT_DECIDE_FIRST) starts while the reply streams: only after the
        // server's action_before_reply grant. Flat and VR. Listed only once the server took 256 capabilities.
        if (capabilities_max >= 256 && result.size() < capabilities_max)
            result.push_back("action.before_reply.v1");
        // A survival illness the player came down with (player_illness): sent only after the server's illness_events grant.
        // Listed after action.before_reply.v1, so only a server that took 256 capabilities sees it; VR never lists it.
        if (variant == core::RuntimeVariant::flat && world_events_available && result.size() < capabilities_max)
            result.push_back("context.world_events.illness.v1");
        // A perk magazine the player read for the first time (player_magazine_read): sent only after the server's
        // magazine_events grant. Listed after illness.v1, so only a server that took 256 capabilities sees it; VR never lists it.
        if (variant == core::RuntimeVariant::flat && world_events_available && result.size() < capabilities_max)
            result.push_back("context.world_events.magazine.v1");
        // Background place looks ([PipVision] BackgroundPlaces): the server grants place_vision only while
        // VISION_BACKGROUND_PLACES is on. Only for a server that took 256 capabilities, after magazine.v1; VR never lists it.
        if (variant == core::RuntimeVariant::flat && background_places && capabilities_max >= 256 &&
            result.size() < capabilities_max)
            result.push_back("vision.place_background.v1");
        // A Charisma speech challenge the player passed or failed (player_speech_challenge): sent only after the server's
        // speech_events grant. Only for a server that took 256 capabilities, after place_background.v1; VR never lists it.
        if (variant == core::RuntimeVariant::flat && world_events_available && capabilities_max >= 256 &&
            result.size() < capabilities_max)
            result.push_back("context.world_events.speech.v1");
        if (variant == core::RuntimeVariant::flat && drunk_stumbles && result.size() < capabilities_max)
            result.push_back("npc.drunk_stumble.v1");
        // A full first handshake preserves existing features. The expanded handshake can then offer manual groups.
        if (variant == core::RuntimeVariant::flat && result.size() < capabilities_max)
            result.push_back("dialogue.manual_group.v1");
        // Older servers reject extra text fields. Ask for an explicit grant when retargets are possible.
        if (variant == core::RuntimeVariant::flat && name_targeting && result.size() < capabilities_max)
            result.push_back("speech.text_origin.v1");
        if (variant == core::RuntimeVariant::flat && result.size() < capabilities_max)
            result.push_back("action.worn_gear.v1");
        // Interact Recipe: a described wheel action may restore the NPC's Health or crippled limbs. The server action is off
        // by default. VR has no described wheel action, so it never lists it.
        if (variant == core::RuntimeVariant::flat && result.size() < capabilities_max)
            result.push_back("action.interact_recipe");
        // Older servers reject the desktop token on VR. Keep this optional after all single-item grants.
        if (vr_equipment_offered && result.size() < capabilities_max)
            result.push_back("action.vr_worn_gear.v1");
        if (variant == core::RuntimeVariant::vr && reading_events_available && result.size() < capabilities_max)
            result.push_back("context.vr_observations.v1");
        if (variant == core::RuntimeVariant::vr && world_events_available && result.size() + 3 <= capabilities_max) {
            result.push_back("context.world_events");
            result.push_back("context.world_events.vr.v1");
            result.push_back("context.world_events.activation.v1");
        }
        // One atomic offer. Legacy servers can ignore it without rejecting the equipment manifest.
        if (vr_equipment_offered && vr_exchange && result.size() + 7 <= capabilities_max) {
            result.insert(result.end(), {"action.vr_exchange.v1", "action.consume", "action.give_item_to",
                "action.give_caps_to", "action.take_caps_from_player", "action.take_item_from_player", "action.open_inventory"});
        }
        // The narrator's cheat actions ask through the one VR approval flow (fallout/vr/VrApproval.h). Bring here needs the
        // flat NPC move, so VR does not list action.bring_npc.
        if (variant == core::RuntimeVariant::vr && player_confirm_available && result.size() + 7 <= capabilities_max) {
            result.insert(result.end(), {"action.player_confirm", "action.director_command", "action.spawn_caps",
                "action.spawn_item", "action.teleport_actor", "action.kill_target", "narrator.actions.v1"});
        }
        // A confirmed sale is approved once in the same flow; its paired steps are the VR exchange's own.
        if (variant == core::RuntimeVariant::vr && trade_confirmation_available &&
            std::ranges::find(result, "action.vr_exchange.v1") != result.end() && result.size() + 2 <= capabilities_max)
            result.insert(result.end(), {"action.barter", "action.trade_confirmation"});
        // Up to 512 inventory rows per actor, as on flat. Granted with the VR equipment acknowledgement; an older server
        // that ignores it keeps the 32-row wire limit.
        if (variant == core::RuntimeVariant::vr && vr_equipment_offered && result.size() < capabilities_max)
            result.push_back("context.inventory_512");
        if (variant == core::RuntimeVariant::vr && quest_events_available && result.size() < capabilities_max)
            result.push_back("context.vr_quest_stage.v1");
        // Keep the entire VR Wait grant together without displacing an existing order or observation.
        if (variant==core::RuntimeVariant::vr && orders_available && vr_wait && result.size()+4<=capabilities_max)
            append_wait_capabilities(result, variant, true);
        // The seven VR NPC actions (VrNpcAction) as one grant, only while the adapter is ready and only when all fit.
        if (variant == core::RuntimeVariant::vr && vr_npc_actions && result.size() + 7 <= capabilities_max)
            append_npc_action_capabilities(result, variant, true);
        if (variant == core::RuntimeVariant::vr && quest_events_available && result.size() < capabilities_max)
            result.push_back("context.vr_journal.v1");
        if (variant == core::RuntimeVariant::vr && quest_events_available && result.size() < capabilities_max)
            result.push_back("context.vr_journal.v2");
        // VR player events (level, combat end, party changes) and the remarks on them, from the same runtime-neutral samples
        // as flat. One atomic offer under the VR token; an older server ignores it. Listed after every existing VR entry.
        if (variant == core::RuntimeVariant::vr && result.size() + 4 <= capabilities_max)
            result.insert(result.end(), {"context.player_events", "context.vr_player_events.v1", "dialogue.player_reactions",
                "dialogue.party_reactions"});
        // Server-picked speakers and world reactions ride on the VR world event grant.
        if (variant == core::RuntimeVariant::vr && world_events_available && result.size() < capabilities_max &&
            std::ranges::find(result, "context.world_events.vr.v1") != result.end())
            result.push_back("dialogue.event_comments");
        // Advertised only for the INI opt-in, as on flat.
        if (variant == core::RuntimeVariant::vr && companion_comments && result.size() < capabilities_max &&
            std::ranges::find(result, "context.vr_player_events.v1") != result.end())
            result.push_back("dialogue.companion_combat_comments");
        // VR combat contacts, enemy awareness and Attack ([VRContext] CombatAwareness, off by default, and only while its
        // native IDs are mapped): one atomic offer under the VR token, so an older server never sees it.
        if (variant == core::RuntimeVariant::vr && vr_combat_awareness && result.size() + 4 <= capabilities_max)
            result.insert(result.end(), {"context.combat_contacts", "context.enemy_awareness", "context.vr_combat_awareness.v1",
                "action.attack"});
        // F4SEVR reports each finished save (kPostSaveGame), as on flat. session.save_rollback is the opt-in below.
        if (variant == core::RuntimeVariant::vr && result.size() < capabilities_max)
            result.push_back("session.save_created");
        // Automatic sleep and wait diaries from the observer quest's rest edges (SYNTHVRObservations.esp).
        if (variant == core::RuntimeVariant::vr && rest_events_available && result.size() + 2 <= capabilities_max) {
            result.push_back("diary.automatic.sleep");
            result.push_back("diary.automatic.wait");
        }
        // [VRContext] ReadingText: book and magazine text read from the form of a book opened in the world. The server
        // grants it as vr_reading_text with the reading grant; an older server ignores the token.
        if (variant == core::RuntimeVariant::vr && vr_reading_text && result.size() < capabilities_max)
            result.push_back("context.vr_reading_text.v1");
        // [VRContext] SaveRollback: the Keep or Delete question, in the game's message box at its verified VR address.
        if (variant == core::RuntimeVariant::vr && vr_save_rollback && result.size() < capabilities_max)
            result.push_back("session.save_rollback");
        // Background NPC looks ([PipVision] BackgroundNpcs): the server grants npc_vision only while VISION_BACKGROUND_NPCS
        // is on. Only for a server that took 256 capabilities, last in the guarded tail; VR never lists it.
        if (variant == core::RuntimeVariant::flat && background_npcs && capabilities_max >= 256 &&
            result.size() < capabilities_max)
            result.push_back("vision.npc_background.v1");
        // NPC view pictures ([PipVision] NpcViews): the server grants npc_view only while NPC_VIEW_PICTURE_MODE is shared.
        // The same rule as the background looks.
        if (variant == core::RuntimeVariant::flat && npc_views && capabilities_max >= 256 &&
            result.size() < capabilities_max)
            result.push_back("vision.npc_view.v1");
        // Never list more than the server takes: 128 unless it advertised 256 in an earlier init (capabilities_max_for).
        // The guarded tail above never overfills, so only the unconditional part can: drop the opt-in first, so a full
        // manifest keeps every capability it listed before the opt-in existed.
        if (result.size() > capabilities_max) {
            std::erase(result, "protocol.capabilities_max.v1");
            if (result.size() > capabilities_max) result.resize(capabilities_max);
        }
        // A saturated flat init can lose both the gesture offer and the next session's larger limit.
        // Only trade descriptive labels that gate no grants. Keep Exchange, ownership and every action intact.
        if (result.size() == capabilities_max) {
            if (variant == core::RuntimeVariant::flat && speech_gestures && std::ranges::find(result, "speech.gesture.v1") == result.end())
                std::ranges::replace(result, "context.points_of_interest", "speech.gesture.v1");
            if (std::ranges::find(result, "protocol.capabilities_max.v1") == result.end())
                std::ranges::replace(result, "context.nearby_items", "protocol.capabilities_max.v1");
            if (std::ranges::find(result, "agents.deactivate.v1") == result.end())
                std::ranges::replace(result, "context.quests", "agents.deactivate.v1");
        }
        // Advertise manual deactivation on both flat and VR from the first launch without overflowing capabilities_max.
        if (result.size() < capabilities_max && std::ranges::find(result, "agents.deactivate.v1") == result.end())
            result.push_back("agents.deactivate.v1");
        // Advertise musician performance on both flat and VR from the first launch without overflowing capabilities_max.
        if (std::ranges::find(result, "music.performance.v1") == result.end()) {
            if (result.size() < capabilities_max) result.push_back("music.performance.v1");
            else std::ranges::replace(result, "context.actor_state", "music.performance.v1");
        }
        // Optional tail only. Older sessions and full manifests keep serial delivery.
        if (result.size() < capabilities_max)
            result.push_back("speech.rechat_timing.v1");
        if (result.size() < capabilities_max)
            result.push_back("speech.rechat_prepare.v1");
        if (result.size() < capabilities_max)
            result.push_back("speech.rechat_actions.v1");
        if (variant == core::RuntimeVariant::flat && result.size() < capabilities_max)
            result.push_back("dialogue.suggestions.v1");
        // Imported gesture idles from any plugin (the Animations page's Batch Upload), beside the reviewed ones. Without it
        // the server sends the reviewed Fallout4.esm gestures only.
        if (variant == core::RuntimeVariant::flat && speech_gestures && result.size() < capabilities_max &&
            std::ranges::contains(result, "speech.gesture.v1"))
            result.push_back("speech.gesture.custom.v1");
        // Fitted mod FormIDs on equipped gear, for the legendary effect in the equipment prompt: sent only after the
        // server's item_effects grant. VR never lists it (its inventory capture reads no instance extra data).
        if (variant == core::RuntimeVariant::flat && result.size() < capabilities_max)
            result.push_back("context.item_effects.v1");
        if (variant == core::RuntimeVariant::vr && paired_menu_routes && result.size() < capabilities_max)
            result.push_back("dialogue.vr_suggestions.v1");
        // Advertise the wire format only. A manual portrait also needs the server grant and a local renderer.
        if (variant == core::RuntimeVariant::flat) {
            if (result.size() < capabilities_max) result.push_back("synth.isolated_render.v1");
            // The world snapshot is unconditional. Its descriptive label gates no grants.
            else std::ranges::replace(result, "context.world", "synth.isolated_render.v1");
        }
        // Stop AI Quests from the flat Utilities; the row appears only once a control_state confirms it.
        if (variant == core::RuntimeVariant::flat && result.size() < capabilities_max)
            result.push_back("control.ai_quests");
        // Known NPC cards extend the filtered directory, so they need its capability too. Last, so a full
        // manifest drops the cards rather than an existing capability.
        if (variant == core::RuntimeVariant::flat && paired_menu_routes && result.size() < capabilities_max &&
            std::ranges::contains(result, "menu.known_profiles.v2"))
            result.push_back("menu.known_cards.v3");
        // Settings > Conversations timing in the init acknowledgement. Last, so a full manifest keeps everything older.
        if (result.size() < capabilities_max)
            result.push_back("dialogue.conversation_tuning.v1");
        // Settings > Conversations spoken line timing, same place and reason.
        if (result.size() < capabilities_max)
            result.push_back("dialogue.speech_timing.v1");
        // Settings > Conversations open mic rows, same place and reason.
        if (result.size() < capabilities_max)
            result.push_back("audio.open_mic_settings.v1");
        // Settings > NPC Voice silent game lines (flat), same place and reason.
        if (variant == core::RuntimeVariant::flat && result.size() < capabilities_max)
            result.push_back("dialogue.silent_lines.v1");
        // A place the player discovered (location_discovered, after the server's discovery_events grant) and the server's
        // Record Pickups Worth At Least. Only for a server that took 256 capabilities; VR never lists them.
        if (variant == core::RuntimeVariant::flat && world_events_available && capabilities_max >= 256 &&
            result.size() + 2 <= capabilities_max)
            result.insert(result.end(), {"context.world_events.discovery.v1", "context.pickup_minimum.v1"});
        // Radstorm start and end, and world.radstorm, after the server's radstorm_events grant. Same guarded tail; VR never
        // lists it.
        if (variant == core::RuntimeVariant::flat && world_events_available && capabilities_max >= 256 &&
            result.size() < capabilities_max)
            result.push_back("context.world_events.radstorm.v1");
        // VR 256-capability tail (A107-VR1 + A107-VR2): appended only once the server advertised capabilities_max >= 256
        // so a saturated 128-cap first-launch VR init never drops protocol.capabilities_max.v1, agents.deactivate.v1,
        // music.performance.v1 or context.actor_factions.
        if (variant == core::RuntimeVariant::vr && capabilities_max >= 256) {
            if (vr_detail_events && world_events_available &&
                std::ranges::contains(result, "context.world_events.vr.v1") &&
                result.size() < capabilities_max)
                result.push_back("context.world_events.vr_detail.v1");
            if (vr_frik && result.size() < capabilities_max)
                result.push_back("runtime.frik");
            if (vr_npc_actions && result.size() < capabilities_max)
                result.push_back("action.sleep");
            if (use_pipvision && result.size() < capabilities_max)
                result.push_back("action.use_pipvision");
            if (vr_bring_npc && player_confirm_available && result.size() < capabilities_max)
                result.push_back("action.bring_npc");
            if (location_catalog_available && result.size() < capabilities_max)
                result.push_back("world.location_catalog");
            if (vr_discovery_events && world_events_available &&
                std::ranges::contains(result, "context.world_events.vr.v1") &&
                result.size() < capabilities_max)
                result.push_back("context.world_events.discovery.v1");
            if (vr_pickup_events && vr_detail_events && world_events_available &&
                std::ranges::contains(result, "context.world_events.vr_detail.v1") &&
                result.size() < capabilities_max)
                result.push_back("context.pickup_minimum.v1");
            if (vr_drunk_stumble && result.size() < capabilities_max)
                result.push_back("npc.drunk_stumble.v1");
            if (vr_quest_reactions && quest_events_available &&
                std::ranges::contains(result, "context.vr_journal.v2") &&
                result.size() < capabilities_max)
                result.push_back("dialogue.quest_reactions");
            if (vr_hypnosis && player_confirm_available && result.size() < capabilities_max)
                result.push_back("npc.hypnosis.v1");
        }
        append_extended_order_capabilities(result, variant, orders_available, orders_available, orders_available,
                                           capabilities_max);
        append_power_armor_capabilities(result, variant, orders_available, capabilities_max);
        // The player's live standing with the four major factions (flat and VR): sent only after the server's
        // player_standing grant. Listed last, so a full manifest drops it instead of an existing capability.
        if (result.size() < capabilities_max)
            result.push_back("context.player_standing.v1");
        // The player's Survival needs inside actor_condition; the server grants them as survival_needs. Flat, and VR only
        // while its difficulty read is mapped. Only for a server that took 256 capabilities, after every existing entry.
        if ((variant == core::RuntimeVariant::flat || core::vr_native_context::survival_needs.load(std::memory_order_acquire)) &&
            capabilities_max >= 256 && std::ranges::contains(result, "context.actor_condition") && result.size() < capabilities_max)
            result.push_back("context.actor_condition.survival.v1");
        // The player's settlements (context.settlements.v1, flat and VR) and Send To Settlement (flat): only for a server that
        // took 256 capabilities, after every other tail entry, so a full manifest drops them first.
        if (settlements && capabilities_max >= 256) {
            if (result.size() < capabilities_max) result.push_back("context.settlements.v1");
            if (variant == core::RuntimeVariant::flat && result.size() < capabilities_max)
                result.push_back("action.send_to_settlement");
        }
        // Live merchant vendor-chest stock and caps (context.merchant_stock.v1, flat and VR): only for a server that
        // took 256 capabilities, after every other tail entry, so a full manifest drops it first.
        if (capabilities_max >= 256 && result.size() < capabilities_max)
            result.push_back("context.merchant_stock.v1");
        // Detailed player Power Armor telemetry (context.power_armor_detail.v1, flat and VR): guarded 256 tail.
        if (capabilities_max >= 256 && result.size() < capabilities_max)
            result.push_back("context.power_armor_detail.v1");
        // Real Fallout 4 career Pip-Boy misc stats (context.player_stats.v1, flat only: VR lacks a verified
        // PipboyDataManager / MiscStatManager singleton relocation in CommonLibF4VR).
        if (variant == core::RuntimeVariant::flat && capabilities_max >= 256 && result.size() < capabilities_max)
            result.push_back("context.player_stats.v1");
        return result;
    }

    // The capability limit the server at `base_url` advertised in its latest init this game launch; 128 until it says 256.
    // Process-wide because each save load builds a new session, and the first one must fit an older server.
    [[nodiscard]] static std::size_t capabilities_max_for(const std::string& base_url) {
        std::scoped_lock lock{capabilities_max_mutex()};
        const auto& [url, limit] = capabilities_max_state();
        return url == base_url ? limit : 128;
    }

    static void remember_capabilities_max(const std::string& base_url, std::size_t limit) {
        std::scoped_lock lock{capabilities_max_mutex()};
        capabilities_max_state() = {base_url, limit >= 256 ? 256 : 128};
    }

    [[nodiscard]] bool initialize(Snapshot snapshot) {
        if (!snapshot || snapshot->generation() != session_.generation() ||
            initialized_.exchange(true, std::memory_order_acq_rel)) {
            return false;
        }
        if (!submit(std::move(snapshot), true)) {
            initialized_.store(false, std::memory_order_release);
            return false;
        }
        return true;
    }

    [[nodiscard]] bool publish_context(Snapshot snapshot) {
        if (!snapshot || !client_.ready()) {
            return false;
        }
        return submit(std::move(snapshot), false);
    }

    // Game thread: copy up to 16 audible identities and the selected target; the worker publishes
    // that exact snapshot under the context transaction before requesting the refresh. Scope "requested" answers
    // the NPC editor's Update now: the audible actors without the narrator, and the server keeps the ones it asked for.
    [[nodiscard]] bool refresh_dynamic_profiles(Snapshot snapshot, std::string_view scope, std::uint32_t target_form_id) {
        if (!snapshot || !client_.ready() || terminal_.load(std::memory_order_acquire) ||
            runtime_paused_.load(std::memory_order_acquire)) {
            return false;
        }
        std::vector<protocol_native::Identity> actors;
        actors.reserve(std::min<std::size_t>(snapshot->actors().size(), 16));
        for (const auto& actor : snapshot->actors()) {
            if (scope == "narrator" || (scope == "target" && actor.form_id() != target_form_id)) continue;
            if (actors.size() == 16) break;
            if (targeting::distance(snapshot->player_pose().position(), actor.position()) <=
                    configuration_.activation.automatic_hearing_distance &&
                targeting::dialogue_actor_available(actor)) {
                actors.push_back(identity(actor));
            }
        }
        const auto include_narrator = scope == "narrator" ||
            (scope == "automatic" && configuration_.behavior.dynamic_profile_include_narrator);
        const auto requested = scope == "requested";
        if (actors.empty() && !include_narrator) return false;
        const auto target = select_target_(*snapshot);
        const auto deadline = tasks::TaskLanes::Clock::now() +
                              std::chrono::milliseconds{request_timeout_ms() * 2ULL};
        const auto accepted = network_.try_submit(
            "network", tasks::TaskClass::background, deadline, session_,
            [this, actors = std::move(actors), include_narrator, requested, snapshot = std::move(snapshot), target](
                const core::CancellationToken& cancellation) {
                if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                try {
                    const auto context_turn = client_.begin_context_turn();
                    if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                    const auto context_outcome = publish(snapshot, target, cancellation);
                    if (context_outcome.status != RequestStatus::complete) {
                        notify_("SYNTH profile context failed: " + context_outcome.detail);
                        return;
                    }
                    const auto outcome = client_.refresh_dynamic_profiles(actors, include_narrator, context_outcome.context_binding, requested);
                    if (outcome.status != RequestStatus::complete) {
                        notify_("SYNTH dynamic profile refresh failed: " + outcome.detail);
                    }
                } catch (const std::exception& error) {
                    notify_(std::string{"SYNTH dynamic profile refresh: "} + error.what());
                }
            });
        return accepted == tasks::SubmitResult::accepted;
    }

    [[nodiscard]] bool initialization_failed() const noexcept {
        return initialization_failed_.load(std::memory_order_acquire);
    }

    // Set once by a successful initialization on the worker; the quest delivery gate reads it.
    [[nodiscard]] bool quest_events_registered() const noexcept {
        return quest_event_ready_.load(std::memory_order_acquire);
    }

    // Retirement revokes this binding's write epoch before any later ACK can land.
    void stop_save_writer() { checkpoint_.stop_writer(); }

    [[nodiscard]] bool save_writer_current() const { return checkpoint_.writer_current(); }

    // A bound save requires an ACK as part of a checkpoint; without one, publication alone suffices.
    [[nodiscard]] bool save_bound() const noexcept { return checkpoint_.bound(); }
    // session.save_rollback: the runtime generation whose first acknowledged context carried the loaded save's anchor (0: none).
    [[nodiscard]] std::uint64_t anchor_acknowledged_generation() const noexcept {
        return anchor_acknowledged_generation_.load(std::memory_order_acquire);
    }

    // Background world publications, including the social checkpoint, track through this one counter.
    [[nodiscard]] std::size_t observation_tasks() const noexcept {
        return world_context_tasks_.load(std::memory_order_acquire);
    }
    template <class F>
        requires std::constructible_from<tasks::TaskLanes::Task, F&&>
    [[nodiscard]] tasks::TaskLanes::Task track_observation(F&& task) {
        return tasks::TaskLanes::track_activity(world_context_tasks_, std::forward<F>(task));
    }

    [[nodiscard]] std::uint64_t acknowledged_inventory_frame() const noexcept {
        return acknowledged_inventory_frame_.load(std::memory_order_acquire);
    }

    // This gate is also rechecked on the worker, under the serialized context transaction.
    [[nodiscard]] bool world_context_needed(const core::RuntimeSnapshot& snapshot, bool inventory_refresh = false,
                                            bool claim_refresh = false) {
        const bool wait_checkpoint=checkpoint_.due();
        if (inventory_refresh && snapshot.player().inventory_observation() == "unavailable") return false;
        const auto observed = context::world_observation(snapshot);
        const auto quests = context::quest_observation(snapshot);
        std::unique_lock lock{world_context_mutex_, std::try_to_lock};
        if (!lock.owns_lock()) return false;
        if (snapshot.generation().value() == acknowledged_world_generation_ &&
            snapshot.frame() < acknowledged_world_frame_) return false;
        const bool changed = (observed && observed != acknowledged_world_context_) ||
                             (quests && quests != acknowledged_quest_context_);
        lock.unlock();
        return client_.cancelled_context_refresh_due(snapshot.generation().value(), claim_refresh) ||
               wait_checkpoint || inventory_refresh || changed;
    }

    // Persist observations without activation or model work. The session has already applied its
    // admission gate and world_context_needed(). A new player turn cancels queued observations.
    [[nodiscard]] bool observe_world(Snapshot snapshot, bool inventory_refresh, core::CancellationToken turn) {
        const auto accepted = network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{request_timeout_ms()}, std::move(turn),
            tasks::TaskLanes::track_activity(world_context_tasks_,
            [this, snapshot = std::move(snapshot), inventory_refresh](const core::CancellationToken& cancellation) {
                if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
                    runtime_paused_.load(std::memory_order_acquire)) return;
                try {
                    const auto context_turn = client_.begin_context_turn();
                    // A normal request may have acknowledged a newer scene while this work waited.
                    if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
                        runtime_paused_.load(std::memory_order_acquire) ||
                        !world_context_needed(*snapshot, inventory_refresh, true)) return;
                    const auto result = publish(snapshot, std::nullopt, cancellation);
                    if (result.status == RequestStatus::complete) return;
                } catch (const std::exception&) {}
                if (!cancellation.is_cancelled() && !terminal_.load(std::memory_order_acquire) &&
                    !world_context_failure_reported_.exchange(true, std::memory_order_acq_rel))
                    notify_("SYNTH world context was not saved; retrying on a later observation");
            }));
        return accepted == tasks::SubmitResult::accepted;
    }

    // Game thread, nonblocking: the acknowledged sequence a tracked-quest change reacts to, if any.
    [[nodiscard]] std::optional<std::uint64_t> quest_reaction_sequence(const core::RuntimeSnapshot& snapshot) {
        const auto journal = context::quest_observation(snapshot);
        std::unique_lock lock{world_context_mutex_, std::try_to_lock};
        if (!lock.owns_lock() || !journal || !acknowledged_quest_context_ ||
            acknowledged_quest_player_ != actor_key(identity(snapshot.player())) ||
            !context::tracked_quest_changed(*acknowledged_quest_context_, *journal)) return std::nullopt;
        return acknowledged_quest_sequence_;
    }

    // Worker, inside the context transaction: the reacted-to quest frame is still the latest ACK.
    [[nodiscard]] bool quest_sequence_current(std::uint64_t previous_sequence) {
        std::scoped_lock lock{world_context_mutex_};
        return acknowledged_quest_sequence_ == previous_sequence;
    }

    // SaveCheckpoint owns the history frontier: accepted flat dialogue, heard receipts and wait outcomes.
    void note_dialogue_history(core::RuntimeVariant variant, const core::CancellationToken& cancellation) {
        checkpoint_.note_dialogue_history(variant, cancellation);
    }

    void note_heard_receipt(std::uint64_t generation, const core::CancellationToken& cancellation) {
        checkpoint_.note_heard_receipt(generation, cancellation);
    }

    void note_possible_input_history(std::uint64_t generation, const core::CancellationToken& cancellation) {
        checkpoint_.note_possible_input_history(generation, cancellation);
    }

    void note_wait_outcome(const core::CancellationToken& cancellation) { checkpoint_.note_wait_outcome(cancellation); }
    void note_private_narrator(std::uint64_t generation, const core::CancellationToken& cancellation) {
        checkpoint_.note_private_narrator(generation, cancellation);
    }

    // Game pump: true exactly once after a saved ACK covers the latest wait outcome.
    [[nodiscard]] bool take_wait_checkpoint_notice(std::uint64_t generation) { return checkpoint_.take_wait_notice(generation); }

    // Worker only. Observation and session request callers hold begin_context_turn(); the manual
    // submit task calls this without it.
    [[nodiscard]] RequestOutcome publish(const Snapshot& owned_snapshot,
                                         const std::optional<protocol_native::Identity>& target, core::CancellationToken cancellation,
                                         std::vector<protocol_native::Identity>* published_audience = nullptr,
                                         const std::optional<protocol_native::NativeQuestBatch>& quest_events = std::nullopt,
                                         const std::optional<protocol_native::NativePlayerEvent>& player_event = std::nullopt,
                                         const std::shared_ptr<const ActorEventDelivery::Prepared>& actor_events = {},
                                         const protocol_native::ControlSelection& controls = {},
                                         const runtime::SocialTaskDescriptor* social_pair = nullptr,
                                         const DialogueObservationDelivery::Prepared& observed_dialogue = {},
                                         const ReadingEventDelivery::Prepared& reading = {},
                                         const WorldEventDelivery::Prepared& world_events = {},
                                         bool allow_reuse = false) {
        const auto& snapshot = *owned_snapshot;
        // World events own their scene and share the publication with nothing else.
        if (world_events && (world_events->scene != owned_snapshot || target || quest_events || player_event || actor_events ||
            social_pair || observed_dialogue || reading))
            throw std::invalid_argument{"world event context does not own this scene"};
        // A reading owns its scene and shares the publication with nothing else. It is recorded for the one
        // addressed actor only; a context without that actor is sent only for the granted private narrator.
        if (reading && (reading->scene != owned_snapshot || (!target && !client_.private_narrator_ready()) ||
            quest_events || player_event || actor_events ||
            social_pair || observed_dialogue))
            throw std::invalid_argument{"reading context does not own this scene"};
        if (observed_dialogue && (observed_dialogue->scene != owned_snapshot || target || quest_events || player_event ||
            actor_events || social_pair))
            throw std::invalid_argument{"observed dialogue context does not own this scene"};
        const auto checkpoint_revision=checkpoint_.revision();
        if (actor_events && (actor_events->capture->scene!=owned_snapshot || target || quest_events || player_event ||
            actor_events->actors.empty() || actor_events->actors.size()>ActorEventDelivery::actor_capacity))
            throw std::invalid_argument{"actor event context does not own this fragment"};
        if(social_pair&&(!client_.social_tasks_ready()||actor_events||quest_events||player_event||!target||
            !social_wire_actor_matches(*target,social_pair->performer)))throw std::invalid_argument{"invalid saved visit context"};
        // A reload, revert, retirement or replacement revoked this writer: its snapshot is never published.
        if (!save_writer_current()) return RequestOutcome{RequestStatus::stale_response, {}, {}, "save writer revoked"};

        std::vector<protocol_native::Identity> audience;
        std::vector<protocol_native::ActorState> actor_states;
        audience.reserve(std::min<std::size_t>(snapshot.actors().size(), 16));
        actor_states.reserve(std::min<std::size_t>(snapshot.actors().size() + 1, 16));
        const auto hearing_distance = targeting::conversation_range(
            snapshot.world() && snapshot.world()->interior
                ? configuration_.activation.interior_hearing_distance
                : configuration_.activation.exterior_hearing_distance,
            controls.mode, snapshot.player().sneaking());
        const auto selected_actor_key = target ? actor_key(*target) : std::string{};
        const auto make_state = [&](const core::ActorSnapshot& actor) {
            if (!selected_actor_key.empty() && actor_key(identity(actor)) == selected_actor_key)
                voice_samples_.request(actor.voice_type(), actor.name());
            std::vector<protocol_native::InventoryItem> inventory;
            inventory.reserve(actor.inventory().size());
            for (const auto& item : actor.inventory()) {
                char form_id[11]{};
                std::snprintf(form_id, sizeof(form_id), "0x%08X", item.form_id);
                inventory.push_back(protocol_native::InventoryItem{
                    form_id, item.origin_plugin, item.display_name, item.count, item.form_type,
                    item.value, item.weight, item.equipped});
                // Granted context.item_effects.v1 only: older servers reject the extra field.
                if (item.equipped && (item.form_type == 29 || item.form_type == 43) && client_.item_effects_ready())
                    for (const auto mod : item.mod_form_ids) {
                        char mod_id[11]{};
                        std::snprintf(mod_id, sizeof(mod_id), "0x%08X", mod);
                        inventory.back().mod_form_ids.emplace_back(mod_id);
                    }
            }
            std::vector<protocol_native::FactionMembership> factions;
            factions.reserve(actor.factions().size());
            for (const auto& faction : actor.factions()) {
                char form_id[11]{};
                std::snprintf(form_id, sizeof(form_id), "0x%08X", faction.form_id);
                factions.push_back(protocol_native::FactionMembership{
                    form_id, faction.origin_plugin, faction.display_name, faction.editor_id,
                    faction.rank});
            }
            auto state = protocol_native::ActorState{
                .actor = identity(actor),
                .base_form_id = [&] {
                    char form_id[11]{};
                    std::snprintf(form_id, sizeof(form_id), "0x%08X", actor.base_form_id());
                    return std::string{form_id};
                }(),
                .base_origin_plugin = actor.base_origin_plugin(),
                .x = actor.position().x,
                .y = actor.position().y,
                .z = actor.position().z,
                .distance = targeting::distance(snapshot.player_pose().position(), actor.position()),
                .alive = actor.alive(),
                .disabled = actor.disabled(),
                .in_combat = actor.in_combat(),
                .hostile_to_player = actor.hostile_to_player(),
                .sneaking = actor.sneaking(),
                .level = static_cast<std::uint64_t>(std::max<std::int16_t>(0, actor.level())),
                .race = actor.race(),
                .sex = actor.sex(),
                .voice_type = actor.voice_type(),
                .teammate = actor.teammate(),
                .health_percent = actor.health_percent(),
                .action_points_percent = actor.action_points_percent(),
                .inventory = std::move(inventory),
                .line_of_sight = actor.line_of_sight()
                                     ? (*actor.line_of_sight() ? "visible" : "blocked")
                                     : "unknown",
                .factions = std::move(factions),
                .faction_observation = actor.faction_observation(),
                .life_state = actor.life_state(),
                .posture = actor.posture(),
                .weapon_drawn = actor.weapon_drawn(),
                .movement_speed = actor.movement_speed(),
                .sprinting = actor.sprinting(),
                .talking_to_player = actor.talking_to_player(),
                .in_power_armor = actor.in_power_armor(),
                .current_package = actor.current_package()
                    ? protocol_native::PackageState{
                          true,
                          [&] {
                              char form_id[11]{};
                              std::snprintf(form_id, sizeof(form_id), "0x%08X",
                                            actor.current_package()->form_id);
                              return std::string{form_id};
                          }(),
                          actor.current_package()->origin_plugin,
                          actor.current_package()->display_name,
                          actor.current_package()->editor_id}
                    : protocol_native::PackageState{},
                .inventory_observation = actor.inventory_observation(),
                .faction_completeness = actor.faction_completeness(),
                .health_percent_available = actor.health_percent_available(),
                .action_points_percent_available = actor.action_points_percent_available(),
                .combat_target = protocol_native::CombatTargetState{
                    actor.combat_target().observation,
                    actor.combat_target().actor ? std::optional{protocol_native::Identity{
                        [&] {
                            char form_id[11]{};
                            std::snprintf(form_id, sizeof(form_id), "0x%08X", actor.combat_target().actor->form_id);
                            return std::string{form_id};
                        }(), actor.combat_target().actor->origin_plugin, actor.combat_target().actor->playthrough_id,
                        actor.combat_target().actor->display_name}} : std::nullopt,
                    actor.combat_target().actor ? actor.combat_target().actor->race : std::string{}},
            };
            if (client_.actor_stats_ready()) state.actor_stats=actor.actor_stats();
            if (client_.actor_condition_ready() && actor.actor_condition()) state.actor_condition=actor.actor_condition();
            if (state.actor_condition && !client_.survival_needs_ready()) state.actor_condition->survival.reset();
            if (actor.conversation_held()) state.conversation_held=true;
            if ((snapshot.variant()==core::RuntimeVariant::flat || client_.vr_wait_ready()) && actor.wait_held().has_value()) state.wait_held=actor.wait_held();
            append_actor_combat_observations(state, actor, client_.combat_contacts_ready(), client_.enemy_awareness_ready());
            return state;
        };
        actor_states.push_back(make_state(snapshot.player()));
        const std::function<bool(const core::ActorSnapshot&)> selected = target
            ? std::function<bool(const core::ActorSnapshot&)>{[&](const auto& actor) {
                  return actor_key(identity(actor)) == selected_actor_key;
              }} : std::function<bool(const core::ActorSnapshot&)>{};
        std::size_t actor_audience_count{};
        if (observed_dialogue) {
            // Exactly the speaker and the witnesses granted at first observation; nobody is added later.
            for (const auto& actor : snapshot.actors()) {
                audience.push_back(identity(actor));
                actor_states.push_back(make_state(actor));
            }
            actor_audience_count = audience.size();
        } else if (actor_events) {
            // This audience carries exact source identities, not a new hearing/visibility or witness claim.
            for (const auto* resolved:actor_events->resolve_actor_states()) {
                if (resolved==&snapshot.player()) continue;
                audience.push_back(identity(*resolved));actor_states.push_back(make_state(*resolved));
            }
            actor_audience_count = audience.size();
        } else if(social_pair) {
            // Only a saved task's private progress scene expands past player hearing.
            // Ordinary input witnesses keep their existing hearing selection unchanged.
            for(const auto& required:{social_pair->performer,social_pair->recipient}) {
                const core::ActorSnapshot* found{};
                for(const auto& actor:snapshot.actors())if(social_wire_actor_matches(identity(actor),required)) {
                    if(found)throw std::invalid_argument{"ambiguous saved visit actor"};found=&actor;
                }
                if(!found||!found->alive()||found->disabled()||!found->conversation_area_available()||
                    targeting::distance(snapshot.player_pose().position(),found->position())>2000)
                    throw std::invalid_argument{"saved visit actor unavailable"};
                audience.push_back(identity(*found));actor_states.push_back(make_state(*found));
            }
            actor_audience_count = audience.size();
        } else {
            // Whisper and Close never publish without their addressed actor; the targeting helper rejects an
            // addressed actor outside the body-measured 200-unit radius (100 while sneaking) instead of substituting a hearer.
            const bool narrow = controls.mode == "WHISPER" || controls.mode == "CLOSE";
            // An Everyone anchor is only the transport for its hearers. Unlike an ordinary selected actor it may not
            // bypass the body-measured Standard/Shout hearing range, so a departed anchor fails instead of retargeting.
            if (controls.audience == protocol_native::AudienceIntent::everyone) {
                const auto anchor = std::ranges::find_if(snapshot.actors(), [&](const auto& actor) {
                    return !selected_actor_key.empty() && actor_key(identity(actor)) == selected_actor_key;
                });
                if (anchor == snapshot.actors().end() || !anchor->conversation_area_available() ||
                    !targeting::player_speech_audible(hearing_distance,
                        targeting::distance(snapshot.player_pose().position(), anchor->position())))
                    throw std::invalid_argument{"Everyone anchor is no longer an eligible hearer"};
            }
            bool target_is_object{};
            if (target) {
                ObjectTargetPresent predicate;
                {
                    std::scoped_lock lock{public_object_npcs_mutex_};
                    predicate = object_target_present_;
                }
                if (predicate && predicate(snapshot, *target)) target_is_object = true;
            }
            // Private Item NPC turns have no human bystanders in audience; public Item NPC turns collect nearby
            // human bystanders without requiring the non-actor object target to exist in snapshot.actors().
            const auto actor_selector = target_is_object
                ? std::function<bool(const core::ActorSnapshot&)>{}
                : selected;
            const auto participants = ((narrow && selected_actor_key.empty()) || (target_is_object && controls.private_object))
                ? std::vector<const core::ActorSnapshot*>{}
                : targeting::context_participants(snapshot, hearing_distance, actor_selector, controls.mode);
            for (const auto* actor : participants) {
                if (controls.mode == "NARRATOR" || controls.mode == "INJECTION_LOG") continue;
                if (!controls.mode.empty() && !selected_actor_key.empty() && actor_key(identity(*actor)) != selected_actor_key &&
                    (!actor->conversation_area_available() || !targeting::player_speech_audible(
                        hearing_distance, targeting::distance(snapshot.player_pose().position(), actor->position())))) continue;
                audience.push_back(identity(*actor));
                if (actor_states.size() < 16) actor_states.push_back(make_state(*actor));
            }
            actor_audience_count = audience.size();
            // Public Item NPCs within hearing distance join public context audience as witnesses; private objects never leak.
            if (controls.mode != "NARRATOR" && controls.mode != "INJECTION_LOG" &&
                controls.mode != "WHISPER" && !controls.private_object &&
                snapshot.actors_observation() != "unavailable" &&
                !(narrow && selected_actor_key.empty()) && audience.size() < 16) {
                PublicObjectNpcs provider;
                {
                    std::scoped_lock lock{public_object_npcs_mutex_};
                    provider = public_object_npcs_;
                }
                if (provider) {
                    const auto player_key = actor_key(identity(snapshot.player()));
                    for (auto& obj : provider(snapshot, hearing_distance)) {
                        if (audience.size() >= 16) break;
                        const auto key = actor_key(obj);
                        if (key == player_key) continue;
                        if (std::ranges::any_of(audience, [&](const auto& existing) {
                                return actor_key(existing) == key;
                            })) continue;
                        audience.push_back(std::move(obj));
                    }
                }
            }
        }
        std::vector<protocol_native::QuestState> active_quests;
        active_quests.reserve(snapshot.active_quests().size());
        for (const auto& quest : snapshot.active_quests()) {
            char form_id[11]{};
            std::snprintf(form_id, sizeof(form_id), "0x%08X", quest.form_id);
            active_quests.push_back(protocol_native::QuestState{
                form_id, quest.origin_plugin, quest.display_name, quest.editor_id,
                quest.current_stage, quest.active_objectives, quest.objectives, quest.objectives_observation, quest.tracked, quest.vr_journal});
        }
        const auto form_id = [](std::uint32_t value) {
            char encoded[11]{};
            std::snprintf(encoded, sizeof(encoded), "0x%08X", value);
            return std::string{encoded};
        };
        std::vector<protocol_native::NearbyItemState> nearby_items;
        nearby_items.reserve(snapshot.nearby_items().size());
        for (const auto& item : snapshot.nearby_items()) {
            nearby_items.push_back(protocol_native::NearbyItemState{
                form_id(item.reference_id), form_id(item.base_form_id), form_id(item.cell_form_id),
                item.reference_origin_plugin, item.base_origin_plugin, item.cell_origin_plugin,
                item.display_name, item.position.x, item.position.y, item.position.z,
                item.distance, item.weight, item.count, item.form_type, item.value,
                item.stealing, item.looking_at, item.held});
        }
        std::vector<protocol_native::PointOfInterestState> points_of_interest;
        points_of_interest.reserve(snapshot.points_of_interest().size());
        for (const auto& poi : snapshot.points_of_interest()) {
            points_of_interest.push_back(protocol_native::PointOfInterestState{
                form_id(poi.reference_id), form_id(poi.base_form_id), form_id(poi.cell_form_id),
                poi.reference_origin_plugin, poi.base_origin_plugin, poi.cell_origin_plugin,
                poi.display_name, poi.kind, poi.position.x, poi.position.y, poi.position.z,
                poi.distance, poi.locked, poi.looking_at});
        }
        // Rechecked immediately before the HTTP send and after its response, ahead of any publication-derived
        // state, ACK or notification. A request already in flight may have reached the server.
        if (!save_writer_current()) return RequestOutcome{RequestStatus::stale_response, {}, {}, "save writer revoked"};
        // A meeting's NPC that reached its place rides the next flat context once (npc.schedules, schedule_arrival).
        const auto arrival = client_.runtime_variant() == "flat"
            ? schedules_.arrival(snapshot.generation(), snapshot.player().playthrough_id()) : std::nullopt;
        std::vector<protocol_native::WayOut> ways_out;
        if (client_.runtime_variant() == "flat" && target) {
            WaysOutProvider provider;
            {
                std::scoped_lock lock{public_object_npcs_mutex_};
                provider = ways_out_provider_;
            }
            if (provider) {
                ways_out = provider(snapshot, target);
                if (ways_out.size() > 12) ways_out.resize(12);
            }
        }
        std::optional<protocol_native::Settlements> settlements;
        if (client_.settlements_ready()) {
            SettlementsProvider provider;
            {
                std::scoped_lock lock{public_object_npcs_mutex_};
                provider = settlements_provider_;
            }
            if (provider) settlements = provider(snapshot);
        }
        std::optional<protocol_native::MerchantStock> merchant_stock;
        if (client_.merchant_stock_ready() && !observed_dialogue && !actor_events && !world_events && !reading &&
            controls.mode != "INJECTION_LOG" && (!audience.empty() || !actor_states.empty())) {
            MerchantStockProvider provider;
            {
                std::scoped_lock lock{public_object_npcs_mutex_};
                provider = merchant_stock_provider_;
            }
            if (provider) merchant_stock = provider(snapshot, target, audience);
        }
        std::optional<protocol_native::PowerArmorDetail> power_armor_detail;
        if (client_.power_armor_detail_ready() && snapshot.player().in_power_armor() &&
            !observed_dialogue && !actor_events && !world_events && !reading && controls.mode != "INJECTION_LOG") {
            PowerArmorDetailProvider provider;
            {
                std::scoped_lock lock{public_object_npcs_mutex_};
                provider = power_armor_detail_provider_;
            }
            if (provider) power_armor_detail = provider(snapshot);
        }
        std::optional<protocol_native::PlayerStats> player_stats;
        if (client_.player_stats_ready() && !observed_dialogue && !actor_events && !world_events && !reading &&
            controls.mode != "INJECTION_LOG") {
            PlayerStatsProvider provider;
            {
                std::scoped_lock lock{public_object_npcs_mutex_};
                provider = player_stats_provider_;
            }
            if (provider) player_stats = provider(snapshot);
        }
        const std::optional<bool> group_roster_selected = controls.group_roster_selected
            ? std::optional<bool>{true} : std::nullopt;
        std::optional<protocol_native::WorldState> world;
        if (const auto& captured = snapshot.world()) {
            world = protocol_native::WorldState{captured->location, captured->cell, captured->worldspace, captured->weather,
                captured->interior, captured->game_time_ticks, captured->scene, captured->location_ref, captured->location_ancestry};
            // The player's faction standing rides only after the server's player_standing grant.
            if (client_.player_standing_ready()) world->player_standing = captured->player_standing;
            // A radstorm under way rides only after the server's radstorm_events grant.
            world->radstorm = captured->radstorm && client_.radstorm_events_ready();
        }
        const bool reusable_shape = !quest_events && !player_event && !actor_events && !social_pair &&
            !observed_dialogue && !reading && !world_events && !arrival;
        std::string reuse_fingerprint;
        if (reusable_shape) {
            reuse_fingerprint = compute_context_fingerprint(
                snapshot.player().playthrough_id(), checkpoint_.binding().loaded_context.has_value(),
                controls, target, audience, actor_states, world, active_quests, nearby_items,
                points_of_interest, ways_out, settlements, merchant_stock, power_armor_detail, player_stats);
        }
        if (allow_reuse && reusable_shape && !cancellation.is_cancelled() &&
            !terminal_.load(std::memory_order_acquire)) {
            if (auto reused = try_reuse_context(snapshot, checkpoint_revision, reuse_fingerprint, cancellation,
                                                published_audience, audience)) {
                return *reused;
            }
        }
        auto outcome = client_.publish_context(0, snapshot.player().playthrough_id(),
                                       identity(snapshot.player()),
                                       target,
                                       audience, actor_states, world,
                                       active_quests, nearby_items, points_of_interest,
                                       {}, cancellation, checkpoint_.binding().loaded_context, snapshot.active_quests_observation(),
                                       snapshot.nearby_items_observation(), snapshot.points_of_interest_observation(),
                                       protocol_native::retained_collection_observation(
                                           snapshot.actors_observation(), snapshot.actors().size(), actor_audience_count), quest_events, player_event,
                                       actor_events ? std::optional{actor_events->packet(core::SnapshotClock::now())} : std::nullopt,
                                       observed_dialogue ? std::optional{protocol_native::NativeDialogueObservation{
                                           observed_dialogue->observation, observation_age_ms(*observed_dialogue->scene), observed_dialogue->topic_kind}}
                                                         : std::nullopt,
                                       reading ? std::optional{protocol_native::NativeReadingEvent{
                                           reading->event, reading_age_ms(reading->event)}}
                                               : std::nullopt,
                                       world_event_packet(world_events), arrival, ways_out, group_roster_selected, settlements, merchant_stock,
                                       power_armor_detail, player_stats);
        if (!cancellation.is_cancelled() && !save_writer_current()) {
            outcome.status = RequestStatus::stale_response;
            outcome.detail = "save writer revoked";
            return outcome;
        }
        if (outcome.status == RequestStatus::complete && !cancellation.is_cancelled() &&
            !terminal_.load(std::memory_order_acquire)) {
            if (outcome.context_binding.sequence != 0)
                record_whisper_context(outcome.context_binding.generation, outcome.context_binding.sequence,
                                       controls.mode == "WHISPER" || controls.private_object);
            if (quest_events_enabled_) quest_events_.acknowledge_journal(owned_snapshot, outcome.context_binding.sequence);
            std::scoped_lock lock{world_context_mutex_};
            if (snapshot.generation().value() != acknowledged_world_generation_ ||
                snapshot.frame() >= acknowledged_world_frame_) {
                acknowledged_world_context_ = context::world_observation(snapshot);
                // A different player cell ends the conversation; the next player request starts a new one.
                if (snapshot.world()) (void)client_.conversation().observe_cell(snapshot.world()->cell);
                if (auto quests = context::quest_observation(snapshot)) {
                    acknowledged_quest_context_ = std::move(quests);
                    acknowledged_quest_sequence_ = outcome.context_binding.sequence;
                    acknowledged_quest_player_ = actor_key(identity(snapshot.player()));
                }
                acknowledged_world_frame_ = snapshot.frame();
                acknowledged_world_generation_ = snapshot.generation().value();
                world_context_failure_reported_.store(false, std::memory_order_release);
                if (reusable_shape && client_.context_accepted(outcome) && outcome.context_binding.sequence != 0 &&
                    !outcome.context_binding.context_request_id.empty()) {
                    reusable_context_ = ReusableContext{
                        snapshot.generation().value(),
                        outcome.context_binding.sequence,
                        checkpoint_revision,
                        snapshot.player().playthrough_id(),
                        outcome.context_binding.context_request_id,
                        std::move(reuse_fingerprint),
                        core::SnapshotClock::now()};
                } else if (!reusable_shape) {
                    reusable_context_.reset();
                }
            }
        }
        // Only an exact context_accepted saves the cutoff and covers the revision read before sending.
        outcome.save_checkpoint_acknowledged = checkpoint_.acknowledge(client_, outcome, snapshot.player().playthrough_id(),
            checkpoint_revision, snapshot.generation(), cancellation);
        if (outcome.status == RequestStatus::complete && !cancellation.is_cancelled() && checkpoint_.binding().loaded_context)
            anchor_acknowledged_generation_.store(snapshot.generation().value(), std::memory_order_release);
        // Acknowledgment belongs to copied values and the saved frontier, never merely to queue admission.
        if (outcome.status == RequestStatus::complete && !cancellation.is_cancelled() &&
            !terminal_.load(std::memory_order_acquire) &&
            snapshot.generation() == session_.generation() &&
            snapshot.player().inventory_observation() != "unavailable" &&
            (!checkpoint_.bound() || outcome.save_checkpoint_acknowledged)) {
            auto previous = acknowledged_inventory_frame_.load(std::memory_order_acquire);
            while (snapshot.frame() > previous && !acknowledged_inventory_frame_.compare_exchange_weak(
                previous, snapshot.frame(), std::memory_order_release, std::memory_order_acquire)) {}
        }
        if (published_audience && outcome.status == RequestStatus::complete) *published_audience = std::move(audience);
        // A flat acknowledgement carries the playthrough's daily routines (npc.schedules); the newest list replaces the last.
        if (outcome.status == RequestStatus::complete && !cancellation.is_cancelled() && snapshot.generation() == session_.generation())
            for (const auto& line : outcome.lines)
                if (const auto* status = std::get_if<protocol_native::Status>(&line.payload); status && status->code == "context_accepted") {
                    if (arrival) schedules_.arrival_sent(*arrival, snapshot.generation(), snapshot.player().playthrough_id());
                    if (status->npc_schedules) schedules_.replace(*status->npc_schedules, snapshot.generation(),
                        snapshot.player().playthrough_id(), outcome.context_binding.sequence);
                    // Authored AI quest notices ([Quests] AiQuestNotices): each new id shows once, at most two per status. The
                    // first accepted context of a session, load or playthrough is a baseline that shows nothing.
                    if (!configuration_.behavior.ai_quest_notices) continue;
                    std::vector<std::string> shown;
                    {
                        std::scoped_lock lock{quest_notices_mutex_};
                        const bool baseline = !quest_notices_.started || quest_notices_.generation != snapshot.generation().value() ||
                            quest_notices_.playthrough != snapshot.player().playthrough_id();
                        if (baseline) quest_notices_ = {true, snapshot.generation().value(), snapshot.player().playthrough_id(), {}};
                        if (status->authored_quest_notices) for (const auto& notice : *status->authored_quest_notices) {
                            if (std::ranges::find(quest_notices_.seen, notice.id) != quest_notices_.seen.end()) continue;
                            if (!baseline && shown.size() == 2) break;
                            if (quest_notices_.seen.size() == 64) quest_notices_.seen.erase(quest_notices_.seen.begin());
                            quest_notices_.seen.push_back(notice.id);
                            if (!baseline) shown.push_back(notice.text);
                        }
                    }
                    for (auto& text : shown) notify_(std::move(text));
                }
        const auto now=core::SnapshotClock::now();
        if(client_.social_tasks_ready()&&outcome.status==RequestStatus::complete&&!cancellation.is_cancelled()&&
            !terminal_.load(std::memory_order_acquire)&&snapshot.generation()==session_.generation()&&
            now>=snapshot.captured_at()&&now-snapshot.captured_at()<=std::chrono::seconds{2})
            hydrate_social_(outcome, snapshot);
        outcome.context_binding.invalidate_response = [this, cancellation] {
            invalidate_response_(cancellation);
        };
        return outcome;
    }

private:
public:
    // The actor a reading would be recorded for: the same default target an ordinary context would address.
    [[nodiscard]] std::optional<protocol_native::Identity> reading_target(const core::RuntimeSnapshot& scene) const {
        return select_target_(scene);
    }

    // The daily routines the last accepted context carried; the session pumps them on the game thread.
    [[nodiscard]] NpcScheduleBook& schedules() noexcept { return schedules_; }

    // Returns true for a completed WHISPER or private object publication, false for a completed
    // non-private publication, and std::nullopt when (generation, sequence) is unknown or evicted.
    [[nodiscard]] std::optional<bool> whisper_context_state(std::uint64_t generation, std::uint64_t sequence) const {
        if (sequence == 0) return std::nullopt;
        std::scoped_lock lock{whisper_contexts_mutex_};
        const auto found = std::ranges::find_if(whisper_contexts_, [&](const auto& entry) {
            return entry.generation == generation && entry.sequence == sequence;
        });
        if (found == whisper_contexts_.end()) return std::nullopt;
        return found->is_whisper;
    }

    // True when (generation, sequence) was published for a WHISPER turn.
    [[nodiscard]] bool whisper_context(std::uint64_t generation, std::uint64_t sequence) const {
        return whisper_context_state(generation, sequence).value_or(false);
    }

private:
    struct WhisperContextEntry final {
        std::uint64_t generation{};
        std::uint64_t sequence{};
        bool is_whisper{};
    };

    void record_whisper_context(std::uint64_t generation, std::uint64_t sequence, bool is_whisper) {
        std::scoped_lock lock{whisper_contexts_mutex_};
        const auto existing = std::ranges::find_if(whisper_contexts_, [&](const auto& entry) {
            return entry.generation == generation && entry.sequence == sequence;
        });
        if (existing != whisper_contexts_.end()) {
            existing->is_whisper = is_whisper;
            return;
        }
        if (whisper_contexts_.size() == 64) whisper_contexts_.erase(whisper_contexts_.begin());
        whisper_contexts_.push_back({generation, sequence, is_whisper});
    }
    static std::mutex& capabilities_max_mutex() { static std::mutex mutex; return mutex; }
    static std::pair<std::string, std::size_t>& capabilities_max_state() {
        static std::pair<std::string, std::size_t> state{{}, 128};
        return state;
    }

    // Retries keep the original capture, so the age grows; a backwards clock is a validation failure.
    [[nodiscard]] static std::uint64_t observation_age_ms(const core::RuntimeSnapshot& scene) {
        const auto now = core::SnapshotClock::now();
        if (now < scene.captured_at()) throw std::invalid_argument{"observed dialogue clock moved backwards"};
        return static_cast<std::uint64_t>(
            std::chrono::duration_cast<std::chrono::milliseconds>(now - scene.captured_at()).count());
    }

    // Each event's age runs from its own observation, so a retry reports the delay it really had.
    [[nodiscard]] static std::vector<protocol_native::NativeWorldEvent> world_event_packet(const WorldEventDelivery::Prepared& capture) {
        std::vector<protocol_native::NativeWorldEvent> result;
        if (!capture) return result;
        const auto now = core::SnapshotClock::now();
        for (const auto& event : capture->events) {
            if (now < event.observed_at) throw std::invalid_argument{"world event clock moved backwards"};
            result.push_back({event, static_cast<std::uint64_t>(
                std::chrono::duration_cast<std::chrono::milliseconds>(now - event.observed_at).count())});
        }
        return result;
    }

    [[nodiscard]] static std::uint64_t reading_age_ms(const core::ReadingEvent& reading) {
        const auto now = core::SnapshotClock::now();
        if (now < reading.observed_at) throw std::invalid_argument{"reading clock moved backwards"};
        return static_cast<std::uint64_t>(
            std::chrono::duration_cast<std::chrono::milliseconds>(now - reading.observed_at).count());
    }

    [[nodiscard]] static protocol_native::Identity identity(const core::ActorSnapshot& actor) {
        return PlayerDialogue::identity(actor);
    }

    [[nodiscard]] static std::string actor_key(const protocol_native::Identity& actor) {
        return PlayerDialogue::actor_key(actor);
    }

    [[nodiscard]] std::uint64_t request_timeout_ms() const noexcept {
        return static_cast<std::uint64_t>(configuration_.behavior.ai_response_timeout_seconds) * 1000ULL;
    }

    [[nodiscard]] bool submit(Snapshot snapshot, bool initialize_first) {
        const auto target = select_target_(*snapshot);
        const auto deadline = tasks::TaskLanes::Clock::now() +
                              std::chrono::milliseconds{request_timeout_ms() * 2ULL};
        const auto result = network_.try_submit(
            "network", tasks::TaskClass::current_turn, deadline, session_,
            requests_.track_response(
            [this, snapshot = std::move(snapshot), initialize_first, target](const core::CancellationToken& cancellation) {
                if (cancellation.is_cancelled()) {
                    return;
                }
                // Checked immediately before and after each HTTP exchange. A cancelled or terminal task stays
                // silent; a revoked writer also fails initialization but never notifies or configures.
                const auto stopped = [&] {
                    return cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire);
                };
                const auto revoked = [&] {
                    if (save_writer_current()) return false;
                    if (initialize_first) initialization_failed_.store(true, std::memory_order_release);
                    return true;
                };

                try {
                    if (initialize_first) {
                        const auto hmd_fresh = snapshot->hmd_pose_capability(core::SnapshotClock::now()) ==
                                               core::PoseCapability::fresh;
                        std::vector<protocol_native::LoadedPlugin> plugins;
                        plugins.reserve(snapshot->loaded_plugins().size());
                        for (const auto& plugin : snapshot->loaded_plugins()) {
                            plugins.push_back(protocol_native::LoadedPlugin{
                                plugin.name, plugin.form_id_prefix, plugin.light,
                                plugin.compile_index, plugin.small_file_compile_index,
                                plugin.partial_index});
                        }
                        if (stopped() || revoked()) return;
                        const auto outcome = client_.initialize(
                            snapshot->generation().value(), hmd_fresh, plugins, cancellation);
                        if (stopped() || revoked()) return;
                        if (outcome.status != RequestStatus::complete) {
                            notify_("SYNTH server initialization failed: " + outcome.detail);
                            initialization_failed_.store(true, std::memory_order_release);
                            return;
                        }
                        quest_event_ready_.store(quest_events_enabled_ && client_.quest_events_ready(), std::memory_order_release);
                        notify_("SYNTH connected");
                        std::vector<std::string> voice_plugins;
                        for (const auto& plugin : snapshot->loaded_plugins()) voice_plugins.push_back(plugin.name);
                        voice_samples_.configure(std::move(voice_plugins));
                        return;
                    }
                    if (stopped() || revoked()) return;
                    const auto outcome = publish(snapshot, target, cancellation);
                    if (stopped() || revoked()) return;
                    if (outcome.status == RequestStatus::complete) {
                        notify_("SYNTH context updated");
                    } else {
                        notify_("SYNTH context update failed: " + outcome.detail);
                    }
                } catch (const std::exception& error) {
                    // Stale, cancelled or terminal work stays silent; a revoked writer fails only its own init.
                    if (stopped() || revoked()) return;
                    notify_(std::string{"SYNTH session: "} + error.what());
                    if (initialize_first) {
                        initialization_failed_.store(true, std::memory_order_release);
                    }
                }
            }));
        if (result != tasks::SubmitResult::accepted) {
            notify_("SYNTH network queue is full");
            return false;
        }
        return true;
    }

    const config::Config& configuration_;
    SynthClient& client_;
    tasks::TaskLanes& network_;
    DialogueRequests& requests_;
    voice::SampleWorker& voice_samples_;
    QuestEventDelivery& quest_events_;
    const bool quest_events_enabled_;
    const std::atomic_bool& terminal_;
    const std::atomic_bool& runtime_paused_;
    const core::CancellationToken session_;
    SaveCheckpoint checkpoint_;
    std::atomic<std::uint64_t> anchor_acknowledged_generation_{};
    SelectTarget select_target_;
    HydrateSocial hydrate_social_;
    InvalidateResponse invalidate_response_;
    Notify notify_;
    std::atomic_bool initialized_{};
    std::atomic_bool initialization_failed_{};
    std::atomic_bool quest_event_ready_{};
    std::atomic_size_t world_context_tasks_{};
    std::atomic_bool world_context_failure_reported_{};
    std::atomic_uint64_t acknowledged_inventory_frame_{};
    NpcScheduleBook schedules_;
    // Authored AI quest notice ids already seen in this generation and playthrough (at most 64).
    struct QuestNotices { bool started{}; std::uint64_t generation{}; std::string playthrough; std::vector<std::string> seen; };
    std::mutex quest_notices_mutex_;
    QuestNotices quest_notices_;
    [[nodiscard]] std::optional<RequestOutcome> try_reuse_context(
        const core::RuntimeSnapshot& snapshot, std::uint64_t checkpoint_revision,
        std::string_view reuse_fingerprint, const core::CancellationToken& cancellation,
        std::vector<protocol_native::Identity>* published_audience,
        std::vector<protocol_native::Identity>& audience) {
        std::optional<ReusableContext> matched;
        const auto now = core::SnapshotClock::now();
        {
            std::scoped_lock lock{world_context_mutex_};
            if (reusable_context_ &&
                reusable_context_->generation == snapshot.generation().value() &&
                reusable_context_->playthrough_id == snapshot.player().playthrough_id() &&
                reusable_context_->checkpoint_revision == checkpoint_revision &&
                reusable_context_->fingerprint == reuse_fingerprint &&
                now >= reusable_context_->accepted_at &&
                now - reusable_context_->accepted_at <= std::chrono::milliseconds{5000}) {
                matched = reusable_context_;
            }
        }
        if (!matched) return std::nullopt;
        const auto latest = client_.latest_context(snapshot.generation());
        if (!latest || latest->sequence != matched->sequence ||
            latest->context_request_id != matched->context_request_id || !save_writer_current()) {
            return std::nullopt;
        }
        if (published_audience) *published_audience = std::move(audience);
        RequestOutcome reused;
        reused.status = RequestStatus::complete;
        reused.request_id = matched->context_request_id;
        reused.http_status = 200;
        // Empty turn_id so the consuming send_text/send_audio allocates a fresh unique turn_id
        // while retaining the exact accepted Protocol v2 context_sequence.
        reused.context_binding = ContextBinding{
            matched->generation, matched->sequence, cancellation, {}, matched->context_request_id,
            [this, cancellation] { invalidate_response_(cancellation); }};
        return reused;
    }

    struct ReusableContext final {
        std::uint64_t generation{};
        std::uint64_t sequence{};
        std::uint64_t checkpoint_revision{};
        std::string playthrough_id;
        std::string context_request_id;
        std::string fingerprint;
        core::SnapshotClock::time_point accepted_at{};
    };

    [[nodiscard]] static std::string compute_context_fingerprint(
        std::string_view playthrough_id, bool loaded_context,
        const protocol_native::ControlSelection& controls,
        const std::optional<protocol_native::Identity>& target,
        const std::vector<protocol_native::Identity>& audience,
        const std::vector<protocol_native::ActorState>& actor_states,
        const std::optional<protocol_native::WorldState>& world,
        const std::vector<protocol_native::QuestState>& active_quests,
        const std::vector<protocol_native::NearbyItemState>& nearby_items,
        const std::vector<protocol_native::PointOfInterestState>& points_of_interest,
        const std::vector<protocol_native::WayOut>& ways_out,
        const std::optional<protocol_native::Settlements>& settlements,
        const std::optional<protocol_native::MerchantStock>& merchant_stock,
        const std::optional<protocol_native::PowerArmorDetail>& power_armor_detail,
        const std::optional<protocol_native::PlayerStats>& player_stats) {
        std::string buf;
        buf.reserve(2048);
        const auto add_str = [&](std::string_view s) {
            buf.append(s);
            buf.push_back('\x1f');
        };
        const auto add_u64 = [&](std::uint64_t v) {
            buf.append(std::to_string(v));
            buf.push_back('\x1f');
        };
        const auto add_i64 = [&](std::int64_t v) {
            buf.append(std::to_string(v));
            buf.push_back('\x1f');
        };
        const auto add_id = [&](const protocol_native::Identity& id) {
            add_str(id.form_id);
            add_str(id.origin_plugin);
            add_str(id.playthrough_id);
            add_str(id.display_name);
        };
        add_str(playthrough_id);
        add_u64(loaded_context ? 1U : 0U);
        add_str(controls.mode);
        add_u64(static_cast<std::uint64_t>(controls.audience));
        add_u64(controls.private_object ? 1U : 0U);
        add_u64(controls.group_roster_selected ? 1U : 0U);
        if (target) {
            add_u64(1U);
            add_id(*target);
        } else {
            add_u64(0U);
        }
        if (world) {
            add_u64(1U);
            add_str(world->location);
            add_str(world->cell);
            add_str(world->worldspace);
            add_str(world->weather);
            add_u64(world->interior ? 1U : 0U);
            add_u64(world->radstorm ? 1U : 0U);
            if (world->scene) {
                add_u64(world->scene->cell_form_id);
                add_u64(world->scene->worldspace_form_id);
                add_str(world->scene->cell_origin_plugin);
                add_str(world->scene->worldspace_origin_plugin);
            }
            add_u64(world->player_standing.size());
        } else {
            add_u64(0U);
        }
        add_u64(audience.size());
        for (const auto& member : audience) add_id(member);
        add_u64(actor_states.size());
        for (const auto& state : actor_states) {
            add_id(state.actor);
            add_str(state.base_form_id);
            add_str(state.base_origin_plugin);
            add_i64(static_cast<std::int64_t>(state.x / 64.0));
            add_i64(static_cast<std::int64_t>(state.y / 64.0));
            add_i64(static_cast<std::int64_t>(state.z / 64.0));
            add_u64(state.alive ? 1U : 0U);
            add_u64(state.disabled ? 1U : 0U);
            add_u64(state.in_combat ? 1U : 0U);
            add_u64(state.hostile_to_player ? 1U : 0U);
            add_u64(state.sneaking ? 1U : 0U);
            add_i64(static_cast<std::int64_t>(state.health_percent));
            add_u64(state.weapon_drawn ? 1U : 0U);
            add_u64(state.in_power_armor ? 1U : 0U);
            add_u64(state.talking_to_player ? 1U : 0U);
            add_str(state.posture);
            add_str(state.life_state);
            add_u64(state.conversation_held ? 1U : 0U);
            add_u64(state.wait_held.has_value() ? (*state.wait_held ? 2U : 1U) : 0U);
            add_str(state.current_package.form_id);
            add_str(state.current_package.origin_plugin);
            add_str(state.inventory_observation);
            add_u64(state.inventory.size());
            for (const auto& item : state.inventory) {
                add_str(item.form_id);
                add_str(item.origin_plugin);
                add_i64(item.count);
                add_u64(item.equipped ? 1U : 0U);
                add_u64(item.mod_form_ids.size());
                for (const auto& mod : item.mod_form_ids) add_str(mod);
            }
            if (state.combat_target && state.combat_target->actor) {
                add_id(*state.combat_target->actor);
            }
        }
        add_u64(active_quests.size());
        for (const auto& quest : active_quests) {
            add_str(quest.form_id);
            add_str(quest.origin_plugin);
            add_u64(quest.current_stage);
            add_u64(quest.active_objectives);
            add_u64(quest.tracked.has_value() ? (*quest.tracked ? 2U : 1U) : 0U);
            add_u64(quest.objectives.size());
        }
        add_u64(nearby_items.size());
        for (const auto& item : nearby_items) {
            add_str(item.reference_id);
            add_i64(item.count);
            add_u64(item.held ? 1U : 0U);
            add_u64(item.looking_at ? 1U : 0U);
        }
        add_u64(points_of_interest.size());
        for (const auto& poi : points_of_interest) {
            add_str(poi.reference_id);
            add_u64(poi.locked ? 1U : 0U);
            add_u64(poi.looking_at ? 1U : 0U);
        }
        add_u64(ways_out.size());
        for (const auto& way : ways_out) add_str(way.name);
        add_u64(settlements ? settlements->owned.size() + (settlements->current ? 1000U : 0U) : 0U);
        add_u64(merchant_stock ? merchant_stock->caps + merchant_stock->items.size() * 1000000U : 0U);
        add_u64(power_armor_detail ? static_cast<std::uint64_t>(power_armor_detail->equipped_pieces) +
            power_armor_detail->broken_pieces.size() * 16U + power_armor_detail->damaged_pieces.size() * 256U : 0U);
        add_u64(player_stats ? player_stats->counters.size() : 0U);
        const auto* raw = reinterpret_cast<const std::byte*>(buf.data());
        return media_fetch::sha256_hex(media_fetch::Bytes{raw, raw + buf.size()});
    }

    std::mutex world_context_mutex_;
    std::optional<context::WorldObservation> acknowledged_world_context_;
    std::optional<context::QuestObservation> acknowledged_quest_context_;
    std::uint64_t acknowledged_quest_sequence_{};
    std::string acknowledged_quest_player_;
    std::uint64_t acknowledged_world_frame_{};
    std::uint64_t acknowledged_world_generation_{};
    std::optional<ReusableContext> reusable_context_;
    mutable std::mutex whisper_contexts_mutex_;
    std::vector<WhisperContextEntry> whisper_contexts_;
    mutable std::mutex public_object_npcs_mutex_;
    PublicObjectNpcs public_object_npcs_;
    ObjectTargetPresent object_target_present_;
    WaysOutProvider ways_out_provider_;
    SettlementsProvider settlements_provider_;
    MerchantStockProvider merchant_stock_provider_;
    PowerArmorDetailProvider power_armor_detail_provider_;
    PlayerStatsProvider player_stats_provider_;
};

}  // namespace synth::client
