#pragma once

#include "client/menu_panels.hpp"
#include "features/plugins/PluginSettingsClient.h"
#include "features/plugins/PluginSync.h"
#include "features/speech/AuthoredDubs.h"
#include "features/bgl/BglPage.h"
#include "features/narrator/MenuNarrator.h"

#include "client/actor_state_combat.hpp"

#include "audio/dialogue_audio.hpp"
#include "audio/native_playback.hpp"
#include "client/synth_client.hpp"
#if !defined(SYNTH_WITH_F4SEVR)
#include "features/books/PhysicalDiaries.h"
#include "features/settings/StarBridge.h"
#else
#include "features/settings/McmSettings.h"
#endif
#include "features/settings/NativeGlobals.h"
#include "features/settings/NativeNpcEditor.h"
#include "features/settings/NativeProfiles.h"
#include "net/http.hpp"
#include "features/speech/FillerAdmission.h"
#include "client/speech_receipts.hpp"
#include "client/ambient_exchange.hpp"
#include "core/DefaultIni.h"
#include "core/menu_bridge.hpp"
#include "client/automatic_activation.hpp"
#include "client/activation_triggers.hpp"
#include "client/speech_delivery.hpp"
#include "client/speech_facing_binding.hpp"
#include "client/conversation_holds.hpp"
#include "client/player_dialogue.hpp"
#include "client/dialogue_requests.hpp"
#include "client/context_publication.hpp"
#include "client/action_execution.hpp"
#include "client/automation_rpc.hpp"
#include "client/social_task_execution.hpp"
#include "client/rechat_continuation.hpp"
#include "client/quest_event_delivery.hpp"
#include "client/observed_event_delivery.hpp"
#include "client/diary_requests.hpp"
#include "client/location_catalog_sync.hpp"
#include "client/item_description_sync.hpp"
#include "client/player_menu_voice.hpp"
#include "client/silent_line_voice.hpp"
#include "client/spectator_sync.hpp"
#include "features/director/DirectorSceneRequest.h"
#include "client/visual_capture.hpp"
#include "client/npc_view.hpp"
#include "client/npc_vision.hpp"
#include "client/place_vision.hpp"
#include "client/auto_portraits.hpp"
#include "client/isolated_portrait.hpp"
#include "features/speech/VoiceMuteHold.h"
#include "client/server_control.hpp"
#include "client/private_narrator.hpp"
#include "client/readable_notes.hpp"
#include "client/hypnosis_command.hpp"
#include "client/named_place_command.hpp"
#include "client/object_npcs.hpp"
#include "client/player_attention.hpp"
#include "features/chat/ChatPanel.h"
#include "features/narrator/NarratorTriggers.h"
#include "features/saves/RollbackPrompt.h"
#include "features/utilities/InitializeSynth.h"
#include "features/utilities/CustomLocation.h"
#include "net/winhttp_notify_transport.hpp"
#include "net/winhttp_transport.hpp"
#include "core/config.hpp"
#include "core/companion_combat_comment.hpp"
#include "core/snapshot.hpp"
#include "core/save_context.hpp"
#include "core/vr_native_context.hpp"
#include "integration/external_requests.hpp"
#include "integration/prompt_target.hpp"
#include "fallout/game_thread_dispatcher.hpp"
#include "net/game_rpc_reads.hpp"
#include "net/position_snapshot.hpp"
#include "targeting/targeting.hpp"
#include "core/task_lanes.hpp"
#include "voice/voice_sample_worker.hpp"

#include <atomic>
#include <algorithm>
#include <functional>
#include <future>
#include <chrono>
#include <charconv>
#include <condition_variable>
#include <cmath>
#include <deque>
#include <filesystem>
#include <memory>
#include <mutex>
#include <optional>
#include <ranges>
#include <string>
#include <string_view>
#include <thread>
#include <unordered_map>
#include <unordered_set>
#include <utility>
#include <vector>
#include <shellapi.h>

namespace synth::client {

// Flat companion read-aloud continuation (server ReadingManager). The network thread notes each response's last NPC
// caption and arms it when that response ends with status companion_reading_passage, detail "continue". The game
// thread asks for the next passage once that caption was delivered (audio completed or shown in full); a cut-off,
// cancelled, replaced-generation or stale caption drops it. Leaf mutex: nothing else is locked under it.
class ReadingContinuation final {
public:
    using Caption = presentation::DialogueCaptions::Caption;

    void note_line(const protocol_native::Line& line, const protocol_native::Identity& speaker, Caption caption) {
        if (!caption) return;
        std::scoped_lock lock{mutex_};
        std::erase_if(recent_, [&](const Noted& value) { return value.request_id == line.request_id; });
        if (recent_.size() >= 4) recent_.erase(recent_.begin());
        recent_.push_back({line.generation, line.request_id, speaker, std::move(caption)});
    }

    void arm(const protocol_native::Line& status_line) {
        std::scoped_lock lock{mutex_};
        const auto found = std::ranges::find_if(recent_, [&](const Noted& value) {
            return value.generation == status_line.generation && value.request_id == status_line.request_id; });
        if (found == recent_.end()) return;
        pending_ = Pending{*found, core::SnapshotClock::now() + std::chrono::minutes{3}};
        recent_.erase(found);
    }

    // The reader to continue with once the armed caption was delivered; nullopt while it plays or after a drop.
    [[nodiscard]] std::optional<protocol_native::Identity> due(std::uint64_t generation, core::SnapshotClock::time_point now) {
        std::scoped_lock lock{mutex_};
        if (!pending_) return std::nullopt;
        const auto& caption = *pending_->noted.caption;
        const auto state = caption.delivery->load(std::memory_order_acquire);
        if (pending_->noted.generation != generation || caption.cancellation.is_cancelled() || caption.scene_rejected() ||
            state == presentation::DialogueDelivery::discarded || now > pending_->expires) {
            pending_.reset();
            return std::nullopt;
        }
        if (!caption.delivered()) return std::nullopt;
        return pending_->noted.speaker;
    }

    void clear() noexcept {
        std::scoped_lock lock{mutex_};
        pending_.reset();
        recent_.clear();
    }

private:
    struct Noted final {
        std::uint64_t generation{};
        std::string request_id;
        protocol_native::Identity speaker;
        Caption caption;
    };
    struct Pending final {
        Noted noted;
        core::SnapshotClock::time_point expires;
    };
    std::mutex mutex_;
    std::vector<Noted> recent_;
    std::optional<Pending> pending_;
};

// Composition root for one runtime session: constructs the feature owners in dependency order, fans
// out the ordered game-thread pump and lifecycle (Stop, combat interrupt, turn replacement, hard
// halt, retirement), forwards the stable flat/VR entry API and routes response lines and rejected
// presentation between owners. It keeps only cross-feature admission and priority checks plus the
// shared flags, lanes and notification queue; feature state lives in the owners declared below.
class PluginSession final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using ActorEnricher = ObservedEventDelivery::ActorEnricher;

    using PerformerRoleProbe = RechatContinuation::PerformerRoleProbe;

    // Installed on the game thread when the coordinator-created session is adopted.
    void set_actor_enricher(ActorEnricher enrich) { observations_.set_actor_enricher(std::move(enrich)); }
    void set_object_npc_created_hook(ObjectNpcs::CreatedHook hook) { object_npcs_.set_created_hook(std::move(hook)); }
    void set_ways_out_provider(ContextPublication::WaysOutProvider provider) {
        context_.set_ways_out_provider(std::move(provider));
    }
    void set_settlements_provider(ContextPublication::SettlementsProvider provider) {
        context_.set_settlements_provider(std::move(provider));
    }
    void set_merchant_stock_provider(ContextPublication::MerchantStockProvider provider) {
        context_.set_merchant_stock_provider(std::move(provider));
    }
    void set_power_armor_detail_provider(ContextPublication::PowerArmorDetailProvider provider) {
        context_.set_power_armor_detail_provider(std::move(provider));
    }
    void set_player_stats_provider(ContextPublication::PlayerStatsProvider provider) {
        context_.set_player_stats_provider(std::move(provider));
    }

    // Return greetings queue (game thread): queued when an NPC returns after separation and drained
    // once LOS, distance, idle state and load grace permit.
    [[nodiscard]] bool enqueue_return_greeting(
        protocol_native::Identity actor, std::uint64_t generation,
        core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        return activation_.enqueue_return_greeting(std::move(actor), generation, now);
    }
    std::vector<ReturnGreetingQueue::ExpiredGreeting> clear_return_greetings_for_dialogue() {
        return activation_.clear_return_greetings_for_dialogue();
    }
    template <class PlayerSeesFn = std::function<bool(const core::ActorSnapshot&)>>
    std::vector<ReturnGreetingQueue::ExpiredGreeting> poll_return_greetings(
        Snapshot snapshot, core::SnapshotClock::time_point now, bool game_busy,
        PlayerSeesFn&& player_sees_actor = [](const core::ActorSnapshot&) { return false; }) {
        return activation_.poll_return_greetings(
            std::move(snapshot), now, game_busy, std::forward<PlayerSeesFn>(player_sees_actor));
    }
    [[nodiscard]] std::size_t pending_return_greetings() { return activation_.pending_return_greetings(); }

    void set_performer_role_probe(PerformerRoleProbe probe) {
        performer_role_probe_ = probe;
        rechat_.set_performer_role_probe(std::move(probe));
    }

    PluginSession(config::Config configuration,
                  core::RuntimeVariant variant,
                  std::string runtime_version,
                  runtime::GameThreadDispatcher& dispatcher,
                  core::RuntimeGeneration generation,
                  core::SaveContextStore* save_context = nullptr,
                  core::SaveContextStore::Binding save_binding = {}, bool rest_events_available = false,
                  bool quest_events_available = false, bool actor_events_available = false,
                  bool observed_dialogue_available = false, bool orders_available = false,
                  bool reading_events_available = false, bool location_catalog_available = false,
                  bool world_events_available = false, bool readable_notes_available = false,
                  bool vr_equipment = false, bool vr_exchange = false, bool vr_wait = false,
                  bool vr_npc_actions = false, bool vr_combat_awareness = false,
                  std::unique_ptr<IHttpTransport> custom_transport = nullptr)
        : dispatcher_{dispatcher},
          filler_variant_{variant},
          configuration_{std::move(configuration)},
          owned_transport_{custom_transport
                               ? std::move(custom_transport)
                               : std::make_unique<WinHttpTransport>(configuration_.server.base_url,
                                                                    configuration_.server.connect_timeout_ms)},
          transport_{*owned_transport_},
          client_{transport_,
                  SessionOptions{
                      .runtime_session_id = make_runtime_session_id(variant) +
                          (save_binding.stamp && save_binding.loaded_context
                               ? ":save:" + core::uuid_text(*save_binding.stamp) : std::string{}),
                      .runtime_variant = variant == core::RuntimeVariant::vr ? "vr" : "flat",
                      .client_version = "1.0.0",
                      .runtime_version = std::move(runtime_version),
                      .locale = "en-US",
                      .capabilities = ContextPublication::capabilities(variant, rest_events_available, quest_events_available, actor_events_available,
                          configuration_.behavior.companion_combat_comments, observed_dialogue_available, orders_available,
                          trade::prompt().installed(),
                          reading_events_available,
                          variant == core::RuntimeVariant::vr
                              ? (location_catalog_available && configuration_.vr_context.location_catalog &&
                                 core::vr_native_context::location_catalog.load())
                              : location_catalog_available,
                          configuration_.server.wake_channel, configuration_.server.game_rpc,
                          configuration_.server.message_queue, true, actions::confirm::prompt().installed(), world_events_available,
                          readable_notes_available, !PluginActions::get().declarations().empty(), transport_.supports_direct_menu(),
                          FillerAdmission::available(variant), configuration_.audio.speech_gestures,
                          configuration_.behavior.use_pipvision,
                          configuration_.behavior.name_addressing,
                          configuration_.behavior.background_places,
                          ContextPublication::capabilities_max_for(configuration_.server.base_url),
                          configuration_.audio.drunk_stumbles, vr_equipment, vr_exchange, vr_wait, vr_npc_actions,
                          configuration_.vr_context.reading_text && core::vr_native_context::book_text.load(),
                          configuration_.vr_context.save_rollback && core::vr_native_context::message_box.load(),
                          vr_combat_awareness && configuration_.vr_context.combat_awareness,
                          configuration_.behavior.background_npcs, configuration_.behavior.npc_views,
                          configuration_.vr_context.detail_events && core::vr_native_context::detail_events.load(),
                          configuration_.vr_frik.enabled && core::vr_native_context::frik_present.load(),
                          core::vr_native_context::bring_npc.load(),
                          configuration_.vr_context.drunk_stumble && core::vr_native_context::drunk_stumble.load(),
                          configuration_.vr_context.quest_reactions,
                          configuration_.vr_context.hypnosis,
                          configuration_.vr_context.detail_events && core::vr_native_context::detail_events.load(),
                          configuration_.vr_context.location_catalog && core::vr_native_context::location_catalog.load(),
                          core::vr_native_context::object_npcs.load(), true),
                      .request_timeout_ms = SynthClient::effective_llm_reply_timeout_ms(
                          configuration_.behavior.ai_response_timeout_seconds * 1000U),
                      .maximum_response_bytes = configuration_.limits.max_response_bytes,
                      .protocol_version = 2,
                      .notify_wake_changed = [this](std::uint16_t port) { on_notify_wake(port); },
                      .rpc_game_changed = [this](const std::string& token) { on_rpc_game(token); },
                      .spectator_changed = [this](std::uint64_t generation, std::optional<protocol_native::SpectatorGrant> grant) {
                          spectator_.grant(generation, std::move(grant));
                      },
                      .capabilities_max_changed = [this](std::size_t limit) {
                          ContextPublication::remember_capabilities_max(configuration_.server.base_url, limit);
                      },
                      .deactivated_actors_synced = [this](std::uint64_t gen, const std::string& playthrough_id,
                                                          std::vector<protocol_native::Identity> actors) {
                          activation_.sync_deactivated_actors(gen, playthrough_id, actors);
                          for (const auto& actor : actors) rechat_.forget(actor_key(actor));
                      },
                      .begin_reply = [this](const core::CancellationToken& owner) { return spectator_.begin_reply(owner); },
                      .submit_filler = [this](std::shared_ptr<FillerTurn> turn) {
                          if (FillerAdmission::available(filler_variant_)) speech_.submit_filler(std::move(turn));
                          else turn->cancel();
                      },
                      .acknowledgements_due = [this] { schedule_acknowledgement_flush(); },
                  }},
          cancellation_{generation},
          recent_owner_{std::in_place, cancellation_.token()},
          network_({tasks::LaneConfig{"network", configuration_.limits.max_pending_requests, 1, 3}},
                   3, [] { return tasks::TaskLanes::Clock::now(); }, 1),
          quest_events_{generation},
          dialogue_{configuration_, client_, control_, cancellation_.token(), trace_,
                    [this](std::string message) { push_notification(std::move(message)); }},
          requests_{{client_, network_, terminal_, conversation_holds_,
                     [this](const Snapshot& snapshot, const std::optional<protocol_native::Identity>& target,
                            core::CancellationToken cancellation, const protocol_native::ControlSelection& controls) {
                         return publish_snapshot(snapshot, target, std::move(cancellation), nullptr, {}, {}, {}, controls);
                     },
                     [this](const protocol_native::Line& line, const Snapshot& snapshot,
                            const core::CancellationToken& cancellation) { handle_line(line, snapshot, cancellation); },
                     [this](const RequestOutcome& outcome) {
                         // A failed player request never gets its reply: the addressed NPC stops looking.
                         // A cancelled request is covered by its turn token and must not clear a newer turn's slot.
                         if (outcome.status != RequestStatus::complete && outcome.status != RequestStatus::cancelled) {
                             attention_.clear();
                             clear_pre_reply_voice_holds();
                         }
                         return social_.notify_input(outcome);
                     },
                     [this](std::string message) { push_notification(std::move(message)); },
                     // Enrolled reply lines raise no emission frontier, so a dispatched input raises its own under the
                     // session token: the server may have stored it even if its turn later failed or was cancelled.
                     [this](const RequestOutcome& outcome) {
                         if (!client_.delivery_receipts_ready()) return;
                         if (const auto possible = possible_input_history_generation(outcome))
                             context_.note_possible_input_history(*possible, cancellation_.token());
                     },
                     [this](const protocol_native::Identity& target) { return probe_performer_role(target); }}},
          speech_{configuration_, {client_, network_, cancellation_.token(), terminal_, trace_,
                                   [this](std::string message) { push_notification(std::move(message)); },
                                   // Invoked only by network-lane receipt drains, which the destructor joins first.
                                   [this](std::uint64_t generation, const core::CancellationToken& cancellation) {
                                       context_.note_heard_receipt(generation, cancellation);
                                   }}},
          voice_samples_{configuration_.server.base_url, configuration_.server.connect_timeout_ms,
                         cancellation_.token(), client_.runtime_session_id()},
          context_{{configuration_, client_, network_, requests_, voice_samples_, quest_events_,
                    ObservedEventDelivery::quest_events_enabled(variant, quest_events_available),
                    terminal_, runtime_paused_, cancellation_.token(), save_context, std::move(save_binding),
                    [this](const core::RuntimeSnapshot& snapshot) {
                        const auto selected = dialogue_.selected_target(snapshot, false);
                        return selected ? std::optional{identity(*selected)} : std::nullopt;
                    },
                    [this](const RequestOutcome& outcome, const core::RuntimeSnapshot& snapshot) {
                        social_.hydrate(outcome, snapshot);
                    },
                    [this](core::CancellationToken cancellation) { invalidate_response(std::move(cancellation)); },
                    [this](std::string message) { push_notification(std::move(message)); }}},
          narrator_{{client_, network_, requests_, terminal_, cancellation_.token(),
                     [this](const Snapshot& snapshot, core::CancellationToken token) {
                         return publish_snapshot(snapshot, std::nullopt, std::move(token));
                     },
                     [this](const protocol_native::Line& line, const protocol_native::Dialogue& dialogue,
                            const Snapshot& snapshot, const core::CancellationToken& token, PrivateNarrator::TerminalHook hook) {
                         if (token.is_cancelled() || terminal_.load()) return;
                         const auto caption = speech_.make_caption(line, dialogue, token, snapshot, false,
                                                                  conversation_holds_, std::nullopt, std::move(hook));
                         speech_.deliver(line, dialogue, snapshot, token, caption);
                     },
                     [this](std::uint64_t generation, const core::CancellationToken& token) {
                         context_.note_private_narrator(generation, token);
                     },
                     [this](std::string message) { push_notification(std::move(message)); },
                     configuration_.behavior.ai_response_timeout_seconds * 1000U,
                     [this](const protocol_native::Line& line, const Snapshot& snapshot, const core::CancellationToken& token) {
                         const auto* action = std::get_if<protocol_native::Action>(&line.payload);
                         if (!action || token.is_cancelled() || terminal_.load()) return;
                         conversation_holds_.suspend(token);
                         actions_.enqueue(*action, snapshot, ContextBinding{line.generation, line.context_sequence, token, line.turn_id, {}, {}});
                     }}},
          social_{{configuration_, client_, network_, requests_, context_, terminal_, cancellation_.token(),
                   [this] {
                       return runtime_paused() || composing_.load(std::memory_order_acquire) || dialogue_.recording() ||
                           actions_.active() != 0 || speech_.jobs_active() || !speech_.playback_idle() || !speech_.captions_idle();
                   },
                   [this](const protocol_native::Line& line, const Snapshot& snapshot,
                          const core::CancellationToken& cancellation, bool allow_followup) {
                       handle_line(line, snapshot, cancellation, allow_followup);
                   },
                   [this](std::string message) { push_notification(std::move(message)); }}},
          actions_{{configuration_, client_, network_, dispatcher_, dialogue_, context_, terminal_, cancellation_.token(),
                    [this](const protocol_native::Line& line, const Snapshot& snapshot,
                           const core::CancellationToken& cancellation) { handle_line(line, snapshot, cancellation); },
                    [this](const protocol_native::Identity& actor) { end_conversation(actor); },
                    [this](const protocol_native::Identity& actor, runtime::IFalloutRuntime& runtime) {
                        return social_.release_for_action(actor, runtime);
                    },
                    [this](std::string message) { push_notification(std::move(message)); },
                    // Use PipVision: freeze on the game thread from the action pump, describe on the action worker.
                    [this](const protocol_native::Action& action, const Snapshot& issued, runtime::IFalloutRuntime& runtime,
                           std::string& refusal) -> std::shared_ptr<void> {
                        auto fresh = runtime.capture_snapshot(core::SnapshotClock::now(), runtime::RuntimeCapturePurpose::dialogue);
                        auto capture = vision_.begin_action(std::move(fresh), issued ? issued->generation() : core::RuntimeGeneration{},
                                                            action.actor, menu_open_.load(std::memory_order_acquire));
                        if (auto* reason = std::get_if<std::string>(&capture)) {
                            refusal = std::move(*reason);
                            return nullptr;
                        }
                        return std::make_shared<VisualCapture::ActionCapture>(std::move(std::get<VisualCapture::ActionCapture>(capture)));
                    },
                    [this](const std::shared_ptr<void>& capture, const protocol_native::Action& action,
                           const core::CancellationToken& cancellation) {
                        return vision_.describe_action(*std::static_pointer_cast<VisualCapture::ActionCapture>(capture),
                                                       action.action_id, cancellation);
                    },
                    [this](Snapshot scene, core::WorldEvent event) {
                        (void)observations_.observe_world_events(std::move(scene), {std::move(event)});
                    }}},
          rechat_{{configuration_, client_, network_, requests_, speech_, context_, social_, actions_, dialogue_,
                   conversation_holds_, *trace_, terminal_, runtime_paused_,
                   [this](const protocol_native::Line& line, const Snapshot& snapshot, const core::CancellationToken& cancellation,
                          bool allow_followup, const std::shared_ptr<RechatPrefetch>& prefetch) {
                       handle_line(line, snapshot, cancellation, allow_followup, prefetch);
                   },
                   [this](std::string message) { push_notification(std::move(message)); }}},
          observations_{{configuration_, client_, network_, context_, quest_events_, terminal_, runtime_paused_, cancellation_.token(),
                         variant, quest_events_available, actor_events_available, observed_dialogue_available,
                         reading_events_available, world_events_available,
                         [this] {
                             return dialogue_.recording() || requests_.responses() != 0 || actions_.active() != 0 ||
                                 speech_.jobs_active() || !speech_.playback_idle();
                         },
                         [this] { return current_turn_token(); },
                         [this](std::string message) { push_notification(std::move(message)); }}},
          activation_{{configuration_, client_, network_, requests_, context_, dialogue_, observations_,
                       terminal_, runtime_paused_, composing_, cancellation_.token(),
                       [this] { return server_control_.ambient_mode_ready(); },
                       [this](const protocol_native::Line& line, const Snapshot& snapshot,
                              const core::CancellationToken& cancellation, bool allow_followup, bool combat_bark,
                              std::optional<core::SnapshotClock::time_point> companion_start_by) {
                           handle_line(line, snapshot, cancellation, allow_followup, {}, combat_bark, companion_start_by);
                       },
                       [this](std::string message) { push_notification(std::move(message)); },
                       [this](const std::string& key) {
                           rechat_.forget(key);
                           reading_.clear();
                       },
                       [this](const protocol_native::Identity& actor) {
                           on_npc_activated(actor);
                       }}},
          diary_{{configuration_, client_, network_, context_, terminal_, runtime_paused_, halting_, cancellation_.token(),
                  // VR passes its observer quest's rest edges here; flat its native rest hooks.
                  rest_events_available,
                  [this](std::string message) { push_notification(std::move(message)); }}},
          vision_{{configuration_, client_, network_, requests_, context_, dialogue_, observations_,
                   terminal_, runtime_paused_, halting_, cancellation_.token(),
                   [this](const protocol_native::Line& line, const Snapshot& snapshot,
                          const core::CancellationToken& cancellation) { handle_line(line, snapshot, cancellation); },
                   [this](std::string message) { push_notification(std::move(message)); }}} {
        dialogue_.set_deactivated_predicate([this](const std::string& key) { return activation_.is_deactivated(key); });
        // Pre-warm XAudio2 off the game thread at session start so the first spoken line has 0ms init lag.
        speech_.warm_engine();
        if (variant == core::RuntimeVariant::flat && configuration_.audio.authored_dubs) {
            dubs_.load("Data/F4SE/Plugins/SYNTH/Dubs", generation.value());
            if (dubs_.enabled()) speech_.prepare_dubs();
        }
        portrait_applied_session_ = client_.runtime_session_id();
        portrait_applied_generation_ = generation.value();
        portraits_.set_session(portrait_applied_session_);
        portraits_.enable(variant == core::RuntimeVariant::flat && configuration_.behavior.auto_portraits);
        conversation_holds_.set_post_speech_release(std::chrono::seconds{configuration_.audio.head_tracking_release_seconds});
        dialogue_.route_object_npcs({
            [this](const core::RuntimeSnapshot& snapshot, bool* is_private) {
                return object_npcs_.aimed(snapshot, is_private);
            },
            [this](const core::RuntimeSnapshot& snapshot, const context::ActorIdentity& identity,
                   bool* is_private, double max_range) {
                return object_npcs_.locate(snapshot, identity, is_private, max_range);
            },
            [this](const protocol_native::Identity& actor) { return object_npcs_.is_private_actor(actor); },
            [this](const core::RuntimeSnapshot& snapshot, bool* is_private) {
                return object_npcs_.carried(snapshot, is_private);
            },
            [this](const core::RuntimeSnapshot& snapshot, double radius, bool include_private) {
                std::vector<PlayerDialogue::ObjectChoice> choices;
                for (auto& present : object_npcs_.around(snapshot, radius, include_private)) {
                    choices.push_back({std::move(present.target), present.base_form_id,
                                       present.binding.base_plugin, present.is_private, present.held});
                }
                return choices;
            },
            [this](const core::RuntimeSnapshot& snapshot, double radius, bool* is_private) {
                return object_npcs_.nearest(snapshot, radius, is_private);
            }});
        speech_.set_object_speaker_resolver(
            [this](const core::RuntimeSnapshot& snapshot, const protocol_native::Identity& actor)
                -> std::optional<SpeechDelivery::ObjectSpeakerLocation> {
                const auto presence = object_npcs_.find_speaker(snapshot, actor);
                if (!presence) return std::nullopt;
                return SpeechDelivery::ObjectSpeakerLocation{
                    presence->speaker_form_id, presence->location_form_id,
                    presence->target.position(), presence->carried, true};
            });
        speech_.set_object_line_ended_hook([this](std::uint32_t speaker_form_id) {
            object_npcs_.on_line_ended(speaker_form_id);
        });
        rechat_.set_object_npc_resolver(
            [this](const core::RuntimeSnapshot& snapshot, const protocol_native::Identity& actor)
                -> std::optional<RechatContinuation::ObjectRechatParticipant> {
                const auto presence = object_npcs_.public_rechat_speaker(snapshot, actor);
                if (!presence || presence->is_private) return std::nullopt;
                return RechatContinuation::ObjectRechatParticipant{
                    presence->speaker_form_id, presence->base_form_id, presence->location_form_id,
                    presence->wire_identity.origin_plugin, presence->binding.base_plugin,
                    presence->wire_identity.playthrough_id, presence->name, false};
            });
        context_.set_public_object_npcs(
            [this](const core::RuntimeSnapshot& snapshot, double radius) {
                std::vector<protocol_native::Identity> witnesses;
                for (auto& present : object_npcs_.around(snapshot, radius, false)) {
                    if (!present.is_private) witnesses.push_back(std::move(present.wire_identity));
                }
                return witnesses;
            });
        context_.set_object_target_present(
            [this](const core::RuntimeSnapshot& snapshot, const protocol_native::Identity& actor) {
                return object_npcs_.find_speaker(snapshot, actor).has_value();
            });
        object_npcs_.set_cancel_reply_hook([this](std::uint32_t speaker_form_id) {
            speech_.stop_object_speaker(speaker_form_id);
            (void)rechat_.on_object_changed(speaker_form_id, 0);
        });
    }

    PluginSession(const PluginSession&) = delete;
    PluginSession& operator=(const PluginSession&) = delete;

    ~PluginSession() {
        auto_isolated_portrait_.reset();
        auto_portrait_pending_.reset();
        rpc_reads_stopping_.store(true, std::memory_order_release); // A game read waiting on the channel thread gives up at once.
        notify_channel_.shutdown();
        request_stop();
        transport_.cancel_all();
        network_.shutdown(tasks::ShutdownMode::cancel_pending);
        locations_.shutdown(tasks::ShutdownMode::cancel_pending);
        items_.shutdown(tasks::ShutdownMode::cancel_pending);
        menu_voice_lane_.shutdown(tasks::ShutdownMode::cancel_pending);
        silent_line_lane_.shutdown(tasks::ShutdownMode::cancel_pending);
        speech_.join_jobs();
        control_.shutdown(tasks::ShutdownMode::cancel_pending);
        speech_.halt_playback();
    }

    // Called by SynthClient after an init, before on_notify_wake: binds game RPC to the channel with the granted token, or unbinds it.
    // Flat and VR answer the same read-only methods (net/game_rpc_reads.hpp): game reads run on the game thread through
    // the dispatcher and wait at most the request's deadline; game.state reads the last frame's probe without waiting.
    void on_rpc_game(const std::string& token) {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR) && defined(SYNTH_FLAT_POSITION_FIXTURE) && SYNTH_FLAT_POSITION_FIXTURE == 1
        // Revoke queued work before joining the previous channel, even for a reused token.
        const auto binding = ++snapshot_binding_;
        notify_channel_.set_rpc(std::nullopt);
#endif
        if (token.empty() || !configuration_.server.wake_channel || !configuration_.server.game_rpc) {
            rpc_spawn_offered_.store(false, std::memory_order_release);
            notify_channel_.set_rpc(std::nullopt);
            return;
        }
        const auto variant = client_.runtime_variant() == "vr" ? core::RuntimeVariant::vr : core::RuntimeVariant::flat;
        auto reader = transport::dispatched_game_reader(
            dispatcher_, [this] { return cancellation_.token().generation(); },
            [this] {
                return rpc_reads_stopping_.load(std::memory_order_acquire) || terminal_.load(std::memory_order_acquire) ||
                       cancellation_.token().is_cancelled();
            },
            variant);
        // Background Life positions (actors.positions) need the flat reader, and its courier (bgl.letter.deliver) the flat message
        // box; VR offers neither.
        transport::PositionsReader positions;
        // The NPC editor's moves and lines (npc.travel, npc.say) are flat only as well.
        transport::NpcTravelStarter travel;
        transport::NpcSayer say;
        // So is the imported gesture check (gesture.check).
        transport::GestureChecker gestures;
        transport::CharacterSpawner spawn;
        // And the server automations' orders, state read and narrator lines (npc.order, automation.state, narrator.cue).
        transport::RpcMethodTable::Method order;
        transport::RpcMethodTable::Method automation;
        transport::RpcMethodTable::Method cue;
#if !defined(SYNTH_WITH_F4SEVR)
        transport::BglEncounterRunner encounters;
#endif
        if (variant == core::RuntimeVariant::flat) {
            const auto stopping = [this] {
                return rpc_reads_stopping_.load(std::memory_order_acquire) || terminal_.load(std::memory_order_acquire) ||
                       cancellation_.token().is_cancelled();
            };
            const auto generation = [this] { return cancellation_.token().generation(); };
            positions = transport::dispatched_positions_reader(dispatcher_, generation, stopping);
            travel = transport::dispatched_npc_travel(dispatcher_, generation, stopping);
            say = transport::dispatched_npc_say(dispatcher_, generation, stopping);
            gestures = transport::dispatched_gesture_check(dispatcher_, generation, stopping);
            spawn = transport::dispatched_character_spawn(dispatcher_, generation, stopping);
#if !defined(SYNTH_WITH_F4SEVR)
            encounters = transport::dispatched_bgl_encounters(dispatcher_, generation, stopping);
#endif
            const AutomationRpcSources sources{dispatcher_, automation_orders_, client_.runtime_session_id(),
                [this] { return cancellation_.token(); }, [this] { return wait_action_lifetime(); }, stopping,
                [this] { return configuration_.behavior.companion_orders; },
                [this](const std::string& id) { return narrator_.can_speak() && narrator_cues_.add(id, cancellation_.token().generation()); }};
            order = automation_order_method(sources);
            automation = automation_state_method(sources);
            cue = automation_cue_method(sources);
        }
        rpc_spawn_offered_.store(static_cast<bool>(spawn), std::memory_order_release);
        const bool perception_offered = variant == core::RuntimeVariant::flat ||
            (configuration_.vr_context.perception_scan &&
             core::vr_native_context::perception_scan.load(std::memory_order_acquire));
        notify_channel_.set_rpc(transport::RpcBinding{client_.runtime_session_id(), token,
            transport::game_rpc_methods({client_.client_version(), client_.runtime_variant(), client_.runtime_version()},
                                        {client_.runtime_session_id(), std::move(reader), &game_state_,
                                         [this] { return client_.quest_tracking_ready(); },
                                         perception_offered, std::move(positions),
                                         variant == core::RuntimeVariant::flat, std::move(travel), std::move(say),
                                         std::move(gestures),
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR) && defined(SYNTH_FLAT_POSITION_FIXTURE) && SYNTH_FLAT_POSITION_FIXTURE == 1
                                         [this, binding](const json::Value& params, std::chrono::milliseconds deadline) {
                                             return position_snapshot(params, deadline, binding);
                                         },
#endif
                                         std::move(spawn), std::move(order), std::move(automation), std::move(cue)
#if !defined(SYNTH_WITH_F4SEVR)
                                         , std::move(encounters)
#endif
                                        })
                .handler()});
    }

    // Game thread, once per plugin frame: what game.state reports to the server (menu mode and this session's own pause).
    void observe_game_frame(bool menu_open) noexcept {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
        if (const auto* ui = RE::UI::GetSingleton()) {
            const bool looks_open = ui->GetMenuOpen("LooksMenu");
            if (looks_menu_was_open_ && !looks_open) {
                on_face_changed();
            }
            looks_menu_was_open_ = looks_open;
        }
#endif
        menu_open_.store(menu_open, std::memory_order_release);
        game_state_.observe_frame(transport::GameStateProbe::Clock::now(), menu_open, runtime_paused());
    }

    // Called by SynthClient with the acknowledged port after an init, and with 0 when the session has none.
    void on_notify_wake(std::uint16_t port) {
        if (port == 0 || !configuration_.server.wake_channel || terminal_.load(std::memory_order_acquire)) {
            notify_channel_.stop();
            return;
        }
        try {
            notify_channel_.start(config::detail::parse_url(configuration_.server.base_url).host, port);
        } catch (...) {
            notify_channel_.stop(); // The channel is optional: any failure leaves the client polling.
        }
    }

    [[nodiscard]] bool initialize(Snapshot snapshot) { return context_.initialize(std::move(snapshot)); }

    // Only a qualified direct connection on the session owning the opening may admit panels.
    // Prisma menus pause dialogue via SYNTHPause while open; retain the acknowledged context during that pause.
    [[nodiscard]] SynthClient::ContextReceipt menu_receipt(const core::CancellationToken& token) const {
        if (terminal_.load() || halting_.load() || token.is_cancelled() ||
            !cancellation_.contains(token) || !transport_.supports_direct_menu() ||
            !client_.paired_menu_routes_ready() || client_.runtime_variant() != "flat") return {};
        return client_.latest_context(token.generation());
    }

    // Control pauses dialogue while open. Like chat history, retain the acknowledged context during that pause.
    [[nodiscard]] std::optional<SynthClient::ContextReceipt> diary_receipt(const core::CancellationToken& token) const {
        if (terminal_.load() || halting_.load() || token.is_cancelled() || !cancellation_.contains(token) ||
            !transport_.supports_direct_menu() || !client_.paired_menu_routes_ready() ||
            client_.runtime_variant() != "flat") return SynthClient::ContextReceipt{};
        return client_.poll_context(token.generation());
    }

    // Pass the original wheel receipt and current Settings opening on every game-thread sample.
    [[nodiscard]] SynthClient::KnownDirectory::Sample knownSample(const SynthClient::ContextReceipt& argOwner,
        core::CancellationToken argSession, std::uint64_t argOpening, bool argFocusedAndBound) const {
        return client_.knownSample(argOwner, argSession, argOpening, argFocusedAndBound,
            [this](const auto& argToken) { return diary_receipt(argToken); });
    }

    // Own settlement on queue rejection too. The worker retains only immutable opening work.
    void queueKnown(SynthClient::KnownDirectory::Job argJob) {
        if (!argJob) return;
        try {
            if (!argJob->token.is_cancelled() && argJob->token.child_of(cancellation_.token()) &&
                tasks::TaskLanes::Clock::now() < argJob->deadline &&
                network_.try_submit("network", tasks::TaskClass::background, argJob->deadline, argJob->token,
                    [this, argJob](const core::CancellationToken&) {
                        std::string bytes;
                        try {
                            if (diary_receipt(argJob->token) == argJob->receipt) bytes = client_.readKnown(argJob);
                            if (diary_receipt(argJob->token) != argJob->receipt) bytes.clear();
                        } catch (const std::exception&) {}
                        argJob->finish(bytes);
                    }) == tasks::SubmitResult::accepted) return;
        } catch (const std::exception&) {}
        argJob->finish({});
    }

    [[nodiscard]] bool background_life_allowed() const { return client_.background_life_allowed(); }

    // A private child token stops this read without cancelling the conversation or another opening.
    bool read_life(BglRead read, const std::shared_ptr<const void>& opening, core::CancellationToken child,
                   std::function<void(std::optional<BglPage>)> publish) {
        const auto receipt = diary_receipt(child).value_or(SynthClient::ContextReceipt{});
        if (!receipt || receipt != opening || !background_life_allowed() || !child.child_of(cancellation_.token()))
            return false;
        return network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{8}, child,
            [this, read = std::move(read), receipt, child, publish = std::move(publish)](const core::CancellationToken&) {
                std::optional<BglPage> page;
                try {
                    const auto request = read.request(*receipt);
                    const auto [status, body] = client_.post_chat_panel("bgl/page", json::write(request), receipt, child);
                    if (status == 200 && !child.is_cancelled()) page = BglPage::decode(body, request);
                } catch (const std::exception&) {}
                if (diary_receipt(child) != receipt) page.reset();
                publish(std::move(page));
            }) == tasks::SubmitResult::accepted;
    }

    // A row action: 200 with this request's outcome, 400 refused, 409 not sent (a stale receipt is refused before any
    // write, locally or by the server), anything else unknown (it may have been stored).
    bool write_life(BglWrite write, const std::shared_ptr<const void>& opening, core::CancellationToken child,
                    std::function<void(std::optional<std::string>)> publish) {
        const auto receipt = diary_receipt(child).value_or(SynthClient::ContextReceipt{});
        if (!receipt || receipt != opening || !background_life_allowed() || !child.child_of(cancellation_.token()))
            return false;
        return network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{8}, child,
            [this, write = std::move(write), receipt, child, publish = std::move(publish)](const core::CancellationToken&) {
                std::optional<std::string> outcome;
                try {
                    const auto request = write.request(*receipt);
                    const auto [status, body] = client_.post_chat_panel("bgl/action", json::write(request), receipt, child);
                    if (status == 200) outcome = BglWrite::decode(body, request);
                    else if (status == 400) outcome = "refused";
                    else if (status == 409) outcome = "not_sent";
                } catch (const std::exception&) {}
                publish(std::move(outcome));
            }) == tasks::SubmitResult::accepted;
    }

    // The Map tab's read: 200 with this request's answer, anything else nothing to draw.
    bool read_life_map(BglMapRead read, const std::shared_ptr<const void>& opening, core::CancellationToken child,
                       std::function<void(std::optional<BglMapAnswer>)> publish) {
        const auto receipt = diary_receipt(child).value_or(SynthClient::ContextReceipt{});
        if (!receipt || receipt != opening || !background_life_allowed() || !child.child_of(cancellation_.token()))
            return false;
        return network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{8}, child,
            [this, read, receipt, child, publish = std::move(publish)](const core::CancellationToken&) {
                std::optional<BglMapAnswer> answer;
                try {
                    const auto request = read.request(*receipt);
                    const auto [status, body] = client_.post_chat_panel("bgl/map", json::write(request), receipt, child);
                    if (status == 200 && !child.is_cancelled()) answer = BglMapAnswer::decode(body, request);
                } catch (const std::exception&) {}
                if (diary_receipt(child) != receipt) answer.reset();
                publish(std::move(answer));
            }) == tasks::SubmitResult::accepted;
    }

    // The chat Narrator tab (features/narrator/MenuNarrator.h): offered on the flat menu once the private narrator is
    // negotiated. A roster narrator other than the selected one needs narrator.roster.v1.
    [[nodiscard]] bool narrator_menu_ready() const { return narrator_.ready() && client_.runtime_variant() == "flat"; }
    [[nodiscard]] bool narrator_address_ready() const { return client_.private_narrator_address_ready(); }
    [[nodiscard]] bool narrator_chorus_ready() const { return client_.private_narrator_chorus_ready(); }
    [[nodiscard]] PrivateNarrator::View narrator_menu_view() const { return narrator_.view(); }

    // Game thread: one Narrator tab press, as the matching `/narrator` command would run it. False when nothing was sent.
    bool narrator_menu_press(Snapshot snapshot, std::string_view act, const std::string& narrator) {
        if (!snapshot || !narrator_menu_ready()) return false;
        mark_activity();
        if (act == "npcs") return narrator_.set_talking(false);
        if (act == "talk") {
            const auto view = narrator_.view();
            // The selected narrator (or none named) is the ordinary private talk; another one is a roster address.
            if (narrator.empty() || (view.state.selected && view.state.selected->definition_id == narrator))
                return narrator_.set_talking(true);
            return narrator_.talk_named(std::move(snapshot), narrator);
        }
        if (act == "chorus") return narrator_.talk_chorus(std::move(snapshot));
        if (act == "select") return narrator_.select(std::move(snapshot), narrator);
        if (act == "retire") return narrator_.retire_named(std::move(snapshot), narrator);
        if (act == "update_profile") return narrator_.update_profile(std::move(snapshot));
        if (act == "comment") {
            const auto view = narrator_.view();
            if (!view.loaded || !view.state.selected) return false;
            // A scene request is a new player turn, as `/narrator scene` is.
            (void)begin_player_turn({}, false, actions::confirm::Interrupt::new_line);
            return narrator_.scene(std::move(snapshot));
        }
        return false;
    }

    // Game thread: a line typed in the menu chat opened with no NPC. It goes only to the private narrator while Talk is
    // on, through the same route as a typed line to the narrator. Leading '/' is never parsed as a slash command.
    [[nodiscard]] bool submit_narrator_text(Snapshot snapshot, std::string text) {
        if (!narrator_menu_ready() || !narrator_.talking() ||
            !snapshot || !PlayerDialogue::text_within_bounds(text) ||
            terminal_.load(std::memory_order_acquire) || runtime_paused_.load(std::memory_order_acquire)) return false;
        if (!client_.ready()) {
            push_notification("SYNTH is still connecting; try your message again when connected");
            return false;
        }
        (void)begin_player_turn({}, false, actions::confirm::Interrupt::new_line);
        mark_activity();
        return narrator_.handle_text(std::move(snapshot), text);
    }

    // The Narrator tab's library read or save: 200 with this request's answer, anything else nothing.
    bool narrator_library(NarratorLibraryRequest request, const std::shared_ptr<const void>& opening, core::CancellationToken child,
                          std::function<void(std::optional<NarratorLibraryAnswer>)> publish) {
        const auto receipt = diary_receipt(child).value_or(SynthClient::ContextReceipt{});
        if (!receipt || receipt != opening || !narrator_menu_ready() || !child.child_of(cancellation_.token())) return false;
        return network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{8}, child,
            [this, request = std::move(request), receipt, child, publish = std::move(publish)](const core::CancellationToken&) {
                std::optional<NarratorLibraryAnswer> answer;
                try {
                    const auto [status, body] = client_.post_chat_panel("narrator/native", json::write(request.request(*receipt)),
                                                                        receipt, child);
                    if (status == 200 && !child.is_cancelled())
                        answer = NarratorLibraryAnswer::decode(body, request.owner(*receipt), request.save, request.definition);
                    // A save the server refused before writing, or one that never left the game, is answered as such.
                    else if (request.save && (status == 400 || status == 403 || status == 409))
                        answer = NarratorLibraryAnswer{status == 409 ? "not_sent" : "refused",
                            status == 403 ? "The server allows narrator edits only from this computer." :
                            status == 400 ? "The server could not take this narrator. Shorten the text and try again." : ""};
                } catch (const std::exception&) {}
                if (diary_receipt(child) != receipt) answer.reset();
                publish(std::move(answer));
            }) == tasks::SubmitResult::accepted;
    }

    [[nodiscard]] DiaryOpening diary_opening() const {
        return poll_diary().value_or(DiaryOpening{});
    }

    // Skip a frame on contention without retiring the book or granting a new read.
    [[nodiscard]] std::optional<DiaryOpening> poll_diary() const {
        const auto receipt = diary_receipt(cancellation_.token());
        if (!receipt) return std::nullopt;
        return client_.diary_opening(*receipt);
    }

    // Capture the opening's exact receipt before enqueueing. An expired job is settled by the menu timeout.
    [[nodiscard]] bool read_diary(DiaryRead read, const DiaryOpening& opening,
                                  std::function<void(std::optional<DiaryPage>, bool)> publish) {
        const auto token = cancellation_.token();
        const auto receipt = diary_receipt(token).value_or(SynthClient::ContextReceipt{});
        const auto allowed = client_.diary_opening(receipt);
        if (!receipt || receipt != opening.receipt || read.generation != receipt->generation.value() ||
            (read.sequence && read.sequence != receipt->sequence) ||
            !(read.role == "player" ? allowed.player && opening.player :
              read.role == "narrator" && allowed.narrator && opening.narrator)) return false;
        read.sequence = receipt->sequence;
        read.context_request_id = receipt->context_request_id;
        return network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{8}, token,
            [this, read = std::move(read), receipt, token, publish = std::move(publish)](const core::CancellationToken&) {
                std::optional<DiaryPage> page;
                bool retryable = false;
                try {
                    const auto [status, body] = client_.post_chat_panel("diary/page",
                        read.encode(receipt->playthrough_id, receipt->session_id), receipt, token);
                    retryable = status == 503;
                    if (status == 200)
                        page = DiaryPage::decode(body, read, receipt->playthrough_id, receipt->session_id);
                } catch (const std::exception&) {}
                if (diary_receipt(token) != receipt) return publish(std::nullopt, false);
                publish(std::move(page), retryable);
            }) == tasks::SubmitResult::accepted;
    }

    // Lifetime token for ChatPanel::addRecent(): unmarked/normal lines bind to the session recent_owner_
    // (surviving player turns, menu pauses, and Spectator transitions; clearing on session end or hard_halt()).
    // Spectator-marked lines (spectator_revision present) bind to a SpectatorSync revision child token so they
    // withdraw immediately on the exact game-thread barrier frame for odd or even revision advances.
    [[nodiscard]] core::CancellationToken recent_context_token(
        std::optional<std::uint64_t> spectator_revision = std::nullopt) noexcept {
        core::CancellationToken base;
        {
            std::scoped_lock lock{recent_owner_mutex_};
            base = recent_owner_ ? recent_owner_->token() : core::CancellationToken{};
        }
        try {
            return spectator_.recent_token(base, spectator_revision);
        } catch (...) {
            return core::CancellationToken{};
        }
    }

    // Create Character (menu_creator.hpp): offered while this flat session answers game RPC character.spawn.
    [[nodiscard]] bool character_creator_allowed() const {
        return rpc_spawn_offered_.load(std::memory_order_acquire) && !terminal_.load() && !halting_.load();
    }

    // One Create Character request on the network lane, for the opening's acknowledged load. The page's payload must be one
    // JSON object; the server checks everything else. publish gets the HTTP status (0: not delivered) and body.
    // Uses diary_receipt() so requests remain valid while SYNTHPause pauses dialogue.
    [[nodiscard]] bool creator_request(std::string ticket, const std::string& operation, const std::string& payload,
                                       std::function<void(int, std::string)> publish) {
        const auto token = cancellation_.token();
        const auto receipt = diary_receipt(token).value_or(SynthClient::ContextReceipt{});
        if (!receipt || !character_creator_allowed()) return false;
        std::string body;
        try {
            auto parsed = json::parse(payload, {32768, 8, 16384, 128, 64});
            if (!parsed.is_object()) return false;
            body = json::write(json::Value{json::Value::Object{{"type", "character.creator"}, {"playthrough_id", receipt->playthrough_id},
                {"session_id", receipt->session_id}, {"request_id", std::move(ticket)}, {"operation", operation},
                {"payload", std::move(parsed)}}}, {40960, 10, 16384, 128, 64});
        } catch (const std::exception&) {
            return false;
        }
        return network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{12}, token,
            [this, body = std::move(body), receipt, token, publish = std::move(publish)](const core::CancellationToken&) {
                int status = 0;
                std::string answer;
                try {
                    auto [code, text] = client_.post_chat_panel("character/creator", body, receipt, token);
                    status = code;
                    answer = std::move(text);
                } catch (const std::exception&) {}
                publish(status, std::move(answer));
            }) == tasks::SubmitResult::accepted;
    }

    // The Diaries book: the diarist list, a book page or a diarist portrait, bound to the opening's exact receipt.
    [[nodiscard]] bool read_diary_book(DiaryBookRead read, const DiaryOpening& opening,
                                       std::function<void(std::optional<DiaryBook>)> publish) {
        const auto token = cancellation_.token();
        const auto receipt = diary_receipt(token).value_or(SynthClient::ContextReceipt{});
        const auto allowed = client_.diary_opening(receipt);
        const auto granted = [&](std::string_view role) {
            return role == "player" ? allowed.player && opening.player :
                role == "narrator" ? allowed.narrator && opening.narrator : role == "npc" && allowed.npc && opening.npc;
        };
        if (!receipt || receipt != opening.receipt || read.generation != receipt->generation.value() ||
            !granted(read.kind == DiaryBookRead::Kind::diarists ? "npc" : read.role)) return false;
        read.sequence = receipt->sequence;
        read.context_request_id = receipt->context_request_id;
        return network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{8}, token,
            [this, read = std::move(read), receipt, token, publish = std::move(publish)](const core::CancellationToken&) {
                std::optional<DiaryBook> book;
                try {
                    const auto [status, body] = client_.post_chat_panel("diary/page",
                        read.encode(receipt->playthrough_id, receipt->session_id), receipt, token);
                    if (status == 200) book = DiaryBook::decode(body, read, receipt->playthrough_id, receipt->session_id);
                } catch (const std::exception&) {}
                if (diary_receipt(token) != receipt) return publish(std::nullopt);
#if !defined(SYNTH_WITH_F4SEVR)
                if (book && client_.physical_diaries_ready() && read.role == "npc" &&
                    read.kind == DiaryBookRead::Kind::book && read.actor != 0 &&
                    read.actor <= 0xFFFFFFFFULL && !book->entries.empty()) {
                    const auto author_id = static_cast<std::uint32_t>(read.actor);
                    std::string body;
                    for (const auto& entry : book->entries) {
                        if (!body.empty()) body += "\n\n";
                        if (!entry.date.empty()) {
                            body += entry.date;
                            if (!entry.time.empty()) body += " " + entry.time;
                            body += "\n";
                        }
                        if (!entry.topic.empty()) body += entry.topic + "\n";
                        body += entry.content;
                        if (body.size() >= PhysicalDiaries::MAX_BODY_BYTES) {
                            body.resize(PhysicalDiaries::MAX_BODY_BYTES);
                            break;
                        }
                    }
                    if (!body.empty() && PhysicalDiaries::get().assign_slot(author_id).has_value()) {
                        (void)PhysicalDiaries::get().upsert_pages(
                            author_id, PhysicalDiaries::Entry{"Diary", std::move(body), {}, author_id});
                    }
                }
#endif
                publish(std::move(book));
            }) == tasks::SubmitResult::accepted;
    }

    // Reuse the paused menu's latest acknowledged publication, including its flat-only check.
    [[nodiscard]] SynthClient::ContextReceipt globalsReceipt(const core::CancellationToken& argToken) const {
        if (!client_.globalsAllowed()) return {};
        return diary_receipt(argToken).value_or(SynthClient::ContextReceipt{});
    }

#if !defined(SYNTH_WITH_F4SEVR)
    // Bind one flat Settings editor to this session. Workers sample only copied state.
    struct CommonEditor {
        std::shared_ptr<std::atomic_uint64_t> opening = std::make_shared<std::atomic_uint64_t>(0);
        StarBridge bridge;

        // Borrow the session until its network lane drains. Only the opening crosses from the menu.
        CommonEditor(PluginSession& argOwner, StarSession::Token argToken)
            : bridge(argOwner.network_, argOwner.globalsWrites_, argOwner.profileWrites_, argToken,
                [&argOwner, argToken, visible = opening]() -> StarSession::Owner {
                    const auto page = visible->load();
                    if (!page) return {};
                    const auto receipt = argOwner.globalsReceipt(argToken);
                    if (!receipt || visible->load() != page) return {};
                    return {receipt, receipt->session_id, receipt->playthrough_id, receipt->context_request_id,
                        {}, receipt->generation.value(), receipt->sequence, page, true};
                }, argOwner.client_.flatStarExchange()) {}

        void close() {
            opening->store(0);
            bridge.close();
        }
    };

    // Only the game thread creates a bridge. Keep drafts across openings in this session.
    std::shared_ptr<CommonEditor> openCommon() {
        if (!commonEditor_) commonEditor_ = std::make_shared<CommonEditor>(*this, cancellation_.token());
        return commonEditor_;
    }
    std::weak_ptr<CommonEditor> commonEditor() const { return commonEditor_; }
#endif
    // The worker owns only this request. A retired view drops its reference without waiting for HTTP.
    [[nodiscard]] bool readProfiles(std::shared_ptr<NativeProfiles> argWork, SynthClient::ContextReceipt argReceipt) {
        if (!profileEditNegotiated && !argWork->models && argWork->editor.empty() && !argWork->expected.empty()) return false;
        const auto token = cancellation_.token();
        if (!argReceipt || argWork->generation != argReceipt->generation.value() || globalsReceipt(token) != argReceipt) return false;
        // Retirement drops the view, but only the final task copy releases a pending save.
        if (profileWrites_.load() != 0 || (!argWork->expected.empty() && globalsWrites_.load() != 0)) return false;
        tasks::TaskLanes::Task task =
            [this, argWork, argReceipt, token](const core::CancellationToken&) {
                std::string result;
                try {
                    const json::Value::Object expected{
                        {"type", std::string{argWork->wireType()}},
                        {"opening", argWork->opening}, {"request_id", argWork->request},
                        {"generation", argWork->generation}, {"context_sequence", argReceipt->sequence},
                        {"session_id", argReceipt->session_id}, {"playthrough_id", argReceipt->playthrough_id},
                        {"context_request_id", argReceipt->context_request_id}};
                    auto payload = expected;
                    if (!argWork->editor.empty()) {
                        payload.insert(payload.end(), argWork->editorFields.begin(), argWork->editorFields.end());
                    } else if (!argWork->expected.empty()) {
                        payload.emplace_back("expected", argWork->expected);
                        if (argWork->models) {
                            payload.emplace_back("profile", argWork->profile);
                            payload.emplace_back("field", argWork->selection);
                            payload.emplace_back("choice", argWork->choice);
                        } else {
                            payload.emplace_back("memory", argWork->memory);
                        }
                    }
                    const auto [status, body] = client_.post_chat_panel("settings/profiles", json::write(payload), argReceipt, token);
                    if (status == 200) result = argWork->decode(body, expected);
                } catch (const std::exception&) {
                    result.clear();
                }
                if (result.empty() || globalsReceipt(token) != argReceipt) result = argWork->unavailable();
                argWork->result.store(std::make_shared<const std::string>(std::move(result)));
            };
        if (!argWork->expected.empty()) task = tasks::TaskLanes::track_activity(profileWrites_, std::move(task));
        return network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{8}, token, std::move(task)) == tasks::SubmitResult::accepted;
    }

    // A HUD notice from a game-thread menu, such as the result of an NPC editor move after Settings closed.
    void notify(std::string argMessage) { push_notification(std::move(argMessage)); }

    // One NPC editor read or save on the profiles route. Saves share the profile write fence.
    [[nodiscard]] bool readNpcEditor(std::shared_ptr<NativeNpcEditor> argWork, SynthClient::ContextReceipt argReceipt) {
        const auto token = cancellation_.token();
        if (!argReceipt || argWork->generation != argReceipt->generation.value() || globalsReceipt(token) != argReceipt) return false;
        const bool save = argWork->editor == "save";
        if (profileWrites_.load() != 0 || (save && globalsWrites_.load() != 0)) return false;
        tasks::TaskLanes::Task task =
            [this, argWork, argReceipt, token](const core::CancellationToken&) {
                std::string result;
                try {
                    const json::Value::Object expected{
                        {"type", std::string{argWork->wireType()}},
                        {"opening", argWork->opening}, {"request_id", argWork->request},
                        {"generation", argWork->generation}, {"context_sequence", argReceipt->sequence},
                        {"session_id", argReceipt->session_id}, {"playthrough_id", argReceipt->playthrough_id},
                        {"context_request_id", argReceipt->context_request_id}};
                    auto payload = expected;
                    const auto fields = argWork->fields();
                    payload.insert(payload.end(), fields.begin(), fields.end());
                    const auto [status, body] = client_.post_chat_panel("settings/profiles", json::write(payload), argReceipt, token);
                    if (status == 200) result = argWork->decode(body, expected);
                } catch (const std::exception&) {
                    result.clear();
                }
                if (result.empty() || globalsReceipt(token) != argReceipt) result = argWork->unavailable();
                argWork->result.store(std::make_shared<const std::string>(std::move(result)));
            };
        if (save) task = tasks::TaskLanes::track_activity(profileWrites_, std::move(task));
        return network_.try_submit("network", tasks::TaskClass::background,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{8}, token, std::move(task)) == tasks::SubmitResult::accepted;
    }

    [[nodiscard]] SynthClient::ContextReceipt menu_portrait_receipt(const core::CancellationToken& token) const {
        auto receipt = menu_receipt(token);
        if (!receipt || !client_.paired_menu_routes_ready(true)) return {};
        return receipt;
    }

    // Distinguishes transient state_mutex_ contention (std::nullopt) from receipt retirement (empty receipt).
    [[nodiscard]] std::optional<SynthClient::ContextReceipt> poll_menu_portrait_receipt(
        const core::CancellationToken& token) const {
        if (terminal_.load() || halting_.load() || token.is_cancelled() ||
            !cancellation_.contains(token) || !transport_.supports_direct_menu() ||
            !client_.paired_menu_routes_ready(true) || client_.runtime_variant() != "flat") {
            return SynthClient::ContextReceipt{};
        }
        return client_.poll_context(token.generation());
    }

    [[nodiscard]] bool queue_menu_portrait(std::shared_ptr<MenuPortraits<SynthClient::ContextReceipt>::Work> work) {
        const auto token = work->cancellation.token();
        if (auto active = portrait_work_.lock();
            active && !active->complete.load(std::memory_order_acquire) && !active->cancellation.is_cancelled()) {
            return false;
        }
        const auto polled = poll_menu_portrait_receipt(token);
        if (polled && *polled != work->receipt) return false;
        const bool accepted = network_.try_submit("network", tasks::TaskClass::background, work->deadline, token,
            [this, work, token](const core::CancellationToken&) {
                work->run(
                    [&] {
                        if (const auto current = poll_menu_portrait_receipt(token)) return *current;
                        return work->receipt;
                    },
                    [&](std::string_view route, std::string body) {
                        auto res = client_.post_chat_panel(route, std::move(body), work->receipt, token);
                        if (res.first != 200) {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                            REX::WARN("SYNTH MenuPortraits: profile.portrait.read failed for ref={:08X} plugin={} row={} status={}",
                                work->actor.form, work->actor.plugin, work->row, res.first);
#endif
                        }
                        return res;
                    });
            }) == tasks::SubmitResult::accepted;
        if (accepted) {
            portrait_work_ = work;
        } else {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
            REX::WARN("SYNTH MenuPortraits: failed to enqueue profile.portrait.read for ref={:08X} plugin={} row={}",
                work->actor.form, work->actor.plugin, work->row);
#endif
        }
        return accepted;
    }

    struct GiveReceipt {
        bool verified{};
        std::uint64_t donor{}, recipient{};
    };
    struct ExchangeRead {
        std::atomic_int result{}; // 0 pending, 1 authorized, -1 refused.
    };

    // Neither page input nor an older server's gift acknowledgement can authorize dispatch.
    bool read_exchange(const SynthClient::ContextReceipt& receipt, core::CancellationToken child,
                       std::uint64_t opening, std::uint64_t request, const std::shared_ptr<ExchangeRead>& work,
                       bool compare = false, std::shared_ptr<const core::MenuBridge::InteractChoice> choice = {},
                       std::uint64_t recipientBefore = 0, std::optional<GiveReceipt> outcome = {}) {
        if (choice && choice->give && !client_.player_item_ready()) return false;
        if (!receipt || !receipt->target || !client_.gift_menu_ready() || !child.child_of(cancellation_.token()) ||
            child.is_cancelled() || menu_receipt(child) != receipt) return false;
        return network_.try_submit("network", tasks::TaskClass::background,
            core::SnapshotClock::now() + std::chrono::seconds{8}, child,
            [this, receipt, child, opening, request, work, compare, choice, recipientBefore, outcome](const core::CancellationToken&) {
                bool accepted = false;
                try {
                    json::Value::Object fields{
                        {"type", compare ? (choice ? (choice->give ?
                            (outcome ? "interact.receipt.v1" : "interact.give.v1") : "interact.compare.v1") : "interact.offer.v1") :
                            (request ? "exchange.confirm.v1" : "exchange.offer.v1")},
                        {"session_id", receipt->session_id}, {"playthrough_id", receipt->playthrough_id},
                        {"context_request_id", receipt->context_request_id}, {"generation", receipt->generation.value()},
                        {"context_sequence", receipt->sequence}, {"opening", opening}, {"request_id", request ? request : opening},
                        {"form_id", receipt->target->first}, {"origin_plugin", receipt->target->second}};
                    if (compare && choice) {
                        fields.insert(fields.end(), {{"item", core::runtime_form_text(choice->item.form_id)},
                            {"plugin", choice->item.origin_plugin}, {"quantity", std::uint64_t{choice->item.count}},
                            {"stack_base", std::uint64_t{choice->stack.base}}, {"unique_id", std::uint64_t{choice->stack.unique}},
                            {"lifetime", choice->stack.lifetime}, {"amount", std::uint64_t{choice->amount}}});
                    }
                    if (choice && choice->give) {
                        fields.emplace_back("recipient_before", recipientBefore);
                        fields.emplace_back("recipient_teammate", choice->recipient_teammate);
                    }
                    if (outcome) {
                        fields.insert(fields.end(), {{"verified", outcome->verified},
                            {"donor_after", outcome->donor}, {"recipient_after", outcome->recipient}});
                    }
                    const auto payload = json::write(fields);
                    auto [status, body] = client_.post_chat_panel("context/exchange", payload, receipt, child);
                    // Only the immutable receipt may be resent after a lost response. Never retry the grant.
                    if (outcome && !status && !child.is_cancelled()) {
                        auto retry = client_.post_chat_panel("context/exchange", payload, receipt, child);
                        status = retry.first;
                        body = std::move(retry.second);
                    }
                    fields.insert(fields.begin(), {"authorized", true});
                    accepted = status == 200 && body.size() <= 2048 && !child.is_cancelled() &&
                        json::write(json::parse(body)) == json::write(fields);
                } catch (const std::exception&) {}
                work->result.store(accepted ? 1 : -1);
            }) == tasks::SubmitResult::accepted;
    }

    // Reuse the paired flat v2 receipt checks, without requiring either diary permission.
    [[nodiscard]] std::optional<SynthClient::ContextReceipt> saved_receipt(const core::CancellationToken& session) const {
        auto receipt = diary_receipt(session);
        if (receipt && !client_.diary_opening(*receipt).receipt) return SynthClient::ContextReceipt{};
        return receipt;
    }

    // Game thread owns the opening. Workers see only copied bindings and a revocable child.
    struct SavedWork {
        core::CancellationToken session, child;
        SynthClient::ContextReceipt receipt;
        std::uint64_t count{};
        core::SnapshotClock::time_point deadline;
        SynthClient::RecentPreview preview;
        std::string name;
        bool deleted{}, refreshed{};
        std::atomic_bool done{};
    };

    [[nodiscard]] bool queue_saved(std::shared_ptr<SavedWork> job) {
        const auto token = job->child;
        if (!token.child_of(job->session) || token.is_cancelled() || !job->receipt ||
            saved_receipt(job->session) != job->receipt) return false;
        return network_.try_submit("network", tasks::TaskClass::background, job->deadline, token,
            [this, job, token](const core::CancellationToken&) {
                const auto current = [&] {
                    return !token.is_cancelled() && saved_receipt(job->session) == job->receipt;
                };
                auto preview = std::move(job->preview);
                try {
                    const bool editable = current() && core::SnapshotClock::now() < job->deadline &&
                        (!preview || preview->count == job->count);
                    if (editable && preview) {
                        job->deleted = client_.confirm_recent(job->receipt, token, std::move(preview), editable, true);
                        // Refresh only the existing History cache, even on an indeterminate write.
                        if (current()) {
                            const auto& session = job->receipt->session_id;
                            const auto [status, body] = client_.post_chat_panel("context/history",
                                ChatPanel::encodeHistoryRead(job->receipt->playthrough_id, session));
                            auto history = status == 200 ? ChatPanel::decodeHistory(body, session) : std::nullopt;
                            if (history && history->target == job->name && current()) {
                                ChatPanel::get().publishHistory(token.generation().value(), std::move(*history));
                                job->refreshed = true;
                            }
                        }
                    } else if (editable) {
                        job->preview = client_.offer_recent(job->receipt, token, job->count, editable);
                    }
                } catch (...) {}
                job->done.store(true, std::memory_order_release);
            }) == tasks::SubmitResult::accepted;
    }

    // One shown caption's delete (CHIM 4's per-line delete). Captions carry no history ids, so the worker reads this
    // load's saved history (context/history) and picks the saved line of that exact speaker: a whole line equal to the
    // caption, newest first, skipping `occurrence` newer equal ones as the page counted them; else, when no whole line
    // matches, the one saved line holding the caption as a sentence (ChatPanel::sentenceOf). An ambiguous caption is
    // never guessed. context/history-delete then keeps lines of an earlier load or still referenced.
    // outcome: deleted, missing, kept (reason earlier_load or referenced), unconfirmed or unavailable.
    struct LineWork {
        core::CancellationToken session, child;
        SynthClient::ContextReceipt receipt;
        std::string speaker, text;
        std::uint64_t occurrence{};
        core::SnapshotClock::time_point deadline;
        std::string outcome{"unavailable"}, reason;
        // Set once the delete request is posted: from then on only the answer can say what happened.
        std::atomic_bool started{}, done{};
    };

    [[nodiscard]] bool queue_line_delete(std::shared_ptr<LineWork> job) {
        const auto token = job->child;
        if (!token.child_of(job->session) || token.is_cancelled() || !job->receipt ||
            saved_receipt(job->session) != job->receipt) return false;
        return network_.try_submit("network", tasks::TaskClass::background, job->deadline, token,
            [this, job, token](const core::CancellationToken&) {
                const auto current = [&] {
                    return !token.is_cancelled() && saved_receipt(job->session) == job->receipt &&
                        core::SnapshotClock::now() < job->deadline;
                };
                try {
                    const auto& playthrough = job->receipt->playthrough_id;
                    const auto& session = job->receipt->session_id;
                    const auto [status, body] = current() ? client_.post_chat_panel("context/history",
                        ChatPanel::encodeHistoryRead(playthrough, session)) : std::pair<int, std::string>{};
                    const auto history = status == 200 ? ChatPanel::decodeHistory(body, session) : std::nullopt;
                    const ChatPanel::Line* found{};
                    if (history) {
                        job->outcome = "missing";
                        const auto shown = ChatPanel::spaced(job->text);
                        std::vector<const ChatPanel::Line*> whole, part;
                        for (auto line = history->lines.rbegin(); line != history->lines.rend(); ++line) {
                            if (line->role == "player" || line->speaker != job->speaker) continue;
                            const auto saved = ChatPanel::spaced(line->text);
                            if (saved == shown) whole.push_back(&*line);
                            else if (ChatPanel::sentenceOf(saved, shown)) part.push_back(&*line);
                        }
                        if (job->occurrence < whole.size()) found = whole[job->occurrence];
                        else if (whole.empty() && job->occurrence == 0 && part.size() == 1) found = part.front();
                    }
                    if (found && current()) {
                        job->started.store(true, std::memory_order_release);
                        const auto [deleted_status, deleted_body] = client_.post_chat_panel("context/history-delete",
                            ChatPanel::encodeHistoryDelete(playthrough, session, found->id));
                        const auto kept = deleted_status == 200 ? ChatPanel::decodeDeleted(deleted_body, found->id) : std::nullopt;
                        if (!kept) job->outcome = "unconfirmed";
                        else if (*kept == "not_visible" || *kept == "absent") job->outcome = "missing";
                        else if (!kept->empty()) {
                            job->outcome = "kept";
                            job->reason = *kept == "earlier_load" ? "earlier_load" : "referenced";
                        } else {
                            job->outcome = "deleted";
                            ChatPanel::get().removeRecent(token.generation().value(), job->speaker, job->text, job->occurrence);
                        }
                    } else if (found) job->outcome = "unavailable";
                } catch (...) {
                    job->outcome = job->started.load(std::memory_order_acquire) ? "unconfirmed" : "unavailable";
                }
                job->done.store(true, std::memory_order_release);
            }) == tasks::SubmitResult::accepted;
    }

    [[nodiscard]] bool suggestions_ready() const noexcept { return client_.suggestions_ready(); }

    // Check live input ownership before asking, displaying or sending a draft.
    [[nodiscard]] bool suggestions_allowed() const {
        const auto state = control_state();
        return suggestions_ready() && !state.pending && !state.everyone && state.selection.mode == "AUTOCHAT" &&
            !narrator_.talking() && !smart_wait_held() && !player_voice_active() &&
            !spectator_.acknowledged() && requests_.responses() == 0;
    }

    // VR has no profile grant. Keep the direct route tied to the live session and publication.
    [[nodiscard]] SynthClient::ContextReceipt suggestion_receipt(const core::CancellationToken& token) const {
        if (client_.runtime_variant() != "vr") return menu_receipt(token);
        if (terminal_.load() || runtime_paused_.load() || halting_.load() || token.is_cancelled() ||
            !cancellation_.contains(token) || !transport_.supports_direct_menu() || !suggestions_ready()) return {};
        return client_.latest_context(token.generation());
    }

    // One cancellable local POST. Only the game thread may offer or send the result.
    struct SuggestionRead {
        std::atomic_bool complete{};
        std::vector<std::string> replies;
    };

    [[nodiscard]] bool queue_suggestions(SynthClient::ContextReceipt receipt, core::CancellationToken child,
        std::uint64_t opening, std::uint64_t request, std::vector<std::string> previous,
        std::shared_ptr<SuggestionRead> work) {
        if (!receipt || !receipt->target || suggestion_receipt(child) != receipt) return false;
        return network_.try_submit("network", tasks::TaskClass::background,
            core::SnapshotClock::now() + std::chrono::seconds{9}, child,
            [this, receipt, child, opening, request, previous = std::move(previous), work](const core::CancellationToken&) {
                try {
                    json::Value::Object fields{
                        {"type", "chat.suggestions.v1"}, {"session_id", receipt->session_id},
                        {"playthrough_id", receipt->playthrough_id}, {"context_request_id", receipt->context_request_id},
                        {"generation", receipt->generation.value()}, {"context_sequence", receipt->sequence},
                        {"opening", opening}, {"request_id", request}, {"form_id", receipt->target->first},
                        {"origin_plugin", receipt->target->second}};
                    if (client_.runtime_variant() == "vr") fields.emplace_back("runtime_variant", "vr");
                    json::Value::Array prior;
                    for (const auto& line : previous) prior.emplace_back(line);
                    fields.emplace_back("previous", std::move(prior));
                    const auto [status, body] = client_.post_chat_panel("dialogue/suggestions",
                        json::write(fields), receipt, child);
                    fields.pop_back();
                    if (status == 200 && suggestion_receipt(child) == receipt) {
                        const auto data = json::parse(body, {16384, 3, 512, 2, 13});
                        fields.emplace_back("ok", true);
                        const auto* pair = data.find("replies");
                        if (pair && pair->is_array() && pair->as_array().size() == 2 &&
                            data.as_object().size() == fields.size() + 1 &&
                            std::ranges::all_of(fields, [&](const auto& field) {
                                const auto* actual = data.find(field.first);
                                return actual && *actual == field.second;
                            })) {
                            const auto& a = pair->as_array()[0].as_string();
                            const auto& b = pair->as_array()[1].as_string();
                            const auto safe = [](const std::string& line) {
                                return !line.empty() && line.front() != '/' && line.front() != ' ' && line.back() != ' ' &&
                                    line.find_first_of("|<>*") == std::string::npos &&
                                    std::ranges::none_of(line, [](unsigned char ch) { return ch < 32 || ch == 127; });
                            };
                            if (a != b && safe(a) && safe(b)) work->replies = {a, b};
                        }
                    }
                } catch (...) {} // Never retry a possibly billed request.
                work->complete.store(true, std::memory_order_release);
            }) == tasks::SubmitResult::accepted;
    }

    [[nodiscard]] bool queue_menu_panel(std::shared_ptr<MenuPanels<SynthClient::ContextReceipt>::Work> work) {
        const auto token = work->cancellation.token();
        if (menu_receipt(token) != work->receipt) return false;
        return network_.try_submit("network", tasks::TaskClass::background, work->deadline, token,
            [this, work, token](const core::CancellationToken&) {
                work->run([&] { return menu_receipt(token); },
                    [&](std::string_view route, std::string body) {
                        return client_.post_chat_panel(route, std::move(body), work->receipt, token);
                    },
                    [&](std::string_view type, std::string_view text, const auto& receipt) {
                        return client_.post_scene_note(type, receipt->playthrough_id,
                            receipt->generation.value(), text, receipt, token);
                    });
            }) == tasks::SubmitResult::accepted;
    }

    [[nodiscard]] bool publish_context(Snapshot snapshot) { return context_.publish_context(std::move(snapshot)); }

    [[nodiscard]] bool initialization_failed() const noexcept { return context_.initialization_failed(); }

    // Save/settings invalidation stops admission immediately; the coordinator
    // performs potentially blocking transport/audio teardown after retirement.
    void request_stop() noexcept {
        trace_->record(diagnostics::ConversationStage::session_retired,cancellation_.token().generation().value());
        terminal_.store(true, std::memory_order_release);
        CharacterPlacement::get().cancelPending();
        cancel_auto_portrait("session_stop");
        clear_pre_reply_voice_holds();
        speech_.cancel_filler();
        dialogue_.cancel_microphone();
        dialogue_.reset_group();
        context_.stop_save_writer();
        cancellation_.cancel();
        social_.reset();
        observations_.stop();
        diary_.stop();
        voice_samples_.request_stop();
    }

    // Called only by the owning coordinator, never from game-thread invalidation or a destructor.
    [[nodiscard]] std::optional<RequestOutcome> retire_remote_session() {
        request_stop();
        return client_.retire_session();
    }

    // Safe from any thread to abort an in-flight WinHTTP request (including retirement Halt).
    void cancel_transport() noexcept { client_.cancel_for_process_exit(); }

    void import_voice_samples() { voice_samples_.request_all(); }
    void set_known_voice_types(std::vector<std::string> voice_types) {
        voice_samples_.set_known_voice_types(std::move(voice_types));
    }
    [[nodiscard]] std::optional<diagnostics::ConversationRecord> take_conversation_trace() { return trace_->take(); }
    [[nodiscard]] std::uint64_t dropped_conversation_traces() const noexcept { return trace_->dropped(); }
    void cancel_voice_samples() { voice_samples_.cancel(); }
    [[nodiscard]] core::CancellationToken wait_action_lifetime() { return actions_.wait_lifetime(); }
    [[nodiscard]] voice::Progress voice_progress(const core::CancellationToken& session) const {
        return connection_ready() ? voice_samples_.progress(session) : voice::Progress{};
    }

    [[nodiscard]] std::string voice_sample_status() const { return voice_samples_.status(); }

    [[nodiscard]] bool social_task_capture_due(core::SnapshotClock::time_point now) { return social_.capture_due(now); }

    // Fresh copied state enters here on the game thread; see SocialTaskExecution::pump.
    void pump_social_tasks(Snapshot snapshot, runtime::IFalloutRuntime& runtime) { social_.pump(std::move(snapshot), runtime); }

    // Game thread, every frame: applies the daily routines on the game clock (NpcScheduleBook; flat only).
    void invalidate_schedule_handoffs() { context_.schedules().invalidate_handoffs(); }

    std::size_t pump_npc_schedules(runtime::IFalloutRuntime& runtime, GameClock clock, ScheduleEvidence& evidence) {
        return context_.schedules().pump(runtime, clock, core::SnapshotClock::now(), &evidence);
    }

    // Check before optional native capture; queue admission repeats this gate afterward.
    [[nodiscard]] bool context_observation_ready() const {
        return !(!client_.ready() || terminal_.load(std::memory_order_acquire) ||
            runtime_paused_.load(std::memory_order_acquire) || player_voice_active() ||
            requests_.responses() != 0 ||
            actions_.active() != 0 ||
            speech_.jobs_active() || !speech_.playback_idle() ||
            context_.observation_tasks() != 0);
    }

    [[nodiscard]] std::uint64_t acknowledged_inventory_frame() const noexcept {
        return context_.acknowledged_inventory_frame();
    }

    // Flat menu callers retain this immutable receipt and recheck it before dispatch and settlement.
    [[nodiscard]] SynthClient::ContextReceipt latest_context() const {
        if (terminal_.load() || runtime_paused_.load() || cancellation_.is_cancelled() ||
            client_.runtime_variant() != "flat") return {};
        return client_.latest_context(cancellation_.token().generation());
    }

#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR) && defined(SYNTH_FLAT_POSITION_FIXTURE) && SYNTH_FLAT_POSITION_FIXTURE == 1
    // Only the adopted session can publish. An odd epoch admits reads until the next withdrawal.
    void publish_snapshot_reader(bool available) noexcept {
        if (bool(snapshot_epoch_.load() & 1) != available) ++snapshot_epoch_;
    }

    [[nodiscard]] transport::RpcResult position_snapshot(const json::Value& params, std::chrono::milliseconds deadline,
                                                         std::uint64_t binding) {
        const auto epoch = snapshot_epoch_.load();
        const auto stopped = [this, binding, epoch] {
            return !(epoch & 1) || snapshot_epoch_.load() != epoch || snapshot_binding_.load() != binding ||
                   terminal_.load() || runtime_paused() || halting_.load() || rpc_reads_stopping_.load();
        };
        return transport::position_snapshot(params, deadline, dispatcher_, cancellation_.token(), [this, stopped] {
            if (stopped() || !context_.save_bound() || !context_.save_writer_current()) return SynthClient::ContextReceipt{};
            auto ack = latest_context();
            if (!ack || ack->session_id != client_.runtime_session_id()) return SynthClient::ContextReceipt{};
            return ack;
        }, stopped);
    }
#endif

    // Persist observations without activation or model work. Inventory reconciliation may force unchanged world context.
    [[nodiscard]] bool observe_world_context(Snapshot snapshot, bool inventory_refresh = false) {
        if (!snapshot || !context_observation_ready() ||
            snapshot->generation() != cancellation_.token().generation() ||
            !context_.world_context_needed(*snapshot, inventory_refresh)) return false;
        return context_.observe_world(std::move(snapshot), inventory_refresh, dialogue_.observation_turn());
    }

    // Observed-event entry points; ObservedEventDelivery owns capture admission, cadence and receipts.
    [[nodiscard]] bool observe_quest_events(Snapshot snapshot, std::span<const core::QuestEvent> events) {
        return observations_.observe_quest_events(std::move(snapshot), events);
    }
    void pump_quest_events() { observations_.pump_quest_events(); }
    [[nodiscard]] std::uint64_t dropped_quest_events() const noexcept { return observations_.dropped_quest_events(); }
    [[nodiscard]] std::uint64_t unobserved_quest_events() const noexcept { return observations_.unobserved_quest_events(); }
    [[nodiscard]] bool quest_events_ready() const noexcept { return observations_.quest_events_ready(); }
    [[nodiscard]] bool quest_event_capture_ready() const noexcept { return observations_.quest_event_capture_ready(); }

    [[nodiscard]] bool actor_events_ready() const noexcept { return observations_.actor_events_ready(); }
    [[nodiscard]] bool actor_event_capture_ready() const noexcept { return observations_.actor_event_capture_ready(); }
    // A dead NPC seen alive again is sent only while the server granted context.actor_events.resurrected.v1.
    [[nodiscard]] bool actor_resurrections_ready() const noexcept { return actor_events_ready() && client_.actor_resurrections_ready(); }
    [[nodiscard]] bool observed_deaths_ready() const noexcept { return actor_resurrections_ready() && client_.observed_deaths_ready(); }
    [[nodiscard]] const std::string& actor_event_session_id() const noexcept { return observations_.actor_event_session_id(); }
    [[nodiscard]] std::uint64_t dropped_actor_events() const noexcept { return observations_.dropped_actor_events(); }
    [[nodiscard]] bool observe_actor_events(ActorEventDelivery::Capture capture) {
        return observations_.observe_actor_events(std::move(capture));
    }
    void pump_actor_events() { observations_.pump_actor_events(); }
    [[nodiscard]] bool observed_dialogue_ready() const noexcept { return observations_.observed_dialogue_ready(); }
    [[nodiscard]] bool dialogue_topic_ready() const noexcept { return client_.dialogue_topic_ready(); }
    [[nodiscard]] bool nearby_equipment_ready() const noexcept { return client_.nearby_equipment_ready(); }
    [[nodiscard]] bool settlements_ready() const noexcept { return client_.settlements_ready(); }
    [[nodiscard]] bool merchant_stock_ready() const noexcept { return client_.merchant_stock_ready(); }
    [[nodiscard]] bool power_armor_detail_ready() const noexcept { return client_.power_armor_detail_ready(); }
    [[nodiscard]] bool player_stats_ready() const noexcept { return client_.player_stats_ready(); }
    [[nodiscard]] bool observed_dialogue_capture_ready() const noexcept { return observations_.observed_dialogue_capture_ready(); }
    [[nodiscard]] std::uint64_t dropped_observed_dialogue() const noexcept { return observations_.dropped_observed_dialogue(); }
    [[nodiscard]] std::uint64_t next_observed_dialogue_serial() noexcept { return observations_.next_observed_dialogue_serial(); }
    [[nodiscard]] bool observe_dialogue(DialogueObservationDelivery::Prepared capture) {
        return observations_.observe_dialogue(std::move(capture));
    }
    void pump_observed_dialogue() { observations_.pump_observed_dialogue(); }
    [[nodiscard]] bool reading_events_ready() const noexcept { return observations_.reading_events_ready(); }
    [[nodiscard]] bool reading_event_capture_ready() const noexcept { return observations_.reading_event_capture_ready(); }
    // VR book and magazine text (context.vr_reading_text.v1), granted by the server as vr_reading_text.
    [[nodiscard]] bool vr_reading_text_ready() const noexcept { return client_.vr_reading_text_ready(); }
    [[nodiscard]] std::uint64_t dropped_reading_events() const noexcept { return observations_.dropped_reading_events(); }
    [[nodiscard]] std::uint64_t next_reading_serial() noexcept { return observations_.next_reading_serial(); }
    [[nodiscard]] bool observe_reading(Snapshot scene, core::ReadingEvent event) {
        return observations_.observe_reading(std::move(scene), std::move(event));
    }
    void pump_reading_events() { observations_.pump_reading_events(); }
    [[nodiscard]] bool vr_rest_ready() const noexcept { return client_.vr_rest_ready() && observations_.world_events_ready(); }
    [[nodiscard]] bool world_events_ready() const noexcept { return observations_.world_events_ready(); }
    [[nodiscard]] bool world_event_capture_ready() const noexcept { return observations_.world_event_capture_ready(); }
    [[nodiscard]] bool detail_events_ready() const noexcept { return client_.detail_events_ready(); }
    [[nodiscard]] bool vr_detail_events_ready() const noexcept { return client_.vr_detail_events_ready(); }
    [[nodiscard]] bool detail_events_v2_ready() const noexcept { return client_.detail_events_v2_ready(); }
    [[nodiscard]] bool detail_events_v3_ready() const noexcept { return client_.detail_events_v3_ready(); }
    [[nodiscard]] bool activation_events_ready() const noexcept { return client_.activation_events_ready(); }
    [[nodiscard]] bool perk_events_ready() const noexcept { return client_.perk_events_ready(); }
    [[nodiscard]] bool illness_events_ready() const noexcept { return client_.illness_events_ready(); }
    [[nodiscard]] bool magazine_events_ready() const noexcept { return client_.magazine_events_ready(); }
    [[nodiscard]] bool speech_events_ready() const noexcept { return client_.speech_events_ready(); }
    [[nodiscard]] bool discovery_events_ready() const noexcept { return client_.discovery_events_ready(); }
    [[nodiscard]] bool radstorm_events_ready() const noexcept { return client_.radstorm_events_ready(); }
    [[nodiscard]] std::uint32_t pickup_min_caps() const noexcept { return client_.pickup_min_caps(); }
    [[nodiscard]] std::uint64_t dropped_world_events() const noexcept { return observations_.dropped_world_events(); }
    [[nodiscard]] std::uint64_t next_world_event_serial() noexcept { return observations_.next_world_event_serial(); }
    [[nodiscard]] bool observe_world_events(Snapshot scene, std::vector<core::WorldEvent> events) {
        return observations_.observe_world_events(std::move(scene), std::move(events));
    }
    void pump_world_events() { observations_.pump_world_events(); }

    [[nodiscard]] bool player_event_sample_due(core::SnapshotClock::time_point now) {
        return observations_.player_event_sample_due(now);
    }

    [[nodiscard]] std::optional<core::CombatantIdentity> enemy_awareness_capture_target(
        core::SnapshotClock::time_point now,bool player_in_combat) {
        return observations_.enemy_awareness_capture_target(now, player_in_combat);
    }
    void observe_enemy_awareness(const core::CombatantIdentity& owner,const core::EnemyAwarenessSnapshot& captured,
                                 std::uint64_t generation,core::SnapshotClock::time_point now) {
        observations_.observe_enemy_awareness(owner, captured, generation, now);
    }

    void observe_player_events(std::optional<core::PlayerEventSample> sample) {
        if (configuration_.behavior.companion_combat_comments && (!sample || sample->in_combat)) {
            observations_.discard_combat_reactions();
            cancel_companion_remark();
        }
        observations_.observe_player_events(std::move(sample));
    }
    [[nodiscard]] std::array<std::uint64_t, 2> player_event_health() const noexcept { return observations_.player_event_health(); }
    [[nodiscard]] bool publish_player_event(Snapshot snapshot) { return observations_.publish_player_event(std::move(snapshot)); }

    // A retained target (the menu wheel's recipient) is activated/deactivated only while it is still that actor; it never retargets.
    [[nodiscard]] bool activate_target(Snapshot snapshot, bool manual, const integration::PromptTarget* retained = nullptr,
                                       ActivationTriggers::ManualAction action = ActivationTriggers::ManualAction::toggle) {
        if (!snapshot || !client_.ready() || runtime_paused_.load(std::memory_order_acquire)) {
            return false;
        }
        if (!manual && !activation_.deactivation_sync_ready()) return false;
        const bool flat_automatic=!manual&&snapshot->variant()==core::RuntimeVariant::flat;
        if(flat_automatic&&(!activation_.automatic_current(snapshot)||!speech_.captions_idle()||snapshot->game_time_ticks()==0))return false;
        // Ambient activation must not fill the request queue while a reply or
        // speech is outstanding. Keep current-turn admission available to input.
        if (!manual && ((flat_automatic?player_voice_active():dialogue_.recording()) || actions_.active() != 0 ||
                        requests_.responses() != 0 ||
                        speech_.jobs_active() || !speech_.playback_idle())) {
            return false;
        }
        auto target = dialogue_.selected_target(*snapshot, !manual, manual ? retained : nullptr, manual);
        if (!target) {
            if (!manual) activation_.forget_automatic_target(snapshot->variant());
            if (manual) push_notification("SYNTH could not find an eligible target to activate");
            return false;
        }
        const auto actor = identity(*target);
        // ActivationTriggers owns cadence, enrichment, the request and its ACK; only a manual turn is replaced.
        return activation_.submit_activation(std::move(snapshot), actor, manual,
                                             [this, &actor] { return begin_player_turn(actor_key(actor), false, actions::confirm::Interrupt::new_line); },
                                             action);
    }

    // Combat cancels one response owner (respecting combat-dialogue policy), releasing holds and pending rechat.
    void interrupt_dialogue_for_combat() {
        if (!cancels_dialogue_on_combat()) return;
        cancel_voice_capture();
        conversation_holds_.release_for_combat();
        clear_pre_reply_voice_holds();
        speech_.cancel_filler();
        auto actor = dialogue_.external_owner();
        // An interrupted unfinished microphone turn must not retain an unresolved target lock.
        if (actor && actor->empty()) actor.reset();
        (void)begin_player_turn(actor.value_or(""));
        dialogue_.begin_external(std::move(actor));
        mark_activity();
        push_notification("SYNTH combat started; active dialogue cancelled");
    }

    void hard_halt() noexcept {
        cancel_auto_portrait("hard_halt");
        clear_pre_reply_voice_holds();
        rotate_recent_owner(false);
        ChatPanel::get().clearRecent(cancellation_.token().generation().value());
        terminal_.store(true, std::memory_order_release);
        CharacterPlacement::get().cancelPending();
        attention_.clear();
        observations_.clear_enemy_awareness();
        halting_.store(true, std::memory_order_release);
        dialogue_.cancel_microphone();
        transport_.cancel_all();
        speech_.halt_playback();
        dispatcher_.discard_pending();
        (void)network_.discard_pending();
        (void)speech_.discard_pending_jobs();
        actions_.clear();
        rechat_.clear();
        reading_.clear();
        dialogue_.clear_cooldowns();
        const auto submitted = network_.try_submit(
            "network", tasks::TaskClass::current_turn,
            tasks::TaskLanes::Clock::now() + std::chrono::seconds{2}, cancellation_.token(),
            tasks::TaskLanes::track_activity(halt_requests_, [this](const core::CancellationToken&) {
                try {
                    const auto outcome = client_.hard_halt();
                    push_notification(outcome.status == RequestStatus::complete
                                          ? "SYNTH dialogue halted"
                                          : "SYNTH halted locally; server halt was not acknowledged");
                } catch (const std::exception& error) {
                    push_notification(std::string{"SYNTH halt: "} + error.what());
                }
            }));
        if (submitted != tasks::SubmitResult::accepted) {
            push_notification("SYNTH halted locally; server halt could not be queued");
        }
    }

    // Explicit player cancel (the CancelConversation hotkey): drops the live conversation's local work like a
    // superseding line does (queued speech is skipped, the line being spoken is cut off, actions and rechat are
    // cleared) and tells the server to stop that conversation's in-flight work. Unlike a halt the session keeps
    // running, and the next player request starts a new conversation. Needs the negotiated dialogue.conversation
    // capability; without it nothing happens, so the released halt and interrupt behaviour is unchanged.
    void cancel_conversation() noexcept {
        clear_pre_reply_voice_holds();
        try {
            // The id is retired and captured here, on the game thread at the key press; the network task only names it.
            auto ended = client_.end_conversation_for_cancel();
            if (!ended) return;
            (void)begin_player_turn();
            const auto submitted = network_.try_submit(
                "network", tasks::TaskClass::current_turn,
                tasks::TaskLanes::Clock::now() + std::chrono::seconds{2}, cancellation_.token(),
                [this, id = std::move(*ended)](const core::CancellationToken&) {
                    try {
                        const auto outcome = client_.cancel_conversation(id);
                        if (outcome && outcome->status != RequestStatus::complete && outcome->status != RequestStatus::cancelled)
                            push_notification("SYNTH conversation stopped locally; server cancellation was not acknowledged");
                    } catch (const std::exception&) {
                        push_notification("SYNTH conversation stopped locally; server cancellation failed");
                    }
                });
            if (submitted != tasks::SubmitResult::accepted)
                push_notification("SYNTH conversation stopped locally; server cancellation could not be queued");
            else push_notification("SYNTH conversation cancelled");
        } catch (...) {}
    }

    template <class Present>
    void drain_notifications(Present&& present) { notifications_.drain(std::forward<Present>(present)); }

    [[nodiscard]] const config::Config& configuration() const noexcept { return configuration_; }
    // Settings > Conversations > Cancel On Player Combat when set on the web, otherwise the game's own setting.
    [[nodiscard]] bool cancels_dialogue_on_combat() const noexcept {
        const auto timing = client_.speech_timing();
        return timing ? timing->cancel_on_combat.value_or(configuration_.behavior.cancel_dialogue_on_combat)
                      : configuration_.behavior.cancel_dialogue_on_combat;
    }

    // Whether the open mic is on: Settings > Conversations when set there, otherwise the game's own setting.
    [[nodiscard]] bool open_mic_enabled() const noexcept { return dialogue_.open_mic_rules().enabled; }
    // Whether the host must pump the open mic: also once it was switched off, until its last recording has closed.
    [[nodiscard]] bool open_mic_wanted() const noexcept {
        return open_mic_enabled() || capture_owner() == CaptureOwner::open_mic;
    }
    // Game thread, every frame: Settings > Conversations > Pause In Combat follows the player's combat.
    void observe_player_combat(bool in_combat) noexcept { player_in_combat_ = in_combat; }

    using ControlState = ServerControl::State;

    // Game thread only. The opening token belongs to this save-bound session, even across a same-save reload.
    [[nodiscard]] std::optional<protocol_native::PlayerMood> player_mood(const core::CancellationToken& opening) const {
        if (terminal_.load() || halting_.load() || opening.is_cancelled() || !cancellation_.contains(opening) ||
            !client_.player_mood_ready()) return std::nullopt;
        return player_mood_;
    }
    [[nodiscard]] bool select_player_mood(const core::CancellationToken& opening, std::string_view key,
                                          std::string_view draft = {}) {
        return player_mood(opening).has_value() && player_mood_.select(key, draft);
    }

    [[nodiscard]] ControlState control_state() const { return server_control_.state(); }

    [[nodiscard]] std::optional<integration::PromptTarget> prepare_control_target(const Snapshot& snapshot) {
        return server_control_.prepare_target(snapshot);
    }

    struct NpcEditorTarget final {
        core::CancellationToken session;
        std::uint32_t form;
        protocol_native::Identity actor;
    };

    // Freeze the menu-open pick. An unresolved pick must never silently edit another actor.
    [[nodiscard]] std::optional<NpcEditorTarget> prepare_editor_target(const Snapshot& snapshot) {
        const auto token = cancellation_.token();
        if (!snapshot || token.is_cancelled() || snapshot->generation() != token.generation() ||
            terminal_.load(std::memory_order_acquire)) return {};
        if (snapshot->picked_actor_form_id().value_or(0) != 0) {
            const auto pointed = PlayerDialogue::pointed_subject(*snapshot);
            return pointed ? editor_identity(*pointed) : std::nullopt;
        }
        if (!last_addressed_ || last_addressed_->actor.playthrough_id != snapshot->player().playthrough_id()) return {};
        return last_addressed_;
    }

    // Network worker: the post-load sync first, then retirements, then up to 8 registration batches of 32.
    void flush_runtime_actors(const std::string& playthrough_id) noexcept {
        auto& store = core::runtime_actor_store();
        try {
            if (auto sync = store.take_sync()) {
                bool delivered{};
                try {
                    (void)client_.send_runtime_actor([&](const protocol_native::EventContext& context) {
                        return protocol_native::encode_runtime_actor_sync(context, playthrough_id, *sync); }, delivered);
                } catch (...) {}
                if (!delivered) store.sync_failed();
            }
            for (unsigned count = 0; count < 32; ++count) {
                const auto retirement = store.take_retirement();
                if (!retirement) break;
                bool delivered{};
                try {
                    (void)client_.send_runtime_actor([&](const protocol_native::EventContext& context) {
                        return protocol_native::encode_runtime_actor_retire(context, playthrough_id, *retirement); }, delivered);
                } catch (...) {}
            }
            for (unsigned round = 0; round < 8; ++round) {
                auto batch = store.take_registrations();
                if (batch.empty()) break;
                bool delivered{};
                std::vector<protocol_native::RuntimeActorResult> results;
                try {
                    results = client_.send_runtime_actor([&](const protocol_native::EventContext& context) {
                        return protocol_native::encode_runtime_actor_register(context, playthrough_id, batch); }, delivered);
                } catch (...) {}
                if (!delivered) {
                    store.requeue_registrations(std::move(batch));
                    break;
                }
                for (const auto& result : results)
                    if (result.operation == "register") store.answered(result.runtime_actor_id, result.status, result.reason);
            }
        } catch (...) {}
    }

    // The game finished writing a save: one best-effort signal on the network lane. Dropped when the session is ending,
    // the lane is full or the server does not take it; the save itself never depends on it.
    void notify_save_created(std::string playthrough_id) noexcept {
        try {
            if (terminal_.load(std::memory_order_acquire) || !runtime::social_id(playthrough_id)) return;
            (void)network_.try_submit(
                "network", tasks::TaskClass::background,
                tasks::TaskLanes::Clock::now() + std::chrono::seconds{10}, cancellation_.token(),
                [this, id = std::move(playthrough_id)](const core::CancellationToken&) {
                    try { (void)client_.send_save_created(id); } catch (...) {}
                });
        } catch (...) {}
    }

    // session.save_rollback, game thread, every frame. Once per loaded save, after its anchored context is acknowledged, one
    // network task checks for history recorded after that save. The offer is shown through `ask` once the player is free
    // (`clear`: no menu, not in combat); the answer goes back on the network lane. Nothing blocks the frame.
    void pump_save_rollback(std::string playthrough_id, std::uint64_t generation, bool clear,
                            const std::function<void(const RollbackPrompt::Offer&)>& ask) noexcept {
        try {
            if (terminal_.load(std::memory_order_acquire) || !runtime::social_id(playthrough_id) || generation == 0) return;
            auto& prompt = RollbackPrompt::get();
            if (context_.anchor_acknowledged_generation() == generation &&
                rollback_checked_generation_.exchange(generation, std::memory_order_acq_rel) != generation) {
                (void)network_.try_submit(
                    "network", tasks::TaskClass::background, tasks::TaskLanes::Clock::now() + std::chrono::seconds{10},
                    cancellation_.token(), [this, id = playthrough_id, generation](const core::CancellationToken&) {
                        try {
                            if (const auto offer = client_.send_save_rollback(id, "check"))
                                RollbackPrompt::get().offer({generation, offer->events, offer->through, false, offer->days, offer->memories}, RollbackPrompt::Clock::now());
                        } catch (...) {}
                    });
            }
            if (const auto shown = prompt.poll(generation, clear, RollbackPrompt::Clock::now())) ask(*shown);
            if (const auto answer = prompt.take_answer(generation)) {
                const auto decision = answer->decision == RollbackPrompt::Decision::discard ? "delete" : "keep";
                (void)network_.try_submit(
                    "network", tasks::TaskClass::background, tasks::TaskLanes::Clock::now() + std::chrono::seconds{10},
                    cancellation_.token(), [this, id = std::move(playthrough_id), decision, through = answer->offer.through](const core::CancellationToken&) {
                        try { (void)client_.send_save_rollback(id, decision, through); } catch (...) {}
                    });
            }
        } catch (...) {}
    }

    // In-game chat panel (P48), game thread, every frame: binds the generation, then takes the window's one waiting order.
    // History, Delete and the scene note run as one background network task each. Continue Speaking waits here until the
    // chat window has closed (an open window pauses the runtime), then runs on a snapshot from `capture`; a refusal becomes
    // a notification. Every other answer, including a refusal, is published back to the panel. Nothing blocks the frame.
    void pump_chat_panel(std::string playthrough_id, std::uint64_t generation, const std::function<Snapshot()>& capture) noexcept {
        try {
            auto& panel = ChatPanel::get();
            panel.bind(terminal_.load(std::memory_order_acquire) ? 0 : generation);
            if (continue_pending_ && (continue_pending_->first != generation || !runtime_paused())) {
                const auto [asked, form_id] = *continue_pending_;
                continue_pending_.reset();
                if (asked == generation) {
                    auto refusal = continue_speaking(capture(), form_id);
                    if (!refusal.empty()) push_notification("SYNTH: " + refusal);
                    panel.publishMessage(generation, std::move(refusal));
                }
            }
            auto request = panel.take(generation);
            if (!request) return;
            if (request->order == ChatPanel::Order::continue_speaking) {
                continue_pending_.emplace(generation, request->formId);
                return;
            }
            const auto unavailable = [&](const char* reason) {
                if (request->order == ChatPanel::Order::save_note || request->order == ChatPanel::Order::clear_note)
                    panel.publishNoteError(*request, reason);
                else panel.publishMessage(generation, reason);
            };
            if (!client_.ready() || !runtime::social_id(playthrough_id)) {
                unavailable("SYNTH is not connected to the server.");
                return;
            }
            const auto token = cancellation_.token();
            const auto receipt = transport_.supports_direct_menu() && client_.paired_menu_routes_ready()
                ? client_.latest_context(token.generation()) : SynthClient::ContextReceipt{};
            const auto submitted = network_.try_submit(
                "network", tasks::TaskClass::background, tasks::TaskLanes::Clock::now() + std::chrono::seconds{15},
                token, [this, receipt, token, id = std::move(playthrough_id), generation, order = *request](const core::CancellationToken&) {
                    auto& panel = ChatPanel::get();
                    bool handling_note = order.order == ChatPanel::Order::save_note || order.order == ChatPanel::Order::clear_note;
                    try {
                        const auto& session = client_.runtime_session_id();
                        const auto refused = [&](int status) {
                            panel.publishMessage(generation, status == 409 ? "The server no longer sees this load. Try again in a moment."
                                                                           : "The server did not answer. Try again.");
                        };
                        if (order.order == ChatPanel::Order::delete_line) {
                            const auto [status, body] = client_.post_chat_panel("context/history-delete",
                                ChatPanel::encodeHistoryDelete(id, session, order.eventId));
                            const auto kept = status == 200 ? ChatPanel::decodeDeleted(body, order.eventId) : std::nullopt;
                            if (!kept) return refused(status);
                            // Local captions have no history event IDs. Drop the preview on confirmed deletion.
                            if (kept->empty()) panel.clearRecent(generation);
                            else panel.publishMessage(generation, *kept == "earlier_load"
                                ? "That line belongs to the loaded save, so it stays." : "That line could not be deleted: other records use it.");
                        }
                        if (handling_note) {
                            if (!receipt) return panel.publishNoteError(order, "Scene notes need an acknowledged local session.");
                            const auto [status, body] = client_.post_scene_note(
                                order.order == ChatPanel::Order::save_note ? "scene.note.save" : "scene.note.clear",
                                id, generation, order.text, receipt, token);
                            const auto note = status == 200 ? ChatPanel::decodeNote(body) : std::nullopt;
                            if (status == 400)
                                return panel.publishNoteError(order, "Notes are one line of up to 500 characters.");
                            if (!note || (order.order == ChatPanel::Order::clear_note) != note->text.empty())
                                return panel.publishNoteError(order, "The scene note change was not confirmed. Refresh before trying again.");
                            panel.publishNote(order, *note);
                            return;
                        }
                        // Refresh, and after a delete: the history, then the scene note.
                        const auto [status, body] = client_.post_chat_panel("context/history", ChatPanel::encodeHistoryRead(id, session));
                        auto history = status == 200 ? ChatPanel::decodeHistory(body, session) : std::nullopt;
                        if (!history) return refused(status);
                        panel.publishHistory(generation, std::move(*history));
                        if (!receipt || token.is_cancelled() || !client_.paired_menu_routes_ready() || !transport_.supports_direct_menu()) return;
                        handling_note = true;
                        const auto [note_status, note_body] = client_.post_scene_note("scene.note.read", id, generation, {}, receipt, token);
                        if (const auto note = note_status == 200 ? ChatPanel::decodeNote(note_body) : std::nullopt)
                            panel.publishNote(order, *note);
                        else panel.publishNoteError(order, "The scene note could not be refreshed.");
                    } catch (...) {
                        if (handling_note) return panel.publishNoteError(order, "The scene note request was not confirmed.");
                        panel.publishMessage(generation, "The server did not answer. Try again.");
                    }
                });
            if (submitted != tasks::SubmitResult::accepted) unavailable("SYNTH is busy. Try again in a moment.");
        } catch (...) {}
    }

    // Continue Speaking (P48), game thread: asks the NPC the player addresses - argument form_id (the chat window's target),
    // else the pointed NPC - to keep talking, through the external_reaction trigger. Only an idle pipeline admits it, so it
    // never cuts into a reply. Returns the line to show the player: empty when it was sent.
    [[nodiscard]] std::string continue_speaking(Snapshot snapshot, std::uint32_t form_id = 0) {
        if (!snapshot || !client_.ready() || snapshot->generation() != cancellation_.token().generation()) return "SYNTH is not ready yet.";
        if (!external_ready()) return "Wait until the current reply has finished.";
        if (form_id == 0) {
            const auto pointed = PlayerDialogue::pointed_subject(*snapshot);
            if (!pointed) return "Look at the NPC you want to keep talking.";
            form_id = pointed->identity().form().form_id();
        }
        const auto* selected = dialogue_.external_actor(*snapshot, form_id, core::SnapshotClock::now());
        if (!selected) return "That NPC cannot talk right now.";
        if (!activation_.queue_context_trigger("external_reaction", identity(*selected), std::move(snapshot), "continue speaking failed",
                std::string{"Keep talking. Carry on from your last line with your next thought, without repeating what you already said."}))
            return "SYNTH is busy. Try again in a moment.";
        mark_activity();
        return {};
    }

    // Status HUD (P48), game thread: connection, the NPC speaking now, replies still being written and requests waiting.
    [[nodiscard]] ChatPanel::Status chat_status() const {
        ChatPanel::Status status{true, client_.ready() && !terminal_.load(std::memory_order_acquire), {}, requests_.responses(), 0};
        status.privateChat = composing_.load(std::memory_order_acquire) && narrator_.talking();
        if (const auto frame = speech_.playback_frame(); frame && frame->caption) status.speaker = frame->caption->speaker;
        for (const auto& lane : network_.health().lanes) status.queued += lane.pending_background + lane.pending_current_turn;
        return status;
    }

    // Object NPCs (npc.object.v1), game thread: drain creation hooks, honor settings wake hints, and list once per session.
    void pump_object_npcs(const std::string& playthrough_id) noexcept {
        try {
            if (const auto wakes = client_.wake_signal().object_npc_settings_refresh_requests();
                wakes != object_npc_wakes_seen_) {
                object_npc_wakes_seen_ = wakes;
                object_npcs_.request_refresh();
            }
            object_npcs_.pump(playthrough_id);
        } catch (...) {}
    }

    // Plugin settings sync (PLG-B), game thread: fetches GET /api/v1/extensions?fields=sync once when the
    // session connects, again whenever wake topic extensions.settings_changed arrives or an in-game change asks
    // for a refresh, and drains any resulting SettingsChanged notifications on the game thread.
    void request_plugin_sync_refresh() noexcept {
        plugin_sync_dirty_.store(true, std::memory_order_release);
    }

    void pump_plugin_sync(std::function<void(const PluginSync::SettingsChangedNotification&)> on_changed = {}) noexcept {
        try {
            if (terminal_.load(std::memory_order_acquire) || cancellation_.is_cancelled()) return;
            if (const auto wakes = client_.wake_signal().plugin_settings_refresh_requests();
                wakes != plugin_sync_wakes_seen_) {
                plugin_sync_wakes_seen_ = wakes;
                plugin_sync_dirty_.store(true, std::memory_order_release);
            }
            if (client_.ready() && !plugin_sync_started_) {
                plugin_sync_started_ = true;
                plugin_sync_dirty_.store(true, std::memory_order_release);
            }
            if (client_.ready() &&
                plugin_sync_dirty_.load(std::memory_order_acquire) &&
                !plugin_sync_in_flight_.exchange(true, std::memory_order_acq_rel)) {
                plugin_sync_dirty_.store(false, std::memory_order_release);
                struct ClearFlag final {
                    std::atomic_bool& flag;
                    ~ClearFlag() { flag.store(false, std::memory_order_release); }
                };
                const auto submitted = network_.try_submit("network", tasks::TaskClass::background,
                    tasks::TaskLanes::Clock::now() + std::chrono::seconds{30}, cancellation_.token(),
                    [this, clear = std::make_shared<ClearFlag>(plugin_sync_in_flight_)](const core::CancellationToken& token) {
                        if (token.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                        const Cancelled cancelled = [this, token] {
                            return token.is_cancelled() || terminal_.load(std::memory_order_acquire);
                        };
                        const auto sync_epoch = PluginSync::get().cache_epoch();
                        const auto response = PluginSettingsClient::get_sync_snapshot(transport_, cancelled);
                        if (response.ok() && !cancelled()) {
                            (void)PluginSync::get().apply_sync_snapshot(*response.body, sync_epoch);
                        }
                    });
                if (submitted != tasks::SubmitResult::accepted) {
                    plugin_sync_dirty_.store(true, std::memory_order_release);
                }
            }
            const auto notifications = PluginSync::get().take_pending_notifications();
            for (const auto& note : notifications) {
                if (on_changed) on_changed(note);
                else PluginSync::get().dispatch_listeners(note);
            }
        } catch (...) {}
    }

    [[nodiscard]] const std::string& server_base_url() const noexcept { return configuration_.server.base_url; }
    [[nodiscard]] std::uint32_t server_connect_timeout_ms() const noexcept { return configuration_.server.connect_timeout_ms; }

    // Builds an embeddable plugin web page URL from a validated page.path returned by /api/v1/extensions.
    [[nodiscard]] std::string plugin_page_url(std::string_view page_path) const {
        if (!PluginSettingsClient::is_safe_plugin_web_page_path(page_path)) return {};
        return configuration_.server.base_url + "ui/" + std::string{page_path} + "?synth_embed=1";
    }

    [[nodiscard]] bool object_npcs_ready() const noexcept { return client_.object_npcs_ready(); }
    [[nodiscard]] bool has_object_npcs() const { return object_npcs_.has_entries(); }
    [[nodiscard]] bool is_private_object_actor(const protocol_native::Identity& actor) const {
        return object_npcs_.is_private_actor(actor);
    }
    [[nodiscard]] bool has_active_object_reply_watch() const { return object_npcs_.has_active_reply_watch(); }
    bool on_object_npc_changed(std::uint32_t ref_form_id, std::uint32_t base_form_id) {
        const auto cancelled = object_npcs_.on_object_changed(
            ref_form_id, base_form_id, cancellation_.token().generation());
        const bool rechat_cancelled = rechat_.on_object_changed(ref_form_id, base_form_id);
        return cancelled.matched || rechat_cancelled;
    }
    void refresh_object_npc_names(runtime::IFalloutRuntime& runtime, const Snapshot& snapshot) noexcept {
        try {
            if (!snapshot || snapshot->generation() != cancellation_.token().generation()) return;
            object_npcs_.refresh_world_names(*snapshot,
                [&runtime](std::uint32_t ref_form_id, std::string_view wanted_name, std::string* previous_name) {
                    return runtime.apply_object_display_name(ref_form_id, wanted_name, previous_name);
                });
        } catch (...) {}
    }
    [[nodiscard]] std::vector<std::string> object_npc_names_for_base(
        std::uint32_t base_form_id, const std::vector<core::LoadedPlugin>& plugins) const {
        return object_npcs_.candidate_names_for_base(base_form_id, plugins);
    }
    bool on_object_npc_dropped(std::uint32_t base_form_id, const std::vector<core::LoadedPlugin>& plugins,
                               const std::vector<ObjectNpcs::DroppedItemCandidate>& candidates,
                               const core::RuntimeSnapshot* snapshot = nullptr) {
        return object_npcs_.on_dropped(base_form_id, plugins, candidates, snapshot);
    }
    // The launcher's Item NPC panel, game thread: the items it offers, and its Create NPC for one of them.
    [[nodiscard]] std::vector<core::TalkingObjectCandidate> item_npc_choices(const core::RuntimeSnapshot& snapshot) const {
        return object_npcs_.menu_items(snapshot, talking_object_bindings());
    }
    [[nodiscard]] std::string make_item_npc(const Snapshot& snapshot, ObjectNpcs::Command command,
                                            const core::TalkingObjectIdentity& chosen) {
        return object_npcs_.make_chosen(snapshot, std::move(command), chosen, talking_object_bindings());
    }
    [[nodiscard]] std::vector<protocol_native::NarratorObjectRef> talking_object_bindings() const {
        std::vector<protocol_native::NarratorObjectRef> talking;
        for (const auto& bound : narrator_.view().state.objects) talking.push_back(bound.object);
        return talking;
    }

    // identity.runtime_actors, game thread: when names, retirements or a post-load sync are queued, one network task sends
    // them (at most one submission a second). A failed send puts registrations and the sync back; nothing blocks the frame.
    void pump_runtime_actors(std::string playthrough_id) noexcept {
        try {
            if (terminal_.load(std::memory_order_acquire) || !client_.runtime_actors_ready() ||
                !runtime::social_id(playthrough_id) || !core::runtime_actor_store().has_work()) return;
            const auto now = std::chrono::steady_clock::now().time_since_epoch().count();
            auto last = runtime_actor_submitted_.load(std::memory_order_acquire);
            if (now - last < std::chrono::steady_clock::duration{std::chrono::seconds{1}}.count() ||
                !runtime_actor_submitted_.compare_exchange_strong(last, now, std::memory_order_acq_rel)) return;
            (void)network_.try_submit(
                "network", tasks::TaskClass::background,
                tasks::TaskLanes::Clock::now() + std::chrono::seconds{30}, cancellation_.token(),
                [this, id = std::move(playthrough_id)](const core::CancellationToken&) { flush_runtime_actors(id); });
        } catch (...) {}
    }

    // Game thread, once per frame: starts, paces and finishes the location catalog export (LocationCatalogSync).
    void pump_location_catalog(runtime::IFalloutRuntime& runtime, std::string_view playthrough_id) {
        location_sync_.pump(runtime, playthrough_id, LocationCatalogSync::Clock::now());
    }

    // Game thread, with the snapshot about to be published: upserts a location the session enters for the first time.
    void note_location_entry(runtime::IFalloutRuntime& runtime, const Snapshot& snapshot) {
        if (snapshot && snapshot->generation() == cancellation_.token().generation()) location_sync_.note_entry(runtime, *snapshot);
    }

    // Game thread (flat pump): whether Voice My Dialogue Choices needs the dialogue sampler (PlayerMenuVoice).
    [[nodiscard]] bool player_menu_voice_wanted(std::uint64_t generation, bool dialogue_open) {
        return generation == cancellation_.token().generation().value() && connection_ready() &&
            menu_voice_.wanted(generation, dialogue_open, PlayerMenuVoice::Clock::now());
    }

    // Game thread (flat pump), with the sampler's player line: true while its stock voice must stay muted.
    [[nodiscard]] bool observe_player_menu_voice(std::uint64_t generation, std::optional<unsigned> player_info,
                                                 std::string_view text, bool goodbye, bool npc_line) {
        return menu_voice_.observe(generation, player_info, text, goodbye, npc_line, PlayerMenuVoice::Clock::now());
    }

    // Game thread (flat pump): whether Voice Silent Game Lines needs the dialogue sampler (SilentLineVoice).
    [[nodiscard]] bool silent_lines_wanted(std::uint64_t generation) const {
        return generation == cancellation_.token().generation().value() && connection_ready() && client_.silent_lines();
    }

    // Game thread (flat pump), only while wanted: true while Hold Next Choice must hold new dialogue menu presses.
    [[nodiscard]] bool observe_silent_line(std::uint64_t generation, SilentLineVoice::Observed seen) {
        const auto grant = client_.silent_lines();
        if (!grant) return false;
        if (seen.line && dubs_.covers(*seen.line)) seen.silent.reset();
        const bool free = !halting() && !composing_.load() && !dialogue_.recording() && !requests_.responses() &&
            !speech_.jobs_active() && speech_.captions_idle();
        return silent_lines_.observe(generation, *grant, seen, free, SilentLineVoice::Clock::now());
    }

    // Game thread, with a periodic snapshot: reports one item without a known description (ItemDescriptionSync).
    void note_item_descriptions(runtime::IFalloutRuntime& runtime, const Snapshot& snapshot) {
        if (snapshot && snapshot->generation() == cancellation_.token().generation())
            item_descriptions_.note(runtime, *snapshot, ItemDescriptionSync::Clock::now());
    }

    // Game thread: the Control menu's Send Locations row; returns the line the menu shows.
    [[nodiscard]] std::string request_location_export(const runtime::IFalloutRuntime& runtime) {
        return location_sync_.request_manual(runtime);
    }

    [[nodiscard]] std::string location_export_status() const { return location_sync_.status(); }
    [[nodiscard]] bool location_export_running() const noexcept { return location_sync_.running(); }

    // Game thread: the Utilities Send Locations card's Start and Stop, and what it shows.
    bool start_location_export() { return location_sync_.start_manual(); }
    bool stop_location_export() noexcept { return location_sync_.stop_manual(); }
    [[nodiscard]] utilities::LocationReadback location_readback() const {
        return connection_ready() ? location_sync_.readback() : utilities::LocationReadback{};
    }

    // Game thread: the Utilities Initialize SYNTH card. The run is pumped once per frame (pump_initialize).
    bool start_initialize() {
        return connection_ready() && initialize_.start(utilities::InitializeSynth::Clock::now());
    }
    bool stop_initialize() {
        auto [locations, voices] = initialize_ports();
        return initialize_.stop(locations, voices);
    }
    void pump_initialize() {
        auto [locations, voices] = initialize_ports();
        initialize_.pump(locations, voices, utilities::InitializeSynth::Clock::now());
    }
    [[nodiscard]] utilities::InitializeReadback initialize_readback() const { return initialize_.readback(connection_ready()); }

    // Any thread: the Utilities Stop AI Quests card (control.ai_quests). The answer arrives on a network worker.
    bool stop_ai_quests() { return server_control_.request_ai_quest_stop(); }
    [[nodiscard]] utilities::QuestStopReadback quest_stop_readback() const { return server_control_.ai_quest_stop(); }

    // Game thread: the Utilities Custom Location card (place_editor). The answer arrives on a network worker.
    bool place_action(utilities::CustomLocation::Request request) { return custom_location_.start(std::move(request)); }
    [[nodiscard]] utilities::PlaceReadback place_readback() const { return custom_location_.readback(); }

    [[nodiscard]] bool request_control(std::string setting = "status", std::string value = "") {
        return server_control_.request(std::move(setting), std::move(value));
    }

    [[nodiscard]] std::optional<std::string> audience_refusal(std::string_view value) const {
        return server_control_.audience_refusal(value);
    }

    [[nodiscard]] std::optional<audio::PlaybackFrame> playback_frame() const noexcept {
        return speech_.playback_frame();
    }

    // Game thread, flat head tracking: the NPC a player line was sent to and the player, while it waits for its reply.
    [[nodiscard]] std::optional<PlayerAttention::Pair> attention(const core::CancellationToken* playing,
                                                                 std::uint64_t generation, PlayerAttention::Clock::time_point now) {
        return attention_.pump(playing, generation, now);
    }

    // Release local speech synchronously before coordinator retirement; no network or worker joins.
    [[nodiscard]] bool stop_local_speech(runtime::IFalloutRuntime& runtime, bool discard = false) noexcept {
        return speech_.stop_on_game_thread(runtime, discard);
    }

    [[nodiscard]] presentation::DialogueCaptions::Caption subtitle_frame(
        std::uint64_t generation, const std::optional<audio::PlaybackFrame>& playback,
        bool hidden, core::SnapshotClock::time_point now) {
        return speech_.subtitle_frame(generation, playback,
                                      hidden || composing_.load(std::memory_order_acquire) || terminal_.load(std::memory_order_acquire), now);
    }

    void set_composing(bool composing) {
        if (composing) {
            line_sent_while_composing_ = false;
            if (configuration_.behavior.companion_combat_comments) {
                observations_.discard_combat_reactions();
                cancel_companion_remark();
            }
        } else {
            conversation_holds_.on_chat_closed(line_sent_while_composing_);
            line_sent_while_composing_ = false;
        }
        composing_.store(composing, std::memory_order_release);
        speech_.set_paused(composing || runtime_paused());
    }

    [[nodiscard]] bool dubs_enabled() const noexcept { return dubs_.enabled(); }

    // Only this session's game pump owns the slot. A denied start is never deferred.
    void observe_dub(std::uint64_t generation, const core::DialogueLine* line, bool absent,
                     std::string_view voice, bool allowed) {
        const bool quiet = allowed && line && !voice.empty() && connection_ready() && !halting() &&
            !runtime_paused_.load() && !composing_.load() && !dialogue_.recording() && !requests_.responses() &&
            !speech_.jobs_active() && speech_.captions_idle() &&
            !MouthBusy::get().is_busy(line->speaker.form_id, generation) &&
            !ActorLocks::get().is_speech_locked(line->speaker.form_id, generation);
        const auto decision = dubs_.observe(generation, line, absent, voice, quiet);
        if (decision.change != AuthoredDubs::Change::keep) speech_.stop_dub();
        if (decision.change == AuthoredDubs::Change::start) speech_.start_dub(current_turn_token(), *decision.samples);
    }

    // Dialogue-only interruption leaves the connection and runtime session alive.
    void stop_dialogue() {
        if (terminal_.load(std::memory_order_acquire)) return;
        clear_pre_reply_voice_holds();
        speech_.stop_dub();
        speech_.clear_player_echo();
        silent_lines_.clear();
        observations_.clear_enemy_awareness();
        cancel_voice_capture();
        actions_.stop_wait();
        social_.stop(false);
        (void)begin_player_turn();
        mark_activity();
    }

    void set_runtime_paused(bool paused) {
        if (paused && configuration_.behavior.companion_combat_comments) {
            observations_.discard_combat_reactions();
            cancel_companion_remark();
        }
        const auto previous = runtime_paused_.exchange(paused, std::memory_order_acq_rel);
        if (paused && !previous) rechat_.on_pause_started();
        speech_.set_paused(paused || composing_.load(std::memory_order_acquire));
        if (previous == paused) return;
        // Menu pause drops voice capture; offline Afterglow portrait renders wait cleanly across pause.
        // Resuming moves the bored clock past the paused span.
        const auto now = core::SnapshotClock::now();
        if (paused) {
            runtime_paused_since_.store(now.time_since_epoch().count(), std::memory_order_release);
            cancel_voice_capture();
        } else {
            const core::SnapshotClock::time_point since{
                core::SnapshotClock::duration{runtime_paused_since_.load(std::memory_order_acquire)}};
            activation_.extend_activity(now - since);
        }
    }

    [[nodiscard]] bool runtime_paused() const noexcept {
        return runtime_paused_.load(std::memory_order_acquire);
    }

    // Admit one observed quest change without waiting on worker locks or activating a new NPC.
    [[nodiscard]] bool maybe_trigger_quest_reaction(Snapshot snapshot, core::SnapshotClock::time_point now) {
        if (!snapshot || !client_.quest_reactions_ready() ||
            dialogue_.recording() || runtime_paused_.load(std::memory_order_acquire) ||
            terminal_.load(std::memory_order_acquire) || !client_.ready() || !speech_.playback_idle() ||
            speech_.jobs_active() || requests_.responses() != 0 ||
            actions_.active() != 0) return false;
        const auto previous_sequence = context_.quest_reaction_sequence(*snapshot);
        if (!previous_sequence) return false;
        // With event comments negotiated the client offers every idle NPC nearby and the server picks who speaks.
        std::vector<protocol_native::Identity> candidates;
        const auto selected = activation_.select_observation_reactor(*snapshot, now,
            client_.event_comments_ready() ? &candidates : nullptr);
        if (!selected) return false;
        return activation_.queue_context_trigger("quest_updated", identity(*selected), std::move(snapshot),
            "quest reaction stopped", std::nullopt, *previous_sequence, std::nullopt, std::nullopt,
            std::nullopt, std::move(candidates));
    }

    // Only acknowledged, recent transitions can request one comment; lack of a speaker never blocks history delivery.
    [[nodiscard]] bool maybe_trigger_player_reaction(Snapshot snapshot, core::SnapshotClock::time_point now) {
        // The companion opt-in owns combat ends, so the generic path cannot bypass participation evidence.
        const auto* event = configuration_.behavior.companion_combat_comments
            ? observations_.player_reaction_without_combat_end(now) : observations_.player_reaction(now);
        // VR is admitted only by its own grant (context.vr_player_events.v1), which player_reactions_ready() already reflects.
        if (!event || !snapshot || !client_.player_reactions_ready() || snapshot->player().in_combat() ||
            dialogue_.recording() || runtime_paused() || terminal_.load(std::memory_order_acquire) ||
            !client_.ready() || !speech_.playback_idle() || speech_.jobs_active() ||
            requests_.responses() != 0 || actions_.active() != 0 ||
            observations_.player_event_tasks() != 0) return false;
        const auto& observed = event->after;
        if (snapshot->generation() != observed.generation || snapshot->player().form_id() != observed.form_id ||
            snapshot->player().origin_plugin() != observed.origin_plugin || snapshot->player().playthrough_id() != observed.playthrough_id)
            return false;
        std::vector<protocol_native::Identity> candidates;
        const auto selected = activation_.select_observation_reactor(*snapshot, now,
            client_.event_comments_ready() ? &candidates : nullptr);
        if (!selected) return false;
        auto actor = identity(*selected);
        if (event->kind == core::PlayerEventKind::party_changed) {
            // Joined members first, then the other idle teammates. A member who left may still show as a teammate on
            // this tick, so it is never offered; the server makes the same exclusion.
            const auto rank = [&](const protocol_native::Identity& candidate) {
                const auto found = std::ranges::find_if(snapshot->actors(), [&](const auto& value) {
                    return actor_key(identity(value)) == actor_key(candidate); });
                if (found == snapshot->actors().end()) return 2;
                const auto in = [&](const std::vector<core::PartyMember>& members) {
                    return std::ranges::any_of(members, [&](const auto& member) {
                        return member.form_id == found->form_id() && member.origin_plugin == found->origin_plugin(); });
                };
                if (in(event->left)) return 2;
                if (in(event->joined)) return 0;
                return found->teammate() ? 1 : 2;
            };
            std::erase_if(candidates, [&](const auto& candidate) { return rank(candidate) == 2; });
            std::ranges::stable_sort(candidates, {}, rank);
            // No eligible speaker: drop this party change so it cannot hold later level-up or combat remarks behind it.
            if (candidates.empty()) {
                (void)observations_.consume_player_reaction(event->serial);
                return false;
            }
            actor = candidates.front();
        }
        const auto serial = event->serial;
        if (!activation_.queue_context_trigger("player_reaction", std::move(actor), std::move(snapshot),
            "player reaction stopped", std::nullopt, std::nullopt, serial, observed.observed_at + std::chrono::seconds{60},
            std::nullopt, std::move(candidates))) return false;
        (void)observations_.consume_player_reaction(serial);
        return true;
    }

    // A companion's comment on an acknowledged world event (downed, an exchange, a pickup, furniture). The client offers
    // every idle NPC nearby and the server picks who speaks, or no one.
    [[nodiscard]] bool maybe_trigger_world_reaction(Snapshot snapshot, core::SnapshotClock::time_point now) {
        // VR negotiates event comments only beside its world event grant (context.world_events.vr.v1).
        if (!snapshot || !client_.event_comments_ready() ||
            !observations_.world_events_ready() || snapshot->player().in_combat() ||
            dialogue_.recording() || runtime_paused() || terminal_.load(std::memory_order_acquire) ||
            !client_.ready() || !speech_.playback_idle() || speech_.jobs_active() ||
            requests_.responses() != 0 || actions_.active() != 0) return false;
        const auto serial = observations_.world_reaction(now);
        if (!serial) return false;
        std::vector<protocol_native::Identity> candidates;
        const auto selected = activation_.select_observation_reactor(*snapshot, now, &candidates);
        if (!selected || candidates.empty()) return false;
        if (!activation_.queue_context_trigger("world_reaction", identity(*selected), std::move(snapshot),
            "world reaction stopped", std::nullopt, std::nullopt, *serial, now + std::chrono::seconds{15},
            std::nullopt, std::move(candidates))) return false;
        observations_.consume_world_reaction(*serial);
        return true;
    }

    // A follower's remark on two NPC lines the party just overheard. The client offers up to 8 idle followers who
    // witnessed both lines and spoke neither; the server picks who speaks, or no one.
    [[nodiscard]] bool maybe_trigger_overheard_reaction(Snapshot snapshot, core::SnapshotClock::time_point now) {
        if (!snapshot || snapshot->variant() != core::RuntimeVariant::flat || !client_.overheard_reactions_ready() ||
            !observations_.observed_dialogue_ready() || snapshot->player().in_combat() ||
            dialogue_.recording() || runtime_paused() || terminal_.load(std::memory_order_acquire) ||
            !client_.ready() || !speech_.playback_idle() || speech_.jobs_active() ||
            requests_.responses() != 0 || actions_.active() != 0) return false;
        const auto overheard = observations_.overheard_reaction(now);
        if (!overheard) return false;
        std::vector<protocol_native::Identity> candidates;
        const auto selected = activation_.select_observation_reactor(*snapshot, now, &candidates,
            [&](const core::ActorSnapshot& actor) {
                return actor.teammate() && std::ranges::any_of(overheard->hearers, [&](const core::WitnessIdentity& hearer) {
                    return hearer.form_id == actor.form_id() && hearer.origin_plugin == actor.origin_plugin(); });
            });
        if (!selected || candidates.empty()) return false;
        if (!activation_.queue_context_trigger("overheard_reaction", identity(*selected), std::move(snapshot),
            "overheard reaction stopped", std::nullopt, std::nullopt, overheard->serial, now + std::chrono::seconds{15},
            std::nullopt, std::move(candidates))) return false;
        observations_.consume_overheard_reaction(overheard->serial);
        return true;
    }
    // Game thread: the player is in a conversation of their own, so the lines heard so far never pair.
    void reset_overheard() { observations_.reset_overheard(); }

    // The remembered party and its single party_changed event (flat, and VR under its player event grant); see
    // PlayerEventSampler::observe_party.
    void observe_party(const Snapshot& snapshot) {
        if (!snapshot || (snapshot->variant() != core::RuntimeVariant::flat && !client_.player_events_ready()) ||
            snapshot->generation() != cancellation_.token().generation()) return;
        observations_.observe_party(*snapshot);
    }

    // Opt-in flat postcombat remark; see core/companion_combat_comment.hpp. Every captured scene adds
    // encounter evidence and revalidates the owned remark. Only that child source is cancelled here.
    void observe_companion_encounter(const Snapshot& snapshot) {
        if (!snapshot || !configuration_.behavior.companion_combat_comments ||
            (snapshot->variant() != core::RuntimeVariant::flat && !client_.companion_comments_ready()) ||
            snapshot->generation() != cancellation_.token().generation()) return;
        observations_.observe_combat_participants(*snapshot);
        if (!companion_remark_) return;
        if (companion_remark_->source.is_cancelled() || (requests_.responses() == 0 && !speech_.jobs_active() &&
            speech_.playback_idle() && speech_.captions_idle())) {
            companion_remark_.reset();
            return;
        }
        if (std::ranges::any_of(snapshot->actors(), [&](const auto& actor) {
                return actor.in_combat() && std::ranges::any_of(companion_remark_->participants,
                    [&](const auto& participant) { return core::same_participant(participant, actor); });
            })) {
            cancel_companion_remark();
            return;
        }
        const auto found = std::ranges::find_if(snapshot->actors(), [&](const auto& actor) {
            return actor.form_id() == companion_remark_->form_id; });
        if (found == snapshot->actors().end() || actor_key(identity(*found)) != companion_remark_->actor_key ||
            !targeting::dialogue_actor_available(*found) ||
            !core::companion_still_following(*found, *snapshot, configuration_.activation.automatic_hearing_distance))
            cancel_companion_remark();
    }

    // The newest acknowledged end is decided once after continuous quiet: admitted, or dropped when busy or unproven.
    [[nodiscard]] bool maybe_trigger_companion_comment(Snapshot snapshot, core::SnapshotClock::time_point now,
                                                      bool admission_blocked = false) {
        if (!snapshot || !configuration_.behavior.companion_combat_comments || !client_.companion_comments_ready()) return false;
        const auto* end = observations_.latest_combat_end(now);
        if (!end || snapshot->generation() != end->after.generation || snapshot->player().form_id() != end->after.form_id ||
            snapshot->player().origin_plugin() != end->after.origin_plugin ||
            snapshot->player().playthrough_id() != end->after.playthrough_id) return false;
        const auto step = core::companion_comment_step(companion_quiet_, *end, *snapshot, observations_.sampled_player_in_combat(), now);
        if (step == core::CompanionCommentStep::wait) return false;
        const auto evidence = *end;
        observations_.consume_combat_ends_through(evidence.serial);
        if (step == core::CompanionCommentStep::drop || admission_blocked || (companion_remark_ && !companion_remark_->source.is_cancelled()) ||
            dialogue_.recording() || player_voice_active() ||
            composing_.load(std::memory_order_acquire) || runtime_paused() || terminal_.load(std::memory_order_acquire) ||
            !client_.ready() || !speech_.playback_idle() || !speech_.captions_idle() || speech_.jobs_active() ||
            requests_.responses() != 0 || actions_.active() != 0 || !rechat_.idle() ||
            observations_.player_event_tasks() != 0 || !server_control_.ambient_mode_ready()) return false;
        const auto selected = activation_.select_companion_speaker(*snapshot, evidence, now);
        if (!selected || !activation_.claim_companion_comment(now)) return false;
        companion_remark_.emplace(current_turn_token(), actor_key(selected->first), selected->second);
        companion_remark_->participants = evidence.participants;
        if (!activation_.queue_context_trigger("companion_combat_comment", selected->first, std::move(snapshot),
                "companion comment stopped", std::nullopt, std::nullopt, evidence.serial,
                now + core::companion_comment_start_budget, companion_remark_->source.token())) {
            companion_remark_.reset();
            activation_.release_companion_comment_claim();
            return false;
        }
        return true;
    }

private:
    [[nodiscard]] bool player_voice_active() const { return dialogue_.voice_active(); }

    // Renewed combat, departure, dismissal or its own rejected presentation; unrelated dialogue is untouched.
    void cancel_companion_remark(const std::optional<core::CancellationToken>& presented = std::nullopt) {
        if (!companion_remark_ || (presented && !companion_remark_->source.cancel_if_owner(*presented))) return;
        companion_remark_->source.cancel();
        companion_remark_.reset();
        (void)network_.discard_cancelled();
        (void)speech_.discard_cancelled_jobs();
        dialogue_.cancel_interrupted_turn();
    }

public:
    // Flat companion read-aloud: once the armed passage was delivered and the session is quiet, ask its reader for the
    // next passage (one reading_continue trigger, owned by the current turn so any player input cancels it).
    [[nodiscard]] bool maybe_continue_reading(Snapshot snapshot, core::SnapshotClock::time_point now) {
        if (!snapshot || snapshot->variant() != core::RuntimeVariant::flat) return false;
        const auto reader = reading_.due(snapshot->generation().value(), now);
        if (!reader || dialogue_.recording() || player_voice_active() || composing_.load(std::memory_order_acquire) ||
            runtime_paused() || terminal_.load(std::memory_order_acquire) || !client_.ready() ||
            !speech_.playback_idle() || !speech_.captions_idle() || speech_.jobs_active() || requests_.responses() != 0 ||
            actions_.active() != 0 || !rechat_.idle()) return false;
        if (activation_.is_deactivated(actor_key(*reader))) {
            reading_.clear();
            return false;
        }
        reading_.clear();
        return activation_.queue_context_trigger("reading_continue", *reader, std::move(snapshot), "reading stopped");
    }

public:
    [[nodiscard]] bool maybe_trigger_bored(Snapshot snapshot, core::SnapshotClock::time_point now) {
        if (!snapshot || player_voice_active() || composing_.load(std::memory_order_acquire) ||
            runtime_paused_.load(std::memory_order_acquire) || !configuration_.activation.enabled ||
            !activation_.deactivation_sync_ready() ||
            terminal_.load(std::memory_order_acquire) || !client_.ready() || !client_.ambient_npc_ready() ||
            !speech_.playback_idle() || !speech_.captions_idle() || speech_.jobs_active() ||
            requests_.responses() != 0 ||
            actions_.active() != 0) {
            return false;
        }
        if (!server_control_.ambient_mode_ready()) return false;
        if (!rechat_.idle()) return false;
        const auto hearing = snapshot->world() && snapshot->world()->interior
            ? configuration_.activation.interior_hearing_distance : configuration_.activation.exterior_hearing_distance;
        const auto pair = select_ambient_pair(*snapshot, now, cancellation_.token().generation(), hearing,
            configuration_.activation.automatic_hearing_distance,
            [&](const auto& actor) { return !activation_.is_deactivated(actor) && !conversation_on_cooldown(identity(actor), now); });
        if (!pair || !activation_.claim_bored(now)) return false;
        const auto actor = identity(*pair->speaker);
        auto performer_role = probe_performer_role_for_form(pair->speaker->form_id());
        const auto deadline = snapshot->captured_at() + std::chrono::seconds{2};
        if (!activation_.queue_context_trigger("bored", actor, std::move(snapshot),
                                   "ambient exchange stopped", {}, {}, {}, deadline, std::nullopt, {}, std::move(performer_role))) {
            mark_activity(now - activation_.bored_interval());
            return false;
        }
        nearby_exchange_.store(true, std::memory_order_release);
        return true;
    }

    // Automatic private narrator cues (features/narrator/NarratorTriggers): offered only in a quiet moment, after the
    // NPC reactions had their chance, to the narrator the save selected. The server's settings decide what is spoken.
    [[nodiscard]] bool maybe_trigger_narrator(Snapshot snapshot, core::SnapshotClock::time_point now) {
        std::scoped_lock lock{narrator_triggers_mutex_};
        if (!snapshot || !narrator_.ready() || player_voice_active() || composing_.load(std::memory_order_acquire) ||
            runtime_paused_.load(std::memory_order_acquire) || terminal_.load(std::memory_order_acquire) || !client_.ready() ||
            !speech_.playback_idle() || !speech_.captions_idle() || speech_.jobs_active() || requests_.responses() != 0 ||
            actions_.active() != 0 || !rechat_.idle() || snapshot->player().in_combat()) {
            narrator_triggers_.busy(now);
            return false;
        }
        // The Narration page queued an update (wake topic narrator.offer): read the narrator state, which announces it.
        if (const auto wakes = client_.wake_signal().narrator_refresh_requests(); wakes != narrator_wakes_seen_) {
            narrator_wakes_seen_ = wakes;
            return narrator_.refresh(std::move(snapshot));
        }
        const auto kinds = narrator_.trigger_kinds();
        if (!kinds) {
            // The save's narrator state is read once per session; the welcome waits for it.
            if (!narrator_state_requested_) narrator_state_requested_ = narrator_.refresh(std::move(snapshot));
            return false;
        }
        // A script's line comes first; it stays queued while the narrator cannot take it.
        if (const auto id = narrator_cues_.next(cancellation_.token().generation(), now)) {
            if (!narrator_.trigger(std::move(snapshot), {.kind = "automation", .cue_id = *id})) return false;
            narrator_cues_.sent(*id);
            return true;
        }
        auto cue = narrator_triggers_.next(now, *kinds, context_.quest_reaction_sequence(*snapshot));
        if (!cue) return false;
        return narrator_.trigger(std::move(snapshot), {std::move(cue->kind), std::move(cue->title), std::move(cue->text)});
    }

    [[nodiscard]] bool maybe_trigger_combat_bark(Snapshot snapshot,
                                                 core::SnapshotClock::time_point now) {
        if (!snapshot || dialogue_.recording() || runtime_paused_.load(std::memory_order_acquire) ||
            !configuration_.behavior.combat_barks_enabled ||
            terminal_.load(std::memory_order_acquire) || !client_.ready() || !speech_.playback_idle() ||
            speech_.jobs_active() ||
            requests_.responses() != 0 ||
            actions_.active() != 0) {
            return false;
        }
        const context::PlaythroughIdentity playthrough{snapshot->player().playthrough_id()};
        const auto eligible = [&](const core::ActorSnapshot& actor) {
            return targeting::dialogue_actor_available(actor) && actor.in_combat() &&
                   !activation_.is_deactivated(actor) &&
                   targeting::child_activation_allowed(actor, configuration_.activation.children_mode, true) &&
                   (configuration_.activation.include_hostile || !actor.hostile_to_player());
        };
        auto selected = targeting::select_nearest(
            *snapshot, playthrough, snapshot->player_pose().position(),
            configuration_.activation.automatic_hearing_distance,
            eligible);
        if (!selected.target || !activation_.claim_combat_bark(now)) return false;
        const auto deadline = snapshot->captured_at() + std::chrono::seconds{2};
        if (!activation_.queue_context_trigger("combat_bark", identity(*selected.target), std::move(snapshot),
                                   "combat bark stopped", {}, {}, {}, deadline)) {
            activation_.release_combat_bark_claim();
            return false;
        }
        return true;
    }

    [[nodiscard]] bool halt_complete() const {
        if (!halting_.load(std::memory_order_acquire) ||
            halt_requests_.load(std::memory_order_acquire) != 0 ||
            context_.observation_tasks() != 0 ||
            observations_.player_event_tasks() != 0 ||
            speech_.jobs_active() ||
            requests_.responses() != 0 ||
            actions_.active() != 0) {
            return false;
        }
        const auto health = network_.health();
        return std::ranges::none_of(health.lanes, [](const auto& lane) {
            return lane.pending_background != 0 || lane.pending_current_turn != 0;
        });
    }

    [[nodiscard]] bool connection_ready() const noexcept { return client_.ready() && !terminal_.load(std::memory_order_acquire); }
    [[nodiscard]] bool halting() const noexcept {
        return halting_.load(std::memory_order_acquire);
    }

    void set_post_speech_release(std::chrono::seconds duration) {
        conversation_holds_.set_post_speech_release(duration);
    }

    void pump(std::uint64_t generation, runtime::IFalloutRuntime& runtime) {
        runtime.assert_game_thread();
        if(context_.take_wait_checkpoint_notice(generation))
            push_notification("SYNTH wait outcome included in the next save");
        if (terminal_.load(std::memory_order_acquire)) {
            runtime.update_conversation_holds({});
            (void)stop_local_speech(runtime);
            return;
        }
        const bool holding = !external_ready() || !speech_.captions_idle();
        runtime.update_conversation_holds(conversation_holds_.frame(holding,runtime.generation()));
        pump_auto_portrait(generation, runtime);
        // The Spectator barrier: a newer policy revision withdraws stale replies and Spectator recent lines before speech and actions run this frame.
        spectator_.pump();
        speech_.pump(generation, runtime, menu_open_.load(std::memory_order_acquire));
        narrator_.pump(generation);
        if (rechat_.pump_prefetched()) return;
        if (runtime_paused_.load(std::memory_order_acquire) || player_voice_active()) return;
        // A combat order decided before the reply (action.before_reply.v1) starts now, while its reply streams or plays.
        (void)actions_.pump(runtime, true);
        // Only the completed response's final currently playing line may authorize one speculative child.
        if (rechat_.promote_playing_parent()) return;
        if (!speech_.playback_idle() || speech_.jobs_active() ||
            requests_.responses() != 0 ||
            actions_.active() != 0 ||
            terminal_.load(std::memory_order_acquire)) {
            return;
        }
        // A queued action outranks rechat and diary work even while it waits for its social release.
        if (actions_.pump(runtime) != ActionExecution::Pump::idle) return;
        if (!speech_.captions_idle()) return;
        if (!rechat_.pump_delivered_parent(generation)) {
            diary_.pump_status();
            diary_.pump_automatic();
        }
    }

    // Passive recording counts even before the voice detector reports activity.
    [[nodiscard]] bool filler_quiet(bool drained_submission = false) const {
        return !terminal_.load() && !halting_.load() && !runtime_paused() && (drained_submission || !composing_.load()) &&
            !dialogue_.recording() && !player_voice_active() && !narrator_.talking() &&
            !(open_mic_enabled() && !configuration_.audio.open_mic_muted);
    }

    [[nodiscard]] std::shared_ptr<FillerAdmission> filler_capture_candidate() {
        if (!FillerAdmission::available(filler_variant_)) return {};
        return speech_.filler_candidate(requests_.responses() != 0);
    }

    // Recheck after capture. No queued work can inherit another request's scene proof.
    void submit_filler_capture(const std::shared_ptr<FillerAdmission>& admission, const Snapshot& live) {
        const auto current = current_turn_token();
        bool owns_actor{};
        const bool eligible = live && live->frame() > admission->scene.original->frame() &&
            filler_quiet() && client_.native_turn_ready() && requests_.responses() == 1 &&
            current.same_owner(admission->scene.actors.front().session) &&
            dialogue_.try_with_conversation([&](const auto& actor, const auto&) { owns_actor = actor == admission->actor; }) &&
            owns_actor && admission->eligible(live.get(), core::SnapshotClock::now());
        speech_.pump_filler(admission, current, cancellation_.token().generation().value(), eligible);
    }

    // Return copied presentation ownership; native capture must occur outside the session receiver.
    [[nodiscard]] presentation::DialogueCaptions::Caption presentation_capture_candidate(core::SnapshotClock::time_point now) {
        return speech_.presentation_capture_candidate(now, runtime_paused() || composing_.load(std::memory_order_acquire));
    }

    // SpeechDelivery validates the copied scene; a rejected combat bark loses only its response, any
    // other rejection stops the dialogue.
    void submit_presentation_capture(const presentation::DialogueCaptions::Caption& caption, const Snapshot& snapshot) {
        switch (speech_.validate_presentation(caption, snapshot)) {
        case SpeechDelivery::PresentationCheck::rejected_combat: invalidate_response(caption->cancellation); break;
        case SpeechDelivery::PresentationCheck::rejected: stop_dialogue(); break;
        case SpeechDelivery::PresentationCheck::rejected_owned: cancel_companion_remark(caption->cancellation); break;
        case SpeechDelivery::PresentationCheck::ignored:
        case SpeechDelivery::PresentationCheck::accepted: break;
        }
    }

    // The host captures outside this object: a game-thread capture can retire the whole session.
    [[nodiscard]] std::optional<integration::PromptTarget> rechat_capture_target() { return rechat_.capture_target(); }

    void submit_rechat_capture(Snapshot snapshot, const integration::PromptTarget& target) {
        rechat_.submit_capture(std::move(snapshot), target);
    }

    // Auto Chat departure: the host observes outside the session and rechecks session and generation first.
    [[nodiscard]] std::optional<PlayerDialogue::AutoChatProbe> autochat_departure_probe(core::SnapshotClock::time_point now) {
        if (terminal_.load(std::memory_order_acquire) || runtime_paused()) return {};
        return dialogue_.autochat_probe(now, [this] {
            return requests_.responses() == 0 && actions_.active() == 0 && !speech_.jobs_active() &&
                speech_.playback_idle() && speech_.captions_idle() && rechat_.try_idle();
        });
    }

    // Confirmed departure cancels only the watched, still-owned turn and discards only already-cancelled work.
    void submit_autochat_departure(const PlayerDialogue::AutoChatProbe& probe,
                                   const runtime::RuntimeConversationActorObservation& observed) {
        if (terminal_.load(std::memory_order_acquire) || !dialogue_.observe_autochat(probe, observed)) return;
        (void)network_.discard_cancelled();
        (void)speech_.discard_cancelled_jobs();
        push_notification("SYNTH Auto Chat: the selected NPC left the conversation; the reply was cancelled");
    }

    using CaptureOwner = PlayerDialogue::CaptureOwner;
    [[nodiscard]] CaptureOwner capture_owner() const noexcept { return dialogue_.capture_owner(); }
    // VR wrist panel, game thread: the player's voice is being recorded now, and the recent microphone peak.
    [[nodiscard]] bool player_voice_recording() const noexcept { return dialogue_.voice_active(); }
    [[nodiscard]] std::uint32_t microphone_peak() const noexcept { return dialogue_.microphone_peak(); }

    [[nodiscard]] bool begin_voice_capture(const Snapshot& snapshot) {
        if (dialogue_.recording()) return false;
        private_voice_state_ = narrator_.talking() ? std::optional{narrator_.view().state.state_id} : std::nullopt;
        speech_.cancel_filler();
        const bool started = dialogue_.begin_voice_capture(snapshot,
            terminal_.load(std::memory_order_acquire) || runtime_paused_.load(std::memory_order_acquire),
            [this] { return begin_player_turn({}, false, actions::confirm::Interrupt::push_to_talk); }, [this] { mark_activity(); }, voice_controls());
        if (started && !private_voice_state_) {
            if (const auto& target = dialogue_.voice_target(); target && target->form_id != 0) {
                conversation_holds_.hold_for_ptt({target->form_id, target->origin_plugin, target->playthrough_id},
                                                 current_turn_token());
            }
        }
        return started;
    }

    void cancel_voice_capture() {
        private_voice_state_.reset();
        set_open_mic_duck(false);
        conversation_holds_.on_ptt_ended(false);
        dialogue_.cancel_voice_capture();
    }

    // Called once on the game thread at speech admission, never from the microphone worker.
    void bind_voice_target(const Snapshot& snapshot) {
        private_voice_state_ = narrator_.talking() ? std::optional{narrator_.view().state.state_id} : std::nullopt;
        dialogue_.bind_voice_target(snapshot, voice_controls());
        if (!private_voice_state_) {
            if (const auto& target = dialogue_.voice_target(); target && target->form_id != 0) {
                conversation_holds_.hold_for_ptt({target->form_id, target->origin_plugin, target->playthrough_id},
                                                 current_turn_token());
            }
        }
    }

    [[nodiscard]] std::uint32_t voice_target_form_id() const noexcept {
        return dialogue_.voice_target_form_id();
    }

    [[nodiscard]] bool end_voice_capture(Snapshot snapshot, const std::function<bool()>& current = {}) {
        const auto expected = std::exchange(private_voice_state_, std::nullopt);
        auto voice = dialogue_.end_voice_capture(snapshot, [this, &current] {
            return runtime_paused_.load(std::memory_order_acquire) || terminal_.load(std::memory_order_acquire) ||
                   (current && !current());
        });
        if (!voice) {
            conversation_holds_.on_ptt_ended(false);
            return false;
        }
        if (expected) {
            conversation_holds_.on_ptt_ended(false);
            if (!narrator_.talking() || narrator_.view().state.state_id != *expected) {
                push_notification("Private narrator changed during recording; try again");
                return false;
            }
            return narrator_.say_voice(std::move(snapshot), std::move(voice->wave));
        }
        const auto controls = voice->controls;
        const auto target = voice->target ? identity(*voice->target) : identity(snapshot->player());
        if (voice->object_npc_private || (voice->object_npc && object_npcs_.is_private_actor(target)))
            dialogue_.mark_private_object_capture(voice->turn, true);
        // An object NPC is an item: there is no actor to capture (npc.object.v1).
        if (voice->target && !voice->object_npc && !enrich_selected_actor(snapshot, target)) {
            conversation_holds_.on_ptt_ended(false);
            return false;
        }
        const auto deadline = tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{request_timeout_ms() * 2ULL};
        const auto admitted = snapshot;
        if (current && !current()) {
            conversation_holds_.on_ptt_ended(false);
            return false;
        }
        {
            std::scoped_lock lock{speech_retarget_mutex_};
            speech_retarget_.reset();
            if (voice->name_candidates.empty()) speech_retarget_offer_.reset();
            else {
                speech_retarget_offer_ = SpeechRetarget{voice->turn, controls, target, voice->name_candidates, {}, {}};
                // Wire candidates have no base identity. Retain the actual offered actors through transcription.
                for (const auto& actor : snapshot->actors()) {
                    if (!std::ranges::any_of(voice->name_candidates, [&](const auto& candidate) {
                        return actor_key(candidate) == actor_key(identity(actor));
                    })) continue;
                    integration::PromptTarget offered{voice->turn, actor.form_id(), actor.base_form_id(), actor.origin_plugin(),
                        actor.base_origin_plugin(), actor.playthrough_id(), actor.name()};
                    if (core::runtime_form_id(actor.form_id())) offered.runtime_id = core::runtime_actor_store().id_for(actor.form_id());
                    speech_retarget_offer_->actors.push_back(std::move(offered));
                }
            }
        }
        if (voice->target && !voice->object_npc && filler_admissible(controls, actor_key(target))) {
            try {
                if (auto admission = FillerAdmission::retain(admitted, target, voice->turn, filler_variant_)) {
                    note_filler_actor(actor_key(target));
                    speech_.retain_filler(std::move(admission));
                }
            } catch (...) { /* Optional admission cannot discard player input. */ }
        }
        if (!requests_.submit_voice(std::move(snapshot), std::move(voice->wave), target, controls, deadline, voice->turn,
                                    std::move(voice->name_candidates))) {
            if (current_turn_token().same_owner(voice->turn)) speech_.cancel_filler();
            conversation_holds_.on_ptt_ended(false);
            return false;
        }
        conversation_holds_.on_ptt_ended(true);
        if (voice->target && !voice->object_npc) arm_pre_reply_voice_hold(target);
        {
            std::scoped_lock lock{hide_subtitle_mutex_};
            hide_subtitle_turn_ = PlayerDialogue::should_hide_player_subtitle(controls)
                ? voice->turn : core::CancellationToken{};
        }
        if (voice->object_npc && admitted) {
            if (const auto presence = object_npcs_.find_speaker(*admitted, target)) {
                object_npcs_.watch_reply(presence->speaker_form_id, presence->base_form_id,
                                         presence->location_form_id, admitted->generation());
            }
        }
        if (voice->target) dialogue_.watch_autochat(*admitted, target, controls, voice->turn);
        if (voice->target && !voice->object_npc) attend_player(target, admitted->player(), controls, voice->turn);
        dialogue_.own_external_work(actor_key(target));
        if (voice->target && controls.audience == protocol_native::AudienceIntent::normal)
            last_addressed_ = editor_identity(*voice->target);
        mark_activity();
        return true;
    }

    // speech.name_targeting.v1, game thread: the retarget the server answered for the current voice turn, once.
    [[nodiscard]] std::optional<std::uint32_t> take_speech_retarget_form() {
        std::scoped_lock lock{speech_retarget_mutex_};
        if (!speech_retarget_ || speech_retarget_->turn.is_cancelled()) {
            speech_retarget_.reset();
            return std::nullopt;
        }
        std::uint32_t form{};
        const auto& id = speech_retarget_->named.form_id;
        std::from_chars(id.data() + 2, id.data() + id.size(), form, 16);
        return form;
    }

    // Re-sends the transcript as a text turn to the named NPC after rechecking it in this scene; when it can no longer
    // hear, the original listener keeps the line. STT is never run again.
    bool submit_speech_retarget(Snapshot snapshot) {
        std::optional<SpeechRetarget> retarget;
        {
            std::scoped_lock lock{speech_retarget_mutex_};
            retarget = std::exchange(speech_retarget_, std::nullopt);
        }
        if (!retarget || !snapshot || retarget->turn.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
            runtime_paused_.load(std::memory_order_acquire) || snapshot->generation() != cancellation_.token().generation())
            return false;
        const bool named_is_offered_actor = std::ranges::any_of(retarget->actors, [&](const auto& offered) {
            char form[11]{};
            std::snprintf(form, sizeof(form), "0x%08X", offered.form_id);
            return actor_key({form, offered.origin_plugin, offered.playthrough_id, {}}) == actor_key(retarget->named);
        });
        const bool named_actor_still_present = std::ranges::any_of(snapshot->actors(), [&](const auto& actor) {
            return actor_key(identity(actor)) == actor_key(retarget->named) &&
                std::ranges::any_of(retarget->actors, [&](const auto& offered) {
                    return offered.matches(actor) && (!core::runtime_form_id(actor.form_id()) ||
                        (!offered.runtime_id.empty() && offered.runtime_id == core::runtime_actor_store().id_for(actor.form_id())));
                });
        });
        const bool named_is_allowed_object = dialogue_.group_size() == 0 && !named_is_offered_actor &&
            object_npcs_.find_speaker(*snapshot, retarget->named).has_value();
        if (client_.manual_group_ready() && !named_actor_still_present && !named_is_allowed_object) {
            push_notification("SYNTH: the named listener is no longer present. Nothing was sent.");
            return false;
        }
        bool kept{};
        bool target_is_object{};
        bool target_is_private{};
        const auto listener = dialogue_.retarget_listener(*snapshot, retarget->controls, retarget->named, retarget->original,
                                                          kept, &target_is_object, &target_is_private);
        if (!listener || (kept && client_.manual_group_ready())) {
            push_notification("SYNTH: " + retarget->named.display_name + " can no longer hear you; nothing was sent");
            return false;
        }
        push_notification(kept ? "SYNTH: " + retarget->named.display_name + " can no longer hear you; speaking to " + listener->name()
                               : "Speaking to " + listener->name());
        const auto player = snapshot->player();
        const auto addressed = identity(*listener);
        retarget->controls.direct = true;
        retarget->controls.private_object = target_is_private;
        retarget->controls.rechat_roster.clear();
        retarget->controls.group_revision.reset();
        if (!queue_text_for_actor(std::move(snapshot), std::move(retarget->transcript), addressed, retarget->controls,
                                  protocol_native::TextIntent::speech_retarget, nullptr, target_is_object))
            return false;
        if (!target_is_object) attend_player(addressed, player, retarget->controls, current_turn_token());
        if (retarget->controls.audience == protocol_native::AudienceIntent::normal) last_addressed_ = editor_identity(*listener);
        return true;
    }

    [[nodiscard]] bool manual_group_ready() const { return client_.manual_group_ready(); }
    [[nodiscard]] bool group_member(const core::ActorSnapshot& actor) const { return dialogue_.joining(actor) != 0; }
    [[nodiscard]] std::size_t group_size() const { return dialogue_.group_size(); }
    void end_group() { dialogue_.reset_group(false); }
    bool choose_listener(const core::RuntimeSnapshot& scene, const integration::PromptTarget* target) {
        return dialogue_.choose_listener(scene, target, current_controls()());
    }
    bool toggle_member(const core::RuntimeSnapshot& scene, const integration::PromptTarget& target) {
        return dialogue_.toggle_member(scene, target, current_controls()());
    }

    // Retain only identity before opening the pausing UI, never the old world snapshot.
    // Also arms ConversationHolds::hold_for_chat so the addressed NPC stays put while the player types.
    [[nodiscard]] std::optional<integration::PromptTarget> prepare_chat_target(const Snapshot& snapshot,
                                                                               bool allow_direct_deactivated = true) {
        if (snapshot) dialogue_.refresh_group(*snapshot, current_controls()());
        auto target = dialogue_.prepare_chat_target(snapshot, current_controls(), allow_direct_deactivated);
        if (target && snapshot) {
            target->activation_confirmed = activation_.activation_confirmed(*snapshot, *target);
            if (target->form_id != 0 && !target->origin_plugin.empty() && !target->playthrough_id.empty()) {
                conversation_holds_.hold_for_chat({target->form_id, target->origin_plugin, target->playthrough_id},
                                                  current_turn_token());
            }
        }
        return target;
    }

    // Explicit conversation-hold helpers for chat/PTT UI and tests.
    void hold_for_chat(const integration::PromptTarget& target, core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        if (target.form_id == 0) return;
        conversation_holds_.hold_for_chat({target.form_id, target.origin_plugin, target.playthrough_id},
                                          current_turn_token(), now);
    }
    void hold_for_ptt(const integration::PromptTarget& target, core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        if (target.form_id == 0) return;
        conversation_holds_.hold_for_ptt({target.form_id, target.origin_plugin, target.playthrough_id},
                                         current_turn_token(), now);
    }
    void release_conversation_hold_for_walk_away(const runtime::RuntimeActorIdentity& actor, double distance) {
        conversation_holds_.release_for_walk_away(actor, distance);
    }

    // Active pre-reply vanilla voice mute holds (armed immediately when a player line is sent).
    [[nodiscard]] std::vector<VoiceMuteHold::Held> pre_reply_voice_holds(
        VoiceMuteHold::Clock::time_point now = VoiceMuteHold::Clock::now()) {
        std::scoped_lock lock{pre_reply_voice_hold_mutex_};
        const auto active = pre_reply_voice_hold_.active(now);
        return {active.begin(), active.end()};
    }

    // Per-line speech mode override ("whisper", "close", "normal", "shout", "obey"/"CHEATMODE", "AUTOCHAT", "DIRECTOR").
    // Applies to the next submitted line only and never permanently mutates persistent server controls.
    void set_next_speech_mode(std::string mode) {
        next_speech_mode_ = std::move(mode);
    }
    [[nodiscard]] const std::string& next_speech_mode() const noexcept { return next_speech_mode_; }

    // Direct native UI actions (replacing invented chat `/slash` command parsing).
    [[nodiscard]] bool hypnosis_apply(Snapshot snapshot, std::string_view instruction,
                                      const integration::PromptTarget* retained = nullptr) {
        if (!snapshot || !client_.ready() || terminal_.load(std::memory_order_acquire) ||
            runtime_paused_.load(std::memory_order_acquire)) return false;
        return start_hypnosis(std::move(snapshot), retained, HypnosisCommand::make_apply_command(instruction));
    }

    [[nodiscard]] bool hypnosis_undo(Snapshot snapshot) {
        if (!snapshot || !client_.ready() || terminal_.load(std::memory_order_acquire) ||
            runtime_paused_.load(std::memory_order_acquire)) return false;
        return start_hypnosis(std::move(snapshot), nullptr, HypnosisCommand::Command{HypnosisCommand::Kind::undo, {}});
    }

    [[nodiscard]] bool share_recent_note(const core::RuntimeSnapshot& snapshot,
                                         const integration::PromptTarget* retained = nullptr) {
        if (!client_.ready() || terminal_.load(std::memory_order_acquire) ||
            runtime_paused_.load(std::memory_order_acquire)) return false;
        return share_note(snapshot, retained, ReadableNotes::Command::share);
    }

    [[nodiscard]] bool name_current_place(std::string_view name, std::string_view description) {
        if (!client_.ready() || terminal_.load(std::memory_order_acquire) ||
            runtime_paused_.load(std::memory_order_acquire)) return false;
        named_places_.name_here(name, description);
        return true;
    }

    [[nodiscard]] bool smart_wait_hold(std::string_view description) {
        if (!client_.ready() || terminal_.load(std::memory_order_acquire) ||
            runtime_paused_.load(std::memory_order_acquire)) return false;
        return narrator_.hold_wait(description);
    }

    // Optional per-session Open Mic loudness speech mode (±8 dB vs calibrated level -> WHISPER / SHOUT).
    void set_loudness_speech_mode(bool enabled, std::optional<float> speech_level_dbfs = std::nullopt) noexcept {
        dialogue_.set_loudness_speech_mode(enabled, speech_level_dbfs);
    }

    // The master menu opened with no NPC binds the same session token a chat target carries.
    [[nodiscard]] std::optional<core::CancellationToken> menu_session() const {
        if (terminal_.load(std::memory_order_acquire)) return {};
        return cancellation_.token();
    }

    [[nodiscard]] bool wheel_npc_active(const core::RuntimeSnapshot& snapshot, const integration::PromptTarget& target) const {
        return activation_.is_active_for_wheel(snapshot, target);
    }

    [[nodiscard]] bool can_deactivate_npc(const core::RuntimeSnapshot& snapshot, const integration::PromptTarget& target) const {
        return client_.agents_deactivate_ready() && activation_.is_active_for_wheel(snapshot, target);
    }

    [[nodiscard]] bool actor_deactivated(const core::RuntimeSnapshot& snapshot, const integration::PromptTarget& target) const {
        return activation_.is_deactivated(snapshot, target);
    }

    // Local registration state ("active", "inactive", "pending", "none") for the passive Info HUD (zero HTTP calls).
    [[nodiscard]] const char* actor_registration_state(std::uint32_t form_id, std::string_view origin_plugin,
                                                       std::string_view playthrough_id) const {
        if (!form_id || origin_plugin.empty() || playthrough_id.empty()) return "none";
        protocol_native::Identity id{};
        char form_buf[11]{};
        std::snprintf(form_buf, sizeof(form_buf), "0x%08X", form_id);
        id.form_id = form_buf;
        id.origin_plugin = std::string{origin_plugin};
        id.playthrough_id = std::string{playthrough_id};
        return activation_.registration_state(PlayerDialogue::actor_key(id));
    }

    [[nodiscard]] std::vector<integration::PromptTarget> prepare_chat_targets(const Snapshot& snapshot) {
        if (terminal_.load(std::memory_order_acquire)) return {};
        auto targets = dialogue_.prepare_chat_targets(snapshot, current_controls());
        if (snapshot) {
            for (auto& target : targets) target.activation_confirmed = activation_.activation_confirmed(*snapshot, target);
        }
        return targets;
    }

    [[nodiscard]] bool submit_text(Snapshot snapshot, std::string text,
                                  const integration::PromptTarget* retained = nullptr,
                                  bool (*chat_composing)() noexcept = nullptr, bool suggested = false,
                                  const protocol_native::PlayerAction* action = nullptr,
                                  std::string_view speech_override = {}) {
        const auto queued_override = std::exchange(next_speech_mode_, {});
        const std::string_view effective_override = !speech_override.empty() ? speech_override : std::string_view{queued_override};
        if (suggested && (!retained || narrator_.talking() || text.empty() || text.front() == '/')) return false;
        // A described Interact action is never a private narrator line or blank text.
        if (action && (suggested || !retained || narrator_.talking() || !client_.player_action_ready() ||
            text.find_first_not_of(" \t\r\n\v\f") == std::string::npos))
            return false;
        if (!snapshot || !PlayerDialogue::text_within_bounds(text) ||
            terminal_.load(std::memory_order_acquire) || runtime_paused_.load(std::memory_order_acquire)) {
            return false;
        }
        if (!client_.ready()) {
            push_notification("SYNTH is still connecting; try your message again when connected");
            return false;
        }
        // Invented `/slash` command strings are never parsed from typed chat text: a normal line starting
        // with `/` goes straight through as speech. UI buttons call hypnosis_apply/undo, share_recent_note,
        // name_current_place, make_item_npc, request_diary, smart_wait_hold, and narrator_menu_press directly.
        if (narrator_.talking()) {
            (void)begin_player_turn({}, false, actions::confirm::Interrupt::new_line);
            mark_activity();
            return narrator_.handle_text(std::move(snapshot), text);
        }
        auto turn = dialogue_.admit_text(*snapshot, std::move(text), retained, client_.native_turn_ready(),
                                         current_controls(), effective_override);
        if (!turn) return false;
        // A described action goes only to its exact wheel recipient, in a spoken mode, as an action turn.
        if (action) {
            if (turn->command != PlayerDialogue::TextCommand::text || turn->object_npc || !turn->target ||
                turn->intent != protocol_native::TextIntent::unmarked || !protocol_native::player_mood_mode(turn->controls.mode) ||
                turn->controls.audience != protocol_native::AudienceIntent::normal ||
                turn->target->identity().form().form_id() != retained->form_id) return false;
            const auto player = snapshot->player();
            const auto target = identity(*turn->target);
            if (client_.player_mood_ready()) turn->controls.mood = player_mood_;
            if (!queue_text_for_actor(std::move(snapshot), std::move(turn->text), target, turn->controls, turn->intent, nullptr,
                                      false, *action))
                return false;
            attend_player(target, player, turn->controls, current_turn_token());
            last_addressed_ = editor_identity(*turn->target);
            return true;
        }
        // A suggested line must still resolve to its exact direct recipient after ordinary admission.
        if (suggested && (!suggestions_allowed() || turn->object_npc || !turn->target ||
            turn->controls.mode != "AUTOCHAT" || turn->intent != protocol_native::TextIntent::unmarked ||
            turn->target->identity().form().form_id() != retained->form_id)) return false;
        if (suggested) turn->intent = protocol_native::TextIntent::suggestion;
        const auto player = snapshot->player();
        const auto target = turn->target ? identity(*turn->target) : identity(player);
        // Use the final retained mode at Send. External Ask bypasses this admission.
        if (client_.player_mood_ready() && protocol_native::player_mood_mode(turn->controls.mode))
            turn->controls.mood = player_mood_;
        if (!queue_text_for_actor(std::move(snapshot), std::move(turn->text), target, turn->controls, turn->intent, chat_composing,
                                  turn->object_npc))
            return false;
        if (turn->hide_subtitle) {
            std::scoped_lock lock{hide_subtitle_mutex_};
            hide_subtitle_turn_ = current_turn_token();
        }
        // The turn just admitted on this game thread is the current one.
        if (turn->target && !turn->object_npc) attend_player(target, player, turn->controls, current_turn_token());
        if (turn->target && turn->controls.audience == protocol_native::AudienceIntent::normal)
            last_addressed_ = editor_identity(*turn->target);
        return true;
    }

    // One-shot integrations still require a completely idle pipeline.
    [[nodiscard]] bool external_ready() {
        const auto idle=client_.ready() && !terminal_.load(std::memory_order_acquire) && !runtime_paused() &&
            !dialogue_.recording() && actions_.active()==0 &&
            requests_.responses()==0 && !speech_.jobs_active() &&
            speech_.playback_idle();
        if (!idle) return false;
        return rechat_.try_idle();
    }

    // Queue admission does not grant execution: only exact-owner Ask may pass a busy pipeline later.
    [[nodiscard]] bool external_admission_ready() {
        if (!client_.ready() || terminal_.load(std::memory_order_acquire) || runtime_paused() || dialogue_.recording()) return false;
        return !external_ready() || dialogue_.try_idle_external();
    }

    // Called only by the safe native pump after bounded API admission and scene validation.
    [[nodiscard]] bool submit_external(Snapshot snapshot, const SynthExternalRequestV1& request) {
        if (request.kind == SYNTH_EXTERNAL_OPEN_PROMPT) return false; // Presentation must go through the runtime's prompt callback.
        if (!snapshot || !external_admission_ready() || snapshot->generation()!=cancellation_.token().generation()) return false;
        const auto idle = external_ready();
        if (!idle && request.kind != SYNTH_EXTERNAL_ASK) return false;
        const auto* selected=dialogue_.external_actor(*snapshot,request.actor_form_id,core::SnapshotClock::now());
        if (!selected) return false;
        const auto target=identity(*selected);
        if (request.kind==SYNTH_EXTERNAL_ASK) {
            if (!dialogue_.try_allows_ask(actor_key(target),idle)) return false;
            return queue_text_for_actor(std::move(snapshot),std::string{request.text},target);
        }
        const auto kind=request.kind==SYNTH_EXTERNAL_SPEAK_EXACT ? "external_tts" :
            request.kind==SYNTH_EXTERNAL_COMMENT ? "external_comment" : "external_reaction";
        const auto accepted=activation_.queue_context_trigger(kind,target,std::move(snapshot),"external request failed",
            request.kind==SYNTH_EXTERNAL_COMMENT ? std::nullopt : std::optional{std::string{request.text}});
        if (accepted) mark_activity();
        return accepted;
    }

    // Freeze only the prompt's intended identity; submission must capture a new scene, not reuse this snapshot.
    [[nodiscard]] std::optional<integration::PromptTarget> prepare_external_prompt(Snapshot snapshot, std::uint32_t form_id) {
        if (!snapshot || !external_admission_ready() || snapshot->generation()!=cancellation_.token().generation()) return {};
        const auto* actor=dialogue_.external_actor(*snapshot,form_id,core::SnapshotClock::now());
        if (!actor) return {};
        const auto idle=external_ready();
        if (!dialogue_.try_allows_ask(actor_key(identity(*actor)),idle)) return {};
        integration::PromptTarget target{cancellation_.token(),actor->form_id(),actor->base_form_id(),
            actor->origin_plugin(),actor->base_origin_plugin(),actor->playthrough_id(),actor->name()};
        target.activation_confirmed = activation_.activation_confirmed(*snapshot, target);
        return target;
    }

    // A targeted draft cannot turn into ordinary crosshair input after load, replacement or session retirement.
    [[nodiscard]] bool submit_prompt(Snapshot snapshot, const integration::PromptTarget& target, std::string text) {
        if (target.session.is_cancelled() || target.session.generation()!=cancellation_.token().generation() ||
            !PlayerDialogue::text_within_bounds(text)) return false;
        const auto current=prepare_external_prompt(snapshot,target.form_id);
        if (!current || current->origin_plugin!=target.origin_plugin || current->base_form_id!=target.base_form_id ||
            current->base_origin_plugin!=target.base_origin_plugin || current->playthrough_id!=target.playthrough_id) return false;
        const auto found=std::ranges::find_if(snapshot->actors(),[&](const auto& actor){return actor.form_id()==target.form_id;});
        if (found==snapshot->actors().end()) return false;
        const auto actor=identity(*found);
        return queue_text_for_actor(std::move(snapshot),std::move(text),actor);
    }

    // The chat's Hypnosis mode and Undo Hypnosis button (game thread).
    [[nodiscard]] HypnosisCommand::State hypnosis_state() const { return hypnosis_.state(); }

    // Readable notes: ReadableNotes owns admission order, receipts and retries; the host captures each fresh scene.
    bool observe_note_read(core::ReadableNoteGate::Read read) {
        {
            // The selected private narrator may comment on the same note in the next quiet moment.
            std::scoped_lock lock{narrator_triggers_mutex_};
            narrator_triggers_.noteRead({}, read.body, NarratorTriggers::Clock::now());
        }
        return notes_.observe(std::move(read));
    }
    [[nodiscard]] bool note_delivery_due() const { return notes_.due(); }
    [[nodiscard]] std::uint32_t note_capture_actor() const { return notes_.capture_actor(); }
    bool deliver_note(Snapshot snapshot) { return notes_.deliver(std::move(snapshot)); }
    [[nodiscard]] std::optional<std::uint64_t> unconfirmed_note_read() const { return notes_.unconfirmed_read(); }
    bool inherit_unconfirmed_note_read(std::uint64_t generation) { return notes_.inherit_unconfirmed_read(generation); }

private:
    // `/share-note` names only the chat's exact retained recipient, revalidated in this scene; there is no crosshair,
    // nearest or stale fallback. The retained draft mode is its frozen intent and must match the confirmed one.
    [[nodiscard]] bool share_note(const core::RuntimeSnapshot& snapshot, const integration::PromptTarget* retained,
                                  ReadableNotes::Command command) {
        if (command == ReadableNotes::Command::malformed) {
            push_notification("Use /share-note alone; it shares your last note with the listener you are addressing");
            return true;
        }
        // The dialogue selection, as every player turn sees it, carries the audience the share must not broadcast to.
        const auto controls = server_control_.state();
        std::optional<ReadableNotes::Recipient> recipient;
        if (const auto selected = retained ? dialogue_.selected_target(snapshot, false, retained) : std::nullopt) {
            auto actor = identity(*selected);
            actor.display_name = retained->display_name;
            recipient = ReadableNotes::Recipient{std::move(actor), *retained, current_controls()()};
        }
        (void)notes_.share(std::move(recipient), retained ? std::string_view{retained->conversation_mode} : std::string_view{},
                           controls.pending, narrator_.talking());
        return true;
    }

    // `/hypnosis` addresses the NPC an ordinary typed turn would: the chat's retained target, else the crosshair. It is
    // never player speech or history, and nothing is sent without the player's Yes.
    [[nodiscard]] bool start_hypnosis(Snapshot snapshot, const integration::PromptTarget* retained, HypnosisCommand::Command command) {
        std::optional<protocol_native::Identity> actor;
        if (snapshot && command.kind == HypnosisCommand::Kind::apply)
            if (const auto selected = dialogue_.selected_target(*snapshot, false, retained)) actor = identity(*selected);
        hypnosis_.start(std::move(snapshot), std::move(command), std::move(actor));
        return true;
    }

    // A86-4: a player line sent to exactly one NPC (not Everyone, narrator or an object NPC) makes that NPC look at the
    // player until the reply starts. The flat pump applies it through HeadTracking, so [Audio] HeadTracking gates it.
    void attend_player(const protocol_native::Identity& npc, const core::ActorSnapshot& player,
                       const protocol_native::ControlSelection& controls, core::CancellationToken turn) {
        if (controls.audience != protocol_native::AudienceIntent::normal || controls.mode == "NARRATOR" ||
            controls.mode == "INJECTION_LOG" || npc.form_id.size() != 10 || !npc.form_id.starts_with("0x")) return;
        std::uint32_t form{};
        const auto parsed = std::from_chars(npc.form_id.data() + 2, npc.form_id.data() + npc.form_id.size(), form, 16);
        if (parsed.ec != std::errc{} || parsed.ptr != npc.form_id.data() + npc.form_id.size() || form == 0 ||
            form == player.form_id()) return;
        attention_.attend({form, npc.origin_plugin, npc.playthrough_id},
                          {player.form_id(), player.origin_plugin(), player.playthrough_id()}, std::move(turn),
                          PlayerAttention::Clock::now());
    }

    // Both typed input and external Ask retain the same exact actor through context publication and response delivery.
    [[nodiscard]] bool queue_text_for_actor(Snapshot snapshot, std::string text, protocol_native::Identity target,
                                          std::optional<protocol_native::ControlSelection> retained_controls = {},
                                          protocol_native::TextIntent intent = protocol_native::TextIntent::unmarked,
                                          bool (*chat_composing)() noexcept = nullptr, bool object_npc = false,
                                          std::optional<protocol_native::PlayerAction> action = {}) {
        const auto controls = retained_controls.value_or(server_control_.state().selection);
        const bool private_object = controls.private_object || (object_npc && object_npcs_.is_private_actor(target));
        // Auto Chat watches only typed and voice turns; external Ask and prompts are refused, never rerouted.
        if (!retained_controls && controls.mode == "AUTOCHAT") {
            push_notification("SYNTH Auto Chat accepts only typed or voice input; the external request was not sent");
            return false;
        }
        // An object NPC is an item: there is no actor to capture (npc.object.v1).
        if (controls.mode != "NARRATOR" && controls.mode != "INJECTION_LOG" && !object_npc && !enrich_selected_actor(snapshot, target))
            return false;
        const auto deadline = tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{request_timeout_ms() * 2ULL};
        const auto admitted = snapshot;
        const auto owner = begin_player_turn(actor_key(target), controls.mode == "CLOSE", actions::confirm::Interrupt::new_line);
        {
            std::scoped_lock lock{hide_subtitle_mutex_};
            hide_subtitle_turn_ = PlayerDialogue::should_hide_player_subtitle(controls)
                ? owner : core::CancellationToken{};
        }
        if (private_object) dialogue_.mark_private_object_capture(owner, true);
        if (retained_controls && !object_npc && filler_admissible(controls, actor_key(target)) &&
            (!chat_composing || !chat_composing()) && filler_quiet(chat_composing != nullptr)) {
            try {
                if (auto admission = FillerAdmission::retain(admitted, target, owner, filler_variant_)) {
                    // Only the consumed Send can still own the host's pause. Never unpause ordinary audio here.
                    admission->drainedSubmission = chat_composing && composing_.load();
                    note_filler_actor(actor_key(target));
                    speech_.retain_filler(std::move(admission));
                }
            } catch (...) { /* Optional admission cannot discard player input. */ }
        }
        const bool show_local_echo = retained_controls.has_value() && !action.has_value() &&
            controls.mode != "AUTOCHAT" && controls.mode != "INJECTION_LOG" &&
            !PlayerDialogue::should_hide_player_subtitle(controls);
        const std::string local_echo_text = show_local_echo ? text : std::string{};
        if (!requests_.submit_text(std::move(snapshot), std::move(text), target, controls, intent, deadline, owner, std::move(action))) {
            if (current_turn_token().same_owner(owner)) speech_.cancel_filler();
            return false;
        }
        if (show_local_echo && admitted) {
            speech_.show_typed_echo(admitted->generation().value(), admitted->player().name(), local_echo_text, owner);
        }
        line_sent_while_composing_ = true;
        conversation_holds_.on_chat_closed(true);
        if (!object_npc && controls.mode != "NARRATOR" && controls.mode != "INJECTION_LOG")
            arm_pre_reply_voice_hold(target);
        if (object_npc && admitted) {
            if (const auto presence = object_npcs_.find_speaker(*admitted, target)) {
                object_npcs_.watch_reply(presence->speaker_form_id, presence->base_form_id,
                                         presence->location_form_id, admitted->generation());
            }
        }
        // Only typed player input retains its controls. Replacement is game-thread only, so the current turn here is
        // the one just admitted.
        if (retained_controls) dialogue_.watch_autochat(*admitted, target, controls, current_turn_token());
        claim_external_work(actor_key(target));
        mark_activity();
        return true;
    }

public:
    [[nodiscard]] static std::optional<std::string> clipboard_text(const std::function<bool()>& current = {}) {
        if ((current && !current()) || !OpenClipboard(nullptr)) return std::nullopt;
        struct ClipboardClose final { ~ClipboardClose() { CloseClipboard(); } } close;
        if (current && !current()) return std::nullopt;
        const auto handle = GetClipboardData(CF_UNICODETEXT);
        if (handle == nullptr) return std::nullopt;
        const auto* wide = static_cast<const wchar_t*>(GlobalLock(handle));
        if (wide == nullptr) return std::nullopt;
        struct ClipboardUnlock final {
            HANDLE handle;
            ~ClipboardUnlock() { ::GlobalUnlock(handle); }
        } unlock{handle};
        std::size_t length{};
        while (length <= 4096 && wide[length] != L'\0') ++length;
        if (length == 0 || length > 4096) return std::nullopt;
        const auto bytes = WideCharToMultiByte(CP_UTF8, WC_ERR_INVALID_CHARS, wide,
                                               static_cast<int>(length), nullptr, 0,
                                               nullptr, nullptr);
        if (bytes <= 0 || bytes > 4096) return std::nullopt;
        std::string result(static_cast<std::size_t>(bytes), '\0');
        if (WideCharToMultiByte(CP_UTF8, WC_ERR_INVALID_CHARS, wide, static_cast<int>(length),
                                result.data(), bytes, nullptr, nullptr) != bytes) {
            return std::nullopt;
        }
        return result;
    }

    using MicrophoneEvent = PlayerDialogue::MicrophoneEvent;

    // Only speech boundaries request a game-thread snapshot; idle/recording frames do no scene work.
    [[nodiscard]] MicrophoneEvent pump_open_microphone(core::SnapshotClock::time_point now) {
        // Stop optional output before the passive recorder can open, including calibration retries.
        if (open_mic_enabled() && !configuration_.audio.open_mic_muted && !dialogue_.recording())
            speech_.cancel_filler();
        const auto pumped = dialogue_.pump_open_microphone(now,
            runtime_paused_.load(std::memory_order_acquire) || composing_.load(std::memory_order_acquire) ||
            terminal_.load(std::memory_order_acquire), !speech_.playback_idle(), player_in_combat_, [this] { return begin_player_turn({}, false, actions::confirm::Interrupt::new_line); });
        if (pumped.voiced) mark_activity(now);
        set_open_mic_duck(pumped.duck);
        return pumped.event;
    }

    // Open mic barge-in duck: NPC voices play at [OpenMic] BargeInDuckPercent while speech over them is
    // being confirmed. The host clears it on frames that skip the open mic pump.
    // An ambient exchange the player is not in plays at the server's Nearby Talk Volume while the open mic hears them.
    void set_open_mic_duck(bool duck) noexcept {
        if (nearby_exchange_.load(std::memory_order_acquire) && speech_.playback_idle() && requests_.responses() == 0 &&
            rechat_.try_idle())
            nearby_exchange_.store(false, std::memory_order_release);
        auto factor = duck ? static_cast<float>(configuration_.audio.barge_in_duck_percent) / 100.0F : 1.0F;
        if (const auto tuning = client_.conversation_tuning(); tuning && (duck || player_voice_active()) &&
            nearby_exchange_.load(std::memory_order_acquire))
            factor = std::min(factor, static_cast<float>(tuning->volume_percent) / 100.0F);
        speech_.set_duck(factor);
    }

    // Settings-page calibration request ([OpenMic] Calibrate), started on the next open mic pump.
    void request_microphone_calibration(core::SnapshotClock::time_point now) { dialogue_.request_calibration(now); }

    // The sensitivity a finished calibration measured, once; the host writes it to the settings override.
    [[nodiscard]] std::optional<std::uint32_t> take_calibrated_sensitivity() noexcept {
        return dialogue_.take_calibrated_sensitivity();
    }

    void toggle_open_mic_mute() {
        configuration_.audio.open_mic_muted = !configuration_.audio.open_mic_muted;
        if (configuration_.audio.open_mic_muted) {
            cancel_voice_capture();
        }
        push_notification(configuration_.audio.open_mic_muted
                              ? "SYNTH open microphone muted"
                              : "SYNTH open microphone unmuted");
    }

#if !defined(SYNTH_WITH_F4SEVR)
    // Flat-only Diary Audio helpers (#712): fetch bounded WAV chunk and play on the dedicated centered diary voice.
    [[nodiscard]] SynthClient::DiaryAudioFetch fetch_diary_audio(std::string body, const Cancelled& stopped = {}) {
        return client_.fetch_diary_audio(std::move(body), stopped);
    }
    [[nodiscard]] bool play_diary_wav(std::shared_ptr<const std::vector<std::byte>> wav_bytes) noexcept {
        return speech_.play_diary_wav(std::move(wav_bytes));
    }
    void stop_diary_wav() noexcept { speech_.stop_diary_wav(); }
    [[nodiscard]] bool diary_playing() const noexcept { return speech_.diary_playing(); }
#endif

    enum class DashboardPage { home, plugins, life, life_history, narrators, narrator_diary, player, models, profiles, prompts, settings, npcs };

    // Only native routes may extend the validated server base. Never accept a renderer URL.
    [[nodiscard]] std::string dashboard_url(DashboardPage page = DashboardPage::home, std::uint64_t profile = 0) const {
        if (page == DashboardPage::narrator_diary) {
            auto target = configuration_.server.base_url + "ui/?section=roleplay&tab=diaries#narrator";
            if (const auto receipt = client_.poll_context(cancellation_.token().generation());
                receipt && *receipt && !(*receipt)->playthrough_id.empty() && !(*receipt)->session_id.empty()) {
                target += "/" + (*receipt)->playthrough_id + "/" + (*receipt)->session_id;
            }
            return target;
        }
        auto target = configuration_.server.base_url +
            (page == DashboardPage::life ? "ui/?section=roleplay&tab=backgroundlife" :
             page == DashboardPage::life_history ? "ui/?section=roleplay&tab=backgroundlife&bgl_tab=history" :
             page == DashboardPage::player ? "ui/configuration?tab=player#player-character" :
             page == DashboardPage::narrators ? "ui/configuration?tab=narration" :
             page == DashboardPage::models ? "ui/configuration?tab=settings&settings_tab=global-connectors" :
             page == DashboardPage::profiles ? "ui/configuration?tab=profiles" :
             page == DashboardPage::prompts ? "ui/configuration?tab=prompts" :
             page == DashboardPage::settings ? "ui/configuration?tab=settings" :
             page == DashboardPage::npcs ? "ui/configuration?tab=npc" :
             page == DashboardPage::plugins ? "ui/configuration?tab=serverplugins" : "ui/");
        if (page == DashboardPage::profiles && profile) target += "&profile=" + std::to_string(profile);
        return target;
    }

    bool open_control_panel(DashboardPage page = DashboardPage::home, std::uint64_t profile = 0) {
        const auto target = dashboard_url(page, profile);
        const auto result = reinterpret_cast<std::intptr_t>(
            ShellExecuteA(nullptr, "open", target.c_str(), nullptr, nullptr, SW_SHOWNORMAL));
        const bool accepted = result > 32;
        push_notification(accepted ? "Windows accepted the SYNTH control panel request"
                                   : "SYNTH could not open the control panel");
        return accepted;
    }

    // The dashboard resolves the copied identity to its own numeric editor id. No name, URL or
    // navigation command comes from the renderer, an NPC or the server.
    [[nodiscard]] std::string npc_editor_url(const NpcEditorTarget& target, std::string_view playthrough) const {
        const auto& actor = target.actor;
        if (terminal_.load(std::memory_order_acquire) || target.session.is_cancelled() || cancellation_.is_cancelled() ||
            target.session.generation() != cancellation_.token().generation() || actor.playthrough_id != playthrough ||
            !runtime::social_id(playthrough) || !protocol_native::narrator_wire_id(actor.form_id) ||
            (core::runtime_form_id(target.form) && (!core::parse_runtime_actor_id(actor.runtime_actor_id) ||
                core::runtime_actor_store().id_for(target.form) != actor.runtime_actor_id))) {
            return {};
        }
        return placed_editor_url(actor.form_id, actor.playthrough_id, actor.origin_plugin,
                                 core::runtime_form_id(target.form) ? actor.runtime_actor_id : "");
    }

    void open_npc_editor(const NpcEditorTarget& target, std::string_view playthrough) {
        const auto url = npc_editor_url(target, playthrough);
        if (url.empty()) {
            push_notification("SYNTH NPC selection expired. Reopen SYNTH Control.");
            return;
        }
        const auto result = reinterpret_cast<std::intptr_t>(
            ShellExecuteA(nullptr, "open", url.c_str(), nullptr, nullptr, SW_SHOWNORMAL));
        if (result <= 32) push_notification("SYNTH could not open the NPC editor");
    }

    // Settings retains only a native placement. Local IDs must never be treated as full load-order IDs.
    // "" when the placement is not valid or the session is ending.
    [[nodiscard]] std::string placed_editor_url(const std::string& form, const std::string& playthrough,
                                                const std::string& plugin, const std::string& runtimeId = {}) const {
        if (terminal_.load(std::memory_order_acquire) || cancellation_.is_cancelled() ||
            !runtime::social_id(playthrough) || (!protocol_native::narrator_wire_id(form) &&
            !(form.starts_with("local-") && form.size() == 12 &&
              form.find_first_not_of("0123456789abcdef", 6) == std::string::npos))) return {};
        auto url = configuration_.server.base_url + "ui/configuration?tab=npc&actor=" + form +
                   "&playthrough=" + playthrough;
        if (!runtimeId.empty()) {
            if (!core::parse_runtime_actor_id(runtimeId)) return {};
            url += "&runtime=" + runtimeId;
        } else {
            url += "&plugin=";
            constexpr char hex[] = "0123456789ABCDEF";
            for (const unsigned char byte : plugin) {
                url += '%';
                url += hex[byte >> 4];
                url += hex[byte & 15];
            }
        }
        return url;
    }

    bool open_placed_editor(const std::string& form, const std::string& playthrough,
                            const std::string& plugin, const std::string& runtimeId = {}) {
        const auto url = placed_editor_url(form, playthrough, plugin, runtimeId);
        if (url.empty()) return false;
        const auto result = reinterpret_cast<std::intptr_t>(
            ShellExecuteA(nullptr, "open", url.c_str(), nullptr, nullptr, SW_SHOWNORMAL));
        if (result <= 32) push_notification("SYNTH could not open the NPC editor");
        return result > 32;
    }

    [[nodiscard]] bool isolated_portrait_ready() const noexcept {
        return client_.isolated_portrait_ready() && !terminal_.load() && !runtime_paused_.load() &&
            !halting_.load() && !cancellation_.is_cancelled() && !vision_.active();
    }

    // Background turn token for isolated player portraits (independent of dialogue turns).
    [[nodiscard]] core::CancellationToken background_turn() {
        return dialogue_.background_turn();
    }

    static constexpr int max_player_portrait_failures = 3;

    // Game thread: checks periodically on the network lane whether the server needs an automatic Afterglow player
    // portrait (missing on load, LooksMenu close, or Web UI "Refresh portrait"). Parks cleanly while the player is
    // in 1st-person camera or Power Armor, and applies bounded backoff after consecutive Afterglow failures so
    // missing baked player FaceGeom (Fallout4.esm/00000007.nif) never hammers Afterglow or the server.
    [[nodiscard]] bool player_portrait_due(core::SnapshotClock::time_point now, const std::string& playthrough_id) {
        if (portraits_.consume_face_changed(now)) {
            player_portrait_failures_ = 0;
            player_portrait_backoff_until_ = {};
            player_portrait_needed_.store(true, std::memory_order_release);
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
            REX::INFO("SYNTH PipVision: player appearance changed; re-arming automatic player portrait");
#endif
        }
        if (playthrough_id.empty() || !isolated_portrait_ready() ||
            auto_portrait_pending_ || auto_isolated_portrait_.active()) return false;
        if (player_portrait_failures_ >= max_player_portrait_failures || now < player_portrait_backoff_until_) {
            return false;
        }
        if (player_portrait_needed_.load(std::memory_order_acquire)) {
            const auto readiness = IsolatedPortrait::inspect_player();
            if (!readiness.ready) {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                if (player_portrait_last_unready_reason_ != readiness.reason ||
                    now >= player_portrait_next_unready_log_) {
                    player_portrait_last_unready_reason_ = readiness.reason;
                    player_portrait_next_unready_log_ = now + std::chrono::seconds{60};
                    REX::INFO("SYNTH PipVision: deferring player portrait (reason={} camera={} pa={} radius={:.1f} 3p={} match={})",
                        readiness.reason, readiness.camera_state, readiness.state.in_power_armor,
                        readiness.state.bound_radius, readiness.state.third_person_3d_loaded,
                        readiness.state.active_3d_matches_third_person);
                }
#endif
                return false;
            }
            if (player_portrait_needed_.exchange(false, std::memory_order_acq_rel)) {
                player_portrait_last_unready_reason_.clear();
                player_portrait_next_probe_ = now + std::chrono::seconds{30};
                return true;
            }
        }
        if (player_portrait_probing_.load(std::memory_order_acquire) || now < player_portrait_next_probe_) return false;
        player_portrait_next_probe_ = now + std::chrono::seconds{20};
        if (player_portrait_probing_.exchange(true, std::memory_order_acq_rel)) return false;
        const auto token = cancellation_.token();
        const auto deadline = tasks::TaskLanes::Clock::now() + std::chrono::seconds{6};
        const auto submitted = network_.try_submit("network", tasks::TaskClass::background, deadline, token,
            [this, playthrough_id, token](const core::CancellationToken& cancel) {
                struct ClearFlag {
                    std::atomic_bool& flag;
                    ~ClearFlag() { flag.store(false, std::memory_order_release); }
                } clear{player_portrait_probing_};
                if (cancel.is_cancelled() || token.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                try {
                    const auto stopped = [&] { return cancel.is_cancelled() || terminal_.load(std::memory_order_acquire); };
                    int status_code = 0;
                    if (client_.query_player_portrait_needed(playthrough_id, stopped, &status_code)) {
                        player_portrait_needed_.store(true, std::memory_order_release);
                    } else if (status_code != 0 && status_code != 200) {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                        REX::WARN("SYNTH PipVision: player portrait status probe returned HTTP {}", status_code);
#endif
                    }
                } catch (...) {}
            });
        if (submitted != tasks::SubmitResult::accepted) {
            player_portrait_probing_.store(false, std::memory_order_release);
        }
        return false;
    }

    // Game thread: record the outcome of a player isolated Afterglow attempt with bounded backoff.
    void on_player_portrait_result(bool succeeded, std::string_view reason,
                                   core::SnapshotClock::time_point now = core::SnapshotClock::now()) noexcept {
        if (succeeded) {
            player_portrait_failures_ = 0;
            player_portrait_backoff_until_ = {};
            player_portrait_next_probe_ = now + std::chrono::seconds{60};
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
            REX::INFO("SYNTH PipVision: player isolated portrait submitted ({})", reason);
#endif
            return;
        }
        ++player_portrait_failures_;
        if (player_portrait_failures_ >= max_player_portrait_failures) {
            player_portrait_backoff_until_ = now + std::chrono::hours{24};
            player_portrait_next_probe_ = player_portrait_backoff_until_;
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
            REX::WARN("SYNTH PipVision: player isolated portrait failed ({}/{}, reason={}); pausing automatic player "
                      "portrait retries until LooksMenu/reload (Afterglow v1.0 requires baked FaceGeom "
                      "Meshes/Actors/Character/FaceGenData/FaceGeom/Fallout4.esm/00000007.nif <= 4 MiB)",
                player_portrait_failures_, max_player_portrait_failures, reason);
#endif
        } else {
            const auto delay = player_portrait_failures_ == 1
                ? std::chrono::seconds{60}
                : std::chrono::seconds{300};
            player_portrait_backoff_until_ = now + delay;
            player_portrait_next_probe_ = player_portrait_backoff_until_;
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
            REX::WARN("SYNTH PipVision: player isolated portrait failed ({}/{}, reason={}); backing off {}s",
                player_portrait_failures_, max_player_portrait_failures, reason,
                static_cast<long long>(delay.count()));
#endif
        }
    }

    // Invalidate the cached player portrait (called on LooksMenu close or explicit appearance change).
    void on_face_changed(core::SnapshotClock::time_point now = core::SnapshotClock::now()) noexcept {
        portraits_.on_face_changed(now);
    }

    // Any thread: known portrait media ID (e.g. "media/<sha256>" or "profile/...") for canonical actor_key, or empty.
    [[nodiscard]] std::string portrait_media_for(const std::string& actor_key) const {
        return portraits_.image_for(actor_key);
    }

    // Queue or mark a managed NPC's portrait status in AutoPortraits.
    void on_npc_managed(const std::string& key, const std::string& image_id,
                        core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        portraits_.on_managed(key, client_.runtime_session_id(), image_id, now);
    }

    // Prioritize an automatic Afterglow portrait refresh for a managed NPC.
    void request_portrait_refresh(const std::string& key,
                                  core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        portraits_.request_refresh(key, now);
    }

    // Submit an Afterglow isolated headshot for the player character (interaction_mode = "player_portrait").
    [[nodiscard]] bool submit_player_portrait(Snapshot snapshot, VisualCapture::IsolatedFrame isolated) {
        return vision_.submit(std::move(snapshot), "player_portrait",
            [](const core::RuntimeSnapshot&) -> std::optional<protocol_native::Identity> { return std::nullopt; },
            [](std::string) { return core::CancellationToken{}; },
            {}, nullptr, std::move(isolated));
    }

    // Send the worker JPEG back to the pump for final actor and appearance checks.
    [[nodiscard]] std::future<std::shared_ptr<const media_capture::CapturedImage>> encode_isolated_portrait(
        media_capture::CapturedPixels pixels, const core::CancellationToken& turn, tasks::TaskLanes::Deadline deadline) {
        return vision_.encode_isolated_portrait(std::move(pixels), turn, deadline);
    }

    // Pin the manual recipient and turn until the renderer completes on a later frame.
    [[nodiscard]] std::optional<integration::PromptTarget> prepare_manual_portrait(
        const Snapshot& snapshot, const integration::PromptTarget* retained) {
        cancel_auto_portrait("manual_portrait");
        const auto turn = dialogue_.current_turn();
        if (!snapshot || turn.is_cancelled() || snapshot->generation() != turn.generation()) return {};
        const auto target = retained ? dialogue_.selected_target(*snapshot, false, retained)
                                     : PlayerDialogue::pointed_subject(*snapshot);
        if (!target) return {};
        for (const auto& actor : snapshot->actors()) {
            if (context::identity_of(actor) != target->identity()) continue;
            integration::PromptTarget pinned{turn, actor.form_id(), actor.base_form_id(), actor.origin_plugin(),
                actor.base_origin_plugin(), actor.playthrough_id(), actor.name()};
            if (core::runtime_form_id(actor.form_id())) {
                pinned.runtime_id = core::runtime_actor_store().id_for(actor.form_id());
                if (pinned.runtime_id.empty()) return {};
            }
            return pinned;
        }
        return {};
    }

    // VisualCapture owns admission, the copied payload, pixel freeze and its worker; the pointed
    // subject and the "describe" turn replacement stay here and run during this call only.
    // A retained target (the menu wheel's recipient) is the portrait subject instead of the pointed actor.
    [[nodiscard]] bool submit_visual_capture(Snapshot snapshot, std::string interaction_mode,
                                             const integration::PromptTarget* retained = nullptr,
                                             VisualCapture::IsolatedFrame isolated = {}, bool crosshair_portrait = false) {
        if (interaction_mode != "place_describe") cancel_auto_portrait("manual_vision");
        const bool is_npc_portrait = interaction_mode == "npc_portrait";
        if (is_npc_portrait) portraits_.captured(core::SnapshotClock::now());
        auto captured_subject = std::make_shared<std::optional<protocol_native::Identity>>();
        const auto generation = cancellation_.token().generation().value();
        const auto seq = is_npc_portrait ? (portrait_op_seq_.fetch_add(1, std::memory_order_acq_rel) + 1) : 0ULL;
        VisualCapture::PortraitComplete on_complete;
        if (is_npc_portrait) {
            on_complete = [this, generation, seq, captured_subject](VisualCapture::PortraitResult result) {
                if (!*captured_subject) return;
                const auto& subject = **captured_subject;
                if (subject.playthrough_id.empty() || subject.origin_plugin.empty() || subject.form_id.empty()) return;
                const auto form = confirm::detail::parse_form_id(subject.form_id);
                PortraitUpdate update{
                    PortraitUpdate::Kind::capture,
                    generation,
                    seq,
                    wire_actor_key(subject),
                    subject.display_name,
                    form.value_or(0U),
                    false,
                    false,
                    std::move(result),
                };
                queue_portrait_update(std::move(update));
            };
        }
        return vision_.submit(std::move(snapshot), std::move(interaction_mode),
            [this, retained, crosshair_portrait, captured_subject](const core::RuntimeSnapshot& current) -> std::optional<protocol_native::Identity> {
                auto resolve = [&]() -> std::optional<protocol_native::Identity> {
                    // Keep the crosshair's original eligibility rules without applying menu dialogue cooldowns.
                    if (crosshair_portrait) {
                        if (!retained || retained->session.is_cancelled() ||
                            retained->session.generation() != current.generation()) return std::nullopt;
                        for (const auto& actor : current.actors()) {
                            if (!retained->matches(actor) || !targeting::dialogue_actor_available(actor)) continue;
                            if ((!retained->runtime_id.empty() &&
                                 retained->runtime_id != core::runtime_actor_store().id_for(actor.form_id())) ||
                                targeting::distance(current.player_pose().position(), actor.position()) >
                                    targeting::SelectionBounds{}.maximum_distance) return std::nullopt;
                            return identity(actor);
                        }
                        return std::nullopt;
                    }
                    if (retained) {
                        if (auto target = dialogue_.selected_target(current, false, retained)) return identity(*target);
                        return std::nullopt;
                    }
                    if (auto target = PlayerDialogue::pointed_subject(current)) return identity(*target);
                    return std::nullopt;
                };
                *captured_subject = resolve();
                return *captured_subject;
            },
            [this](std::string actor) { return begin_player_turn(std::move(actor), false, actions::confirm::Interrupt::new_line); },
            {}, nullptr, std::move(isolated), false, std::move(on_complete));
    }

    // Flat Settings can withdraw consent while an availability check or upload is queued.
    void set_auto_portraits(bool enabled) {
        if (!enabled) cancel_auto_portrait("disabled");
        portraits_.enable(enabled);
    }

    // Manual PipVision, teardown, or disabling AutoPortraits cancels any pending automatic Afterglow render.
    void cancel_auto_portrait(const char* reason = "cancelled") noexcept {
        if (auto_portrait_pending_) {
            const auto key = auto_portrait_pending_->key;
            const auto name = auto_portrait_pending_->actor_name;
            const auto form = auto_portrait_pending_->actor.form;
            const bool was_refresh = auto_portrait_pending_->refresh;
            auto_isolated_portrait_.reset();
            auto_portrait_pending_.reset();
            portraits_.finish_render(key, false, {}, core::SnapshotClock::now(), true, was_refresh);
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
            REX::INFO("SYNTH AutoPortraits: cancelled Afterglow headshot for {} (ref={:08X} reason={})",
                name, form, reason ? reason : "cancelled");
#else
            (void)name;
            (void)form;
            (void)reason;
#endif
        } else {
            auto_isolated_portrait_.reset();
        }
        if (auto_portrait_inflight_) {
            vision_.cancel_isolated_upload();
        }
        portraits_.cancel();
    }

    // Periodic flat snapshots enroll every eligible nearby NPC (e.g. Marcy Long) lacking a portrait,
    // verify missing status via lightweight GET /api/v1/edit/npc/portrait/status (no MenuPanels /
    // context_sequence lockstep, never HTTP 409), and start an isolated Afterglow render — never raw
    // screen capture. Cleanly logs once if gated off.
    void observe_portraits(const Snapshot& snapshot, core::SnapshotClock::time_point now) {
        if (!portraits_.enabled()) {
            log_auto_portraits_gate_once("disabled (auto_portraits=false or non-flat runtime)");
            return;
        }
        if (!IsolatedPortrait::installed()) {
            log_auto_portraits_gate_once("Afterglow.dll not installed");
            return;
        }
        if (!client_.isolated_portrait_ready()) {
            log_auto_portraits_gate_once("server did not negotiate synth.isolated_render.v1");
            return;
        }
        auto_portraits_gate_logged_.clear();
        const auto current_generation = cancellation_.token().generation().value();
        sync_portrait_session(current_generation);
        drain_portrait_completions(current_generation, now);
        if (!snapshot || !background_camera_idle()) return;

        // If a newer capture or activation status already applied for the actor of the pending
        // periodic check, discard the stale periodic check before observe() absorbs it.
        if (observe_portrait_check_ &&
            (observe_portrait_check_->present.load(std::memory_order_acquire) ||
             observe_portrait_check_->missing.load(std::memory_order_acquire) ||
             observe_portrait_check_->unregistered.load(std::memory_order_acquire) ||
             observe_portrait_check_->failed.load(std::memory_order_acquire))) {
            const auto norm = AutoPortraits::normalize_key(observe_portrait_check_->key);
            const auto applied = portrait_applied_seq_.find(norm);
            if (applied != portrait_applied_seq_.end() && observe_portrait_check_seq_ < applied->second) {
                portraits_.cancel();
            } else if (observe_portrait_check_->present.load(std::memory_order_acquire) ||
                       observe_portrait_check_->missing.load(std::memory_order_acquire)) {
                portrait_applied_seq_[norm] = observe_portrait_check_seq_;
            }
            observe_portrait_check_.reset();
            observe_portrait_check_seq_ = 0;
        }

        if (auto check = portraits_.observe(*snapshot, now, cancellation_.token())) {
            observe_portrait_check_ = check;
            observe_portrait_check_seq_ = portrait_op_seq_.fetch_add(1, std::memory_order_acq_rel) + 1;
            const auto token = portraits_.token();
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
            REX::INFO("SYNTH AutoPortraits: checking portrait status for {} (ref={:08X} plugin={} waiting={})",
                check->actor_name.empty() ? check->key : check->actor_name,
                check->actor.form, check->actor.plugin, portraits_.waiting_count());
#endif
            const auto submitted = network_.try_submit("network", tasks::TaskClass::background, check->deadline, token,
                [this, check, token](const core::CancellationToken& cancel) {
                    const auto stopped = [&] {
                        return cancel.is_cancelled() || token.is_cancelled() ||
                               terminal_.load(std::memory_order_acquire) ||
                               core::SnapshotClock::now() >= check->deadline;
                    };
                    if (stopped()) {
                        check->mark_failed();
                        return;
                    }
                    try {
                        int http_status = 0;
                        const auto status = client_.query_npc_portrait_status(
                            check->playthrough, check->actor.form, check->actor.plugin, stopped, &http_status);
                        if (stopped()) {
                            check->mark_failed();
                            return;
                        }
                        if (!status) {
                            check->mark_failed();
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                            REX::WARN("SYNTH AutoPortraits: status check failed for {} (ref={:08X} http={})",
                                check->actor_name.empty() ? check->key : check->actor_name,
                                check->actor.form, http_status);
#endif
                            return;
                        }
                        if (status->has_portrait) {
                            check->mark_present(status->image_id, status->refresh);
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                            REX::INFO("SYNTH AutoPortraits: {} (ref={:08X}) already has portrait (image={} refresh={})",
                                check->actor_name.empty() ? check->key : check->actor_name,
                                check->actor.form, status->image_id, status->refresh);
#endif
                        } else if (!status->registered) {
                            check->mark_unregistered();
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                            REX::INFO("SYNTH AutoPortraits: deferring {} (ref={:08X}) — NPC not registered in SYNTH yet",
                                check->actor_name.empty() ? check->key : check->actor_name,
                                check->actor.form);
#endif
                        } else {
                            check->mark_missing(status->refresh);
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                            REX::INFO("SYNTH AutoPortraits: {} (ref={:08X}) missing portrait — queued for Afterglow",
                                check->actor_name.empty() ? check->key : check->actor_name,
                                check->actor.form);
#endif
                        }
                    } catch (const std::exception& error) {
                        check->mark_failed();
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                        REX::WARN("SYNTH AutoPortraits: status check exception for {} (ref={:08X}): {}",
                            check->actor_name.empty() ? check->key : check->actor_name,
                            check->actor.form, error.what());
#else
                        (void)error;
#endif
                    }
                });
            if (submitted != tasks::SubmitResult::accepted) {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                REX::WARN("SYNTH AutoPortraits: network lane rejected status check for {} (ref={:08X})",
                    check->actor_name.empty() ? check->key : check->actor_name, check->actor.form);
#endif
                observe_portrait_check_.reset();
                observe_portrait_check_seq_ = 0;
                portraits_.cancel();
            }
        }
        if (auto_portrait_pending_ || auto_portrait_inflight_ || auto_isolated_portrait_.active() ||
            menu_open_.load(std::memory_order_acquire) || !isolated_portrait_ready()) return;
        if (const auto candidate = portraits_.next_render_candidate(*snapshot, now, cancellation_.token(), true)) {
            const auto& label = candidate->actor_name.empty() ? candidate->key : candidate->actor_name;
            if (auto_isolated_portrait_.begin(candidate->actor.form, candidate->actor.base,
                                              candidate->refresh ? 1U : 0U)) {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                REX::INFO("SYNTH AutoPortraits: starting Afterglow render for {} (ref={:08X} base={:08X} refresh={} gen={})",
                    label, candidate->actor.form, candidate->actor.base, candidate->refresh,
                    auto_isolated_portrait_.last_request_generation());
#endif
                auto_portrait_pending_ = PendingAutoPortrait{
                    candidate->key, label, candidate->actor, snapshot,
                    cancellation_.token().generation().value(), now + std::chrono::seconds{30},
                    candidate->refresh, {}, {}};
            } else {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                REX::WARN("SYNTH AutoPortraits: Afterglow begin() rejected for {} (ref={:08X} base={:08X} detail={} gen={})",
                    label, candidate->actor.form, candidate->actor.base,
                    auto_isolated_portrait_.last_poll_detail(),
                    auto_isolated_portrait_.last_observed_generation());
#endif
                portraits_.finish_render(candidate->key, false, {}, now, false, candidate->refresh);
            }
        }
    }

    // Automatic NPC portraits use Afterglow exclusively (pumped in PluginSession::pump), never raw window capture.
    [[nodiscard]] bool portrait_due(core::SnapshotClock::time_point) const { return false; }

    // Retained for host binary/source compatibility; automatic portraits never take raw screen captures.
    void capture_auto_portrait(Snapshot, media_capture::WindowReader) { portraits_.cancel(); }

    // Background place looks (flat): [PipVision] BackgroundPlaces and the init's place_vision grant.
    [[nodiscard]] bool place_vision_ready() const noexcept {
        return configuration_.behavior.background_places && client_.place_vision_ready();
    }

    // Game thread, from the periodic background snapshot: feeds the place settle timers.
    void observe_place(const Snapshot& snapshot, core::SnapshotClock::time_point now) {
        if (!snapshot || snapshot->generation() != cancellation_.token().generation() || !place_vision_ready()) return;
        // The init's places that already have a look are never captured.
        if (auto known = client_.take_place_vision_known()) places_.seed(*known);
        places_.observe(*snapshot, now);
    }

    // Game thread: the chat's PipVision dot for this snapshot's place (see PlaceVision::stored); empty while the
    // background place feature is off, since only its init lists the places that have a look.
    [[nodiscard]] std::optional<bool> place_stored(const core::RuntimeSnapshot& snapshot) {
        if (snapshot.generation() != cancellation_.token().generation() || !place_vision_ready()) return std::nullopt;
        if (auto known = client_.take_place_vision_known()) places_.seed(*known);
        return places_.stored(snapshot);
    }

    // Game thread: a manual Capture Snapshot taken at this snapshot's place.
    void note_place_capture(const core::RuntimeSnapshot& snapshot) { places_.note_capture(snapshot); }

    // Both background camera users yield to dialogue, recording and foreground captures.
    [[nodiscard]] bool background_camera_idle() const {
        return client_.ready() && !runtime_paused() && !terminal_.load() && !halting_.load() && !composing_.load() &&
            !dialogue_.recording() && !player_voice_active() && requests_.responses() == 0 && actions_.active() == 0 &&
            !speech_.jobs_active() && speech_.playback_idle() && !narrator_.talking() && !vision_.active();
    }

    // Game thread: true once when a new place settled while no dialogue, reply, recording, action or capture is going
    // on; the location is then tried for this session and the caller takes the HUD-free place_describe picture. The
    // caller checks menus and combat.
    [[nodiscard]] bool place_capture_due(core::SnapshotClock::time_point now) {
        if (!place_vision_ready() || !background_camera_idle() || !places_.due(now)) return false;
        places_.mark_tried();
        return true;
    }

    // Background NPC looks (flat): [PipVision] BackgroundNpcs and the init's npc_vision grant.
    [[nodiscard]] bool npc_vision_ready() const noexcept {
        return configuration_.behavior.background_npcs && client_.npc_vision_ready();
    }

    // Game thread, from the periodic background snapshot: who is in view while the player stands still.
    // Also invalidates BackgroundVision caches for any follower whose equipped gear or Power Armor changed.
    void observe_npc_vision(const Snapshot& snapshot, core::SnapshotClock::time_point now) {
        if (!snapshot || snapshot->generation() != cancellation_.token().generation() || !npc_vision_ready()) return;
        if (auto known = client_.take_npc_vision_known()) npcs_.seed(*known);
        for (const auto& changed : vision_.observe_follower_equipment(*snapshot)) npcs_.invalidate(changed);
        std::vector<std::string> replied;
        {
            std::scoped_lock lock{npc_replies_mutex_};
            replied.swap(npc_replies_);
        }
        for (const auto& actor : replied) npcs_.replied(actor);
        npcs_.observe(*snapshot, now);
    }

    // Game thread: true once when an NPC in view needs a look, under the rules of place_capture_due. `sees` casts the one
    // ray from the player to that NPC (its form id); a wall in between puts it off.
    template <class Sees>
    [[nodiscard]] bool npc_capture_due(core::SnapshotClock::time_point now, Sees&& sees) {
        if (!npc_vision_ready() || !background_camera_idle()) return false;
        const auto npc = npcs_.due(now);
        if (!npc) return false;
        if (!std::forward<Sees>(sees)(*npc)) {
            npcs_.blocked(now);
            return false;
        }
        npcs_.chosen(now);
        return true;
    }

    // Freeze the picture only while the chosen NPC is still in view and nothing else started.
    void capture_npc_look(Snapshot snapshot) {
        if (!snapshot || !npc_vision_ready() || !background_camera_idle()) return;
        const auto* npc = npcs_.take(*snapshot);
        if (!npc) return;
        const auto subject = identity(*npc);
        (void)vision_.submit(std::move(snapshot), "npc_describe",
            [&subject](const core::RuntimeSnapshot&) { return std::optional{subject}; },
            [](std::string) { return core::CancellationToken{}; });
    }

    // NPC view pictures (flat): [PipVision] NpcViews and the init's npc_view grant.
    [[nodiscard]] bool npc_view_ready() const noexcept {
        return configuration_.behavior.npc_views && client_.npc_view_ready();
    }

    // Game thread, from the perception read: this NPC looked around for a reply.
    void note_npc_scanned(std::uint32_t form_id) {
        if (npc_view_ready()) views_.scanned(form_id, cancellation_.token().generation().value(), core::SnapshotClock::now());
    }

    // Game thread: true once when the camera shares the view of the NPC scanned last, under the rules of place_capture_due.
    template <class Shares>
    [[nodiscard]] bool npc_view_due(core::SnapshotClock::time_point now, Shares&& shares) {
        if (!npc_view_ready() || !background_camera_idle()) return false;
        if (const auto refusal = vision_.take_view_refusal(); refusal != VisualCapture::ViewRefusal::none)
            views_.answered(viewed_, refusal == VisualCapture::ViewRefusal::limit, now);
        return views_.due(cancellation_.token().generation().value(), now, std::forward<Shares>(shares));
    }

    // Freeze the picture only while the view is still shared and nothing else started.
    template <class Shares>
    void capture_npc_view(Snapshot snapshot, Shares&& shares) {
        const auto form_id = views_.take();
        if (!form_id || !snapshot || !npc_view_ready() || !background_camera_idle() || snapshot->player().in_combat()) return;
        const auto actor = std::ranges::find(snapshot->actors(), form_id, &core::ActorSnapshot::form_id);
        if (actor == snapshot->actors().end() || !targeting::dialogue_actor_available(*actor) || actor->origin_plugin().empty() ||
            !std::forward<Shares>(shares)(form_id)) return;
        const auto subject = identity(*actor);
        viewed_ = form_id;
        (void)vision_.submit(std::move(snapshot), "npc_view",
            [&subject](const core::RuntimeSnapshot&) { return std::optional{subject}; },
            [](std::string) { return core::CancellationToken{}; });
    }

    // Copy the pointed actor and snapshot on the game thread; admission runs only on the network lane.
    [[nodiscard]] bool request_npc_diary(Snapshot snapshot, const integration::PromptTarget* retained = nullptr) {
        return request_diary(std::move(snapshot), protocol_native::DiaryRole::npc, retained);
    }

    [[nodiscard]] bool automatic_diary_ready() const { return diary_.automatic_ready(); }

    // Smart Wait (flat): whether `/narrator wait` holds a description, and the rest starts the game reported after it.
    [[nodiscard]] bool smart_wait_held() const { return narrator_.wait_held(); }
    void smart_wait_rested(Snapshot snapshot, bool slept, std::optional<double> waited_hours) {
        narrator_.rested(std::move(snapshot), slept, waited_hours);
    }

    // DiaryRequests owns the rest queue, pending diary and every diary RPC; the session keeps selection.
    [[nodiscard]] std::size_t queue_automatic_diaries(Snapshot snapshot, const core::RestEventBatch& starts) {
        return diary_.queue_automatic(std::move(snapshot), starts);
    }

    [[nodiscard]] bool request_diary(Snapshot snapshot, protocol_native::DiaryRole role,
                                   const integration::PromptTarget* retained = nullptr) {
        return diary_.request(std::move(snapshot), role,
            [this, retained](const core::RuntimeSnapshot& current) -> std::optional<protocol_native::Identity> {
                const auto selected = retained ? dialogue_.selected_target(current, false, retained)
                                               : PlayerDialogue::pointed_subject(current);
                return selected ? std::optional{identity(*selected)} : std::nullopt;
            });
    }

    // Native adapters capture only when a finished diary needs a new save frontier, never on the worker.
    [[nodiscard]] bool diary_checkpoint_needed() {
        if (terminal_.load(std::memory_order_acquire) || runtime_paused_.load(std::memory_order_acquire) ||
            requests_.responses() != 0 ||
            actions_.active() != 0 || speech_.jobs_active() ||
            dialogue_.recording() || !speech_.playback_idle()) return false;
        return narrator_.checkpoint_due() || diary_.checkpoint_due();
    }

    [[nodiscard]] bool checkpoint_diary(Snapshot snapshot) {
        if (!snapshot || snapshot->generation() != cancellation_.token().generation() || !diary_checkpoint_needed()) return false;
        if (narrator_.checkpoint_due()) return narrator_.checkpoint(std::move(snapshot));
        const auto selected = dialogue_.selected_target(*snapshot, false);
        const auto target = selected ? std::optional{identity(*selected)} : std::nullopt;
        return diary_.checkpoint(std::move(snapshot), target);
    }

    // ContextPublication copies identities and target here and publishes before the refresh RPC.
    [[nodiscard]] bool refresh_dynamic_profiles(Snapshot snapshot, std::string_view scope = "automatic", std::uint32_t target_form_id = 0) {
        return context_.refresh_dynamic_profiles(std::move(snapshot), scope, target_form_id);
    }

    // Game thread: true once per burst of profile.refresh_requested wake hints (the NPC editor's Update now).
    [[nodiscard]] bool take_profile_refresh_request() noexcept {
        const auto requests = client_.wake_signal().profile_refresh_requests();
        if (requests == profile_wakes_seen_) return false;
        profile_wakes_seen_ = requests;
        return true;
    }

    [[nodiscard]] static config::Config load_configuration() {
        const auto root = std::filesystem::current_path();
        const auto defaults = root / "Data/F4SE/Plugins/SYNTH.ini";
        const auto custom = root / "Data/F4SE/Plugins/SYNTH_custom.ini";
        // Release packages ship no SYNTH.ini: create it from the embedded default on first start and
        // append newly introduced settings to an existing file without changing any existing value.
        (void)config::DefaultIni::ensure(defaults);
        std::error_code error;
        const bool readable = std::filesystem::is_regular_file(defaults, error) && !error;
#if defined(SYNTH_WITH_F4SEVR)
        // Fallout 4 VR has no F4SE Menu Framework. MCM VR's saved page values sit between the two files.
        const auto mcm = root / config::mcm::settings_path;
        if (readable) {
            return config::mcm::load(defaults, mcm, custom);
        }
        config::Config fallback;
        config::detail::merge_text(fallback, config::DefaultIni::text(), "built-in defaults");
        if (std::filesystem::exists(mcm)) {
            config::detail::merge_text(fallback, config::mcm::translate(config::detail::read_file(mcm), mcm.string()), mcm.string());
        }
        if (std::filesystem::exists(custom)) {
            config::detail::merge_text(fallback, config::detail::read_file(custom), custom.string());
        }
        config::detail::validate(fallback);
        return fallback;
#else
        const auto extended_mcm = root / "Data/F4SE/Plugins/SYNTH_mcm.ini";
        if (readable) {
            auto loaded = config::load(defaults, custom);
            config::merge_extended_file(loaded, extended_mcm);
            return loaded;
        }
        config::Config fallback;
        config::detail::merge_text(fallback, config::DefaultIni::text(), "built-in defaults");
        if (std::filesystem::exists(custom)) {
            config::detail::merge_text(fallback, config::detail::read_file(custom), custom.string());
        }
        config::detail::validate(fallback);
        config::merge_extended_file(fallback, extended_mcm);
        return fallback;
#endif
    }

private:
    // Disconnected game-thread entry. Only a synchronous selection change may issue a request.
    // The existing player turn must already own its acknowledged context. Never sample it on a worker.
    [[nodiscard]] std::unique_ptr<director::DirectorSceneRequest> change_director_selection(
        const Snapshot& snapshot, const SynthClient::ContextReceipt& receipt,
        const std::vector<integration::PromptTarget>& selected,
        std::variant<std::string, protocol_native::Media> input, std::optional<std::string> audio,
        std::chrono::steady_clock::time_point deadline) {
        const auto turn = current_turn_token();
        auto eligible = prepare_chat_targets(snapshot);
        if (!snapshot || (snapshot->variant() == core::RuntimeVariant::vr ? "vr" : "flat") != client_.runtime_variant())
            eligible.clear();
        return director::DirectorSceneRequest::replace(spectator_, turn, receipt, selected, eligible,
            current_controls()(), std::move(input), std::move(audio), deadline);
    }

    [[nodiscard]] core::CancellationToken current_turn_token() { return dialogue_.current_turn(); }

    // Freeze at push-to-talk or open-mic speech admission, before upload and context publication.
    [[nodiscard]] PlayerDialogue::Controls voice_controls() {
        return [this] {
            auto controls = current_controls()();
            if (client_.player_mood_ready() && protocol_native::player_mood_mode(controls.mode))
                controls.mood = player_mood_;
            return controls;
        };
    }

    // Per-call views of session state passed to the dialogue owner; never retained by it.
    [[nodiscard]] PlayerDialogue::Controls current_controls() {
        return [this] {
            auto selection = server_control_.dialogue_selection();
            if (narrator_.talking()) selection = {"NARRATOR", selection.model_slot}; // The private lane has no audience.
            return selection;
        };
    }

    // Game-thread admission only: invalidate old chains without HTTP or worker joins.
    // `reason` is what ended the player's previous turn; an open player-confirm box is answered with it.
    [[nodiscard]] core::CancellationToken begin_player_turn(std::string actor = {}, bool close_capture = false,
                                                            actions::confirm::Interrupt reason = actions::confirm::Interrupt::interrupted) {
        narrator_.cancel_local();
        if (configuration_.behavior.companion_combat_comments) observations_.discard_combat_reactions();
        cancel_companion_remark();
        // A walk survives unrelated player input; only an already-started exchange is interrupted.
        social_.interrupt_dialogue();
        nearby_exchange_.store(false, std::memory_order_release);
        conversation_holds_.clear();
        trace_->record(diagnostics::ConversationStage::turn_admitted,cancellation_.token().generation().value());
        speech_.cancel_filler();
        const auto turn = dialogue_.replace_turn(close_capture);
        (void)network_.discard_cancelled();
        (void)speech_.discard_cancelled_jobs();
        dialogue_.begin_external(std::move(actor));
        dialogue_.cancel_interrupted_turn();
        speech_.interrupt_playback();
        actions_.clear(reason);
        rechat_.clear();
        reading_.clear();
        return turn;
    }

    // A late stream failure invalidates its owned work, never the replacement turn's audio.
    void invalidate_response(core::CancellationToken cancellation) {
        if(!dialogue_.cancel_turn_if_owner(cancellation)&&!social_.invalidate_dialogue(cancellation))return;
        dialogue_.cancel_interrupted_turn();
    }

    void claim_external_work(std::optional<std::string> actor) { dialogue_.claim_external(std::move(actor)); }

    [[nodiscard]] std::uint64_t request_timeout_ms() const noexcept {
        return static_cast<std::uint64_t>(configuration_.behavior.ai_response_timeout_seconds) * 1000ULL;
    }

    // Shared activity clock behind the bored claim; ActivationTriggers owns it.
    void mark_activity(core::SnapshotClock::time_point when = core::SnapshotClock::now()) {
        activation_.mark_activity(when);
    }

    [[nodiscard]] static std::string make_runtime_session_id(core::RuntimeVariant variant) {
        static std::atomic_uint64_t sequence{};
        const auto ticks = std::chrono::steady_clock::now().time_since_epoch().count();
        return std::string{"runtime:"} +
               (variant == core::RuntimeVariant::vr ? "vr:" : "flat:") +
               std::to_string(GetCurrentProcessId()) + ":" + std::to_string(ticks) + ":" +
               std::to_string(sequence.fetch_add(1, std::memory_order_relaxed) + 1);
    }

    void schedule_acknowledgement_flush() noexcept {
        if (terminal_.load(std::memory_order_acquire) || cancellation_.is_cancelled()) return;
        if (ack_flush_queued_.exchange(true, std::memory_order_acq_rel)) return;
        try {
            struct FlagGuard final {
                std::atomic_bool& flag;
                ~FlagGuard() { flag.store(false, std::memory_order_release); }
            };
            auto guard = std::make_shared<FlagGuard>(ack_flush_queued_);
            const auto deadline = tasks::TaskLanes::Clock::now() + std::chrono::seconds{10};
            const auto accepted = network_.try_submit(
                "network", tasks::TaskClass::background, deadline, cancellation_.token(),
                [this, guard = std::move(guard)](const core::CancellationToken& cancellation) mutable {
                    guard.reset();
                    if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) return;
                    client_.flush_acknowledgements();
                });
            if (accepted != tasks::SubmitResult::accepted) {
                ack_flush_queued_.store(false, std::memory_order_release);
            }
        } catch (...) {
            ack_flush_queued_.store(false, std::memory_order_release);
        }
    }

    [[nodiscard]] RequestOutcome publish_snapshot(const Snapshot& owned_snapshot,
                                                   const std::optional<protocol_native::Identity>& target, core::CancellationToken cancellation,
                                                   std::vector<protocol_native::Identity>* published_audience = nullptr,
                                                   const std::optional<protocol_native::NativeQuestBatch>& quest_events = std::nullopt,
                                                   const std::optional<protocol_native::NativePlayerEvent>& player_event = std::nullopt,
                                                   const std::shared_ptr<const ActorEventDelivery::Prepared>& actor_events = {},
                                                   const protocol_native::ControlSelection& controls = {},
                                                   const runtime::SocialTaskDescriptor* social_pair = nullptr) {
        return context_.publish(owned_snapshot, target, std::move(cancellation), published_audience, quest_events,
                                player_event, actor_events, controls, social_pair);
    }

    void handle_line(const protocol_native::Line& line, const Snapshot& snapshot,
                     const core::CancellationToken& owner, bool allow_followup = true,
                     const std::shared_ptr<RechatPrefetch>& prefetch = {}, bool combat_bark = false,
                     std::optional<core::SnapshotClock::time_point> companion_start_by = std::nullopt) {
        // A bound Spectator session runs each reply under its own child token; the owner keeps turn and rollback identity.
        const auto& cancellation = line.reply_token;
        if (!cancellation.same_owner(owner) && !cancellation.child_of(owner)) return;
        if (cancellation.is_cancelled() || !snapshot || line.generation != snapshot->generation().value() || line.context_sequence == 0
            || terminal_.load(std::memory_order_acquire)) return;
        trace_->record(diagnostics::ConversationStage::line_applied,line.generation,line.context_sequence,line.request_id,line.line_id);
        if(const auto* offer=std::get_if<protocol_native::SocialTaskOffer>(&line.payload)) {
            social_.accept_offer(offer->task,snapshot);return;
        }
        if (const auto* status = std::get_if<protocol_native::Status>(&line.payload);
            status && status->code == "speech_not_recognized") {
            push_notification("SYNTH did not recognize speech; try again.");
            return;
        }
        if (const auto* status = std::get_if<protocol_native::Status>(&line.payload); status && status->speech_retarget) {
            // Only the voice turn that offered candidates may be answered, and only with another offered candidate.
            {
                std::scoped_lock lock{speech_retarget_mutex_};
                const auto& named = status->speech_retarget->target;
                const bool offered = speech_retarget_offer_ && (owner.same_owner(speech_retarget_offer_->turn) ||
                    owner.child_of(speech_retarget_offer_->turn)) && (client_.manual_group_ready() || actor_key(named) != actor_key(speech_retarget_offer_->original)) &&
                    std::ranges::any_of(speech_retarget_offer_->candidates, [&](const auto& candidate) {
                        return actor_key(candidate) == actor_key(named);
                    });
                if (offered) {
                    auto retarget = *std::exchange(speech_retarget_offer_, std::nullopt);
                    retarget.named = named;
                    retarget.transcript = status->speech_retarget->transcript;
                    speech_retarget_ = std::move(retarget);
                    return;
                }
            }
            push_notification("SYNTH ignored a voice retarget it did not offer; nothing was sent");
            return;
        }
        if (const auto* status = std::get_if<protocol_native::Status>(&line.payload);
            status && status->code == "room_rental_dialogue") {
            rechat_.drop_direct_parent(line);
            push_notification("Use Talk and choose the room option if offered. SYNTH has not charged you.");
            const auto host = status->detail == "0x0005fd2f" ? 0x5FD2Fu :
                              status->detail == "0x00002eff" ? 0x2EFFu :
                              status->detail == "0x000226dd" ? 0x226DDu : 0u;
            if (host && line.protocol_version == 2 && client_.runtime_variant() == "flat") {
                (void)dispatcher_.try_enqueue(snapshot->generation(), [host, cancellation](runtime::IFalloutRuntime& game) {
                    if (!cancellation.is_cancelled() && cancellation.generation() == game.generation())
                        game.observe_room(host, cancellation);
                });
            }
            return;
        }
        if (const auto* status = std::get_if<protocol_native::Status>(&line.payload);
            status && status->code == "combat_identification_complete") {
            rechat_.drop_direct_parent(line);
            return;
        }
        if (const auto* status = std::get_if<protocol_native::Status>(&line.payload);
            status && status->code == "companion_reading_passage") {
            if (status->detail == "continue" && snapshot->variant() == core::RuntimeVariant::flat) reading_.arm(line);
            return;
        }
        if (const auto* end = std::get_if<protocol_native::End>(&line.payload); end && allow_followup) {
            if(end->status=="complete")social_.complete_request(line.request_id);
            rechat_.complete_parent(line.request_id, end->status == "complete");
            return;
        }
        if (const auto* dialogue = std::get_if<protocol_native::Dialogue>(&line.payload)) {
            // Cancel any pending/playing filler immediately as soon as the real TTS reply begins.
            speech_.cancel_filler();
            // A87-1: once an NPC's end_conversation arrived in this turn, its remaining lines are not spoken.
            if (const auto* speaker = std::get_if<protocol_native::Identity>(&dialogue->speaker); speaker && allow_followup) {
                std::scoped_lock lock{ended_speakers_mutex_};
                if (ended_turn_.same_owner(owner) && std::ranges::find(ended_speakers_, actor_key(*speaker)) != ended_speakers_.end())
                    return;
            }
            if (const auto* reply_actor = std::get_if<protocol_native::Identity>(&dialogue->speaker)) {
                release_pre_reply_voice_hold(*reply_actor);
            }
            // An enrolled line has no emission-time server history; only its accepted heard receipt raises the frontier.
            if (!dialogue->receipt_required) context_.note_dialogue_history(snapshot->variant(), owner);
            mark_activity();
            if (const auto* reply_actor = std::get_if<protocol_native::Identity>(&dialogue->speaker)) {
                if (const auto obj_presence = object_npcs_.find_speaker(*snapshot, *reply_actor)) {
                    object_npcs_.watch_reply(obj_presence->speaker_form_id, obj_presence->base_form_id,
                                             obj_presence->location_form_id, snapshot->generation());
                }
                order_replies_.note_reply(line, *reply_actor, cancellation);
                if (npc_vision_ready()) {
                    std::scoped_lock lock{npc_replies_mutex_};
                    if (npc_replies_.size() < 32) npc_replies_.push_back(
                        reply_actor->playthrough_id + "|" + reply_actor->origin_plugin + "|" + reply_actor->form_id);
                }
            }
            // VR shows this caption from its subtitle frame, so a cancelled or replaced turn never displays.
            bool hide_player_subtitle{};
            {
                std::scoped_lock lock{hide_subtitle_mutex_};
                hide_player_subtitle = hide_subtitle_turn_.generation().valid() &&
                    !hide_subtitle_turn_.is_cancelled() && hide_subtitle_turn_.same_owner(owner);
            }
            const auto caption = speech_.make_caption(line, *dialogue, cancellation, snapshot, combat_bark, conversation_holds_,
                                                      companion_start_by, {}, hide_player_subtitle);
            const bool social_reply=social_.track(line,caption);
            if (const auto* reader = std::get_if<protocol_native::Identity>(&dialogue->speaker);
                reader && snapshot->variant() == core::RuntimeVariant::flat) reading_.note_line(line, *reader, caption);
            speech_.deliver(line, *dialogue, snapshot, cancellation, caption, prefetch);
            if (!allow_followup||social_reply) return;
            if (const auto* actor = std::get_if<protocol_native::Identity>(&dialogue->speaker))
                rechat_.observe_speaker(line, *actor, snapshot, cancellation, caption, response_binding(line, cancellation, owner));
            return;
        }
        const auto* action = std::get_if<protocol_native::Action>(&line.payload);
        if (action == nullptr || !allow_followup) return;
        if(social_.owns_request(line.request_id))return;
        if (line.generation != snapshot->generation().value()) {
            return;
        }
        if (snapshot->variant()==core::RuntimeVariant::vr && (action->name=="wait_here" || action->name=="release_wait") &&
            (!configuration_.behavior.companion_orders || !client_.vr_order_ready(action->capability) ||
             !client_.vr_wait_ready() ||
             !order_replies_.claim(line,*action,cancellation))) return;
        // A Follow/Sit/Stop order applies only for the exact reply line it rode on, once, in a live turn.
        if (is_order_action(action->name) && snapshot->variant()==core::RuntimeVariant::vr &&
            (!configuration_.behavior.companion_orders || !client_.vr_order_ready(action->capability))) return;
        if (action->name == "end_order" && !action->reply_line_id.empty()) {
            // Wordless end_order may arrive without a preceding spoken dialogue line.
            order_replies_.note_wordless_reply(line.generation, line.request_id, line.turn_id,
                                               action->reply_line_id, action->actor, cancellation);
        }
        if (is_order_action(action->name) && !order_replies_.claim(line, *action, cancellation)) return;
        // A sale offer likewise applies only for the exact reply line it rode on, once: no box for a line never accepted.
        if (action->name == "barter" && !order_replies_.claim(line, *action, cancellation)) return;
        conversation_holds_.suspend(cancellation); // Release participants before any requested action is dispatched.
        if (action->name == "end_conversation" && action->capability == "action.end_conversation") {
            // A87-1: the lines before this action, its closing line among them, still play; later ones of this NPC do not.
            std::scoped_lock lock{ended_speakers_mutex_};
            if (!ended_turn_.same_owner(owner)) { ended_turn_ = owner; ended_speakers_.clear(); }
            if (ended_speakers_.size() < 16) ended_speakers_.push_back(actor_key(action->actor));
        }
        // Only the combat actions CombatDecideFirst may choose use the early lane; anything else waits as before.
        const bool early = line.before_reply && action->capability == "action." + action->name &&
            (action->name == "attack" || action->name == "surrender" || action->name == "consume" || action->name == "equip_item");
        actions_.enqueue(*action, snapshot, response_binding(line, cancellation, owner), early ? line.request_id : std::string{},
                         prefetch ? prefetch->action_received() : line.action_received.value_or(tasks::TaskLanes::Clock::now()));
    }

    // Continuations retain the same rollback owner without reading the latest selected actor.
    [[nodiscard]] ContextBinding response_binding(const protocol_native::Line& line,
                                                   core::CancellationToken cancellation, core::CancellationToken owner) {
        return {line.generation, line.context_sequence, cancellation, line.turn_id, {}, [this, owner] {
            invalidate_response(owner);
        }, owner};
    }

    [[nodiscard]] static protocol_native::Identity identity(const core::ActorSnapshot& actor) {
        return PlayerDialogue::identity(actor);
    }

    // Capture the co-save ID now, never by looking up a possibly recycled FF form at menu open.
    [[nodiscard]] std::optional<NpcEditorTarget> editor_identity(const context::TargetContext& selected) {
        const auto form = selected.identity().form().form_id();
        auto actor = identity(selected);
        if (!form || form == 0x14 || selected.generation() != cancellation_.token().generation() ||
            !runtime::social_id(actor.playthrough_id)) return {};
        if (core::runtime_form_id(form)) {
            actor.runtime_actor_id = core::runtime_actor_store().id_for(form);
            if (!core::parse_runtime_actor_id(actor.runtime_actor_id)) return {};
        } else if (!protocol_native::narrator_plugin_name(actor.origin_plugin)) return {};
        return NpcEditorTarget{cancellation_.token(), form, std::move(actor)};
    }

    [[nodiscard]] static protocol_native::Identity identity(const context::TargetContext& actor) {
        return PlayerDialogue::identity(actor);
    }

    [[nodiscard]] static std::string actor_key(const protocol_native::Identity& actor) {
        return PlayerDialogue::actor_key(actor);
    }

    [[nodiscard]] bool conversation_on_cooldown(
        const protocol_native::Identity& actor,
        core::SnapshotClock::time_point now) {
        return dialogue_.on_cooldown(actor_key(actor), now);
    }

    // Ends only SYNTH-owned dialogue state; vanilla Fallout dialogue remains untouched.
    void end_conversation(const protocol_native::Identity& actor) {
        const auto key = actor_key(actor);
        dialogue_.end_conversation(key, core::SnapshotClock::now() + std::chrono::seconds{
            configuration_.behavior.end_conversation_cooldown_seconds});
        activation_.forget(key);
        rechat_.forget(key);
        reading_.clear();
        if (companion_remark_ && companion_remark_->actor_key == key) cancel_companion_remark();
        // A87-1: it leaves the conversation now: its hold and its player-attention head turn end; others keep theirs.
        if (const auto form = confirm::detail::parse_form_id(actor.form_id)) {
            const runtime::RuntimeActorIdentity runtime_actor{*form, actor.origin_plugin, actor.playthrough_id};
            conversation_holds_.release(runtime_actor);
            attention_.release(runtime_actor);
            release_pre_reply_voice_hold(actor);
        }
    }

    void push_notification(std::string message) { notifications_.push(std::move(message)); }

    // Game-thread runtime capture before worker admission; see ObservedEventDelivery::enrich_selected_actor.
    [[nodiscard]] bool enrich_selected_actor(Snapshot& snapshot, const protocol_native::Identity& selected) {
        return observations_.enrich_selected_actor(snapshot, selected);
    }

    // Game thread (music.performance.v1): probe live performer_role without touching actors on workers.
    [[nodiscard]] std::optional<std::string> probe_performer_role_for_form(std::uint32_t form_id) const {
        if (!performer_role_probe_ || !client_.uses_music_performance_contract() || form_id == 0 || form_id == 0x14)
            return std::nullopt;
        return performer_role_probe_(form_id);
    }

    [[nodiscard]] std::optional<std::string> probe_performer_role(const protocol_native::Identity& actor) const {
        if (actor.form_id.size() != 10 || !actor.form_id.starts_with("0x")) return std::nullopt;
        std::uint32_t form{};
        const auto parsed = std::from_chars(actor.form_id.data() + 2, actor.form_id.data() + actor.form_id.size(), form, 16);
        if (parsed.ec != std::errc{} || parsed.ptr != actor.form_id.data() + actor.form_id.size()) return std::nullopt;
        return probe_performer_role_for_form(form);
    }

    runtime::GameThreadDispatcher& dispatcher_;
    const core::RuntimeVariant filler_variant_;
    config::Config configuration_;
    // Only the game thread admits portrait work, including while an earlier opening drains.
    std::weak_ptr<MenuPortraits<SynthClient::ContextReceipt>::Work> portrait_work_;
    std::unique_ptr<IHttpTransport> owned_transport_;
    IHttpTransport& transport_;
    SynthClient client_;
    // Read by game RPC handlers on the channel thread; declared before notify_channel_ so they outlive it.
    transport::GameStateProbe game_state_;
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR) && defined(SYNTH_FLAT_POSITION_FIXTURE) && SYNTH_FLAT_POSITION_FIXTURE == 1
    std::atomic_uint64_t snapshot_epoch_{};
    std::atomic_uint64_t snapshot_binding_{};
#endif
    // Whether character.spawn is registered on the bound game RPC channel (Create Character).
    std::atomic_bool rpc_spawn_offered_{false};
    AutomationOrders automation_orders_;
    NarratorCues narrator_cues_;
    std::atomic_bool rpc_reads_stopping_{false};
    // Optional wake-up channel (Server.WakeChannel). Declared after client_ so it stops first; it only signals
    // client_.wake_signal() and polling works unchanged without it.
    WinHttpNotifyTransport notify_transport_{configuration_.server.connect_timeout_ms};
    transport::NotifyChannel notify_channel_{notify_transport_, client_.wake_signal(),
        [this](std::string_view message) { push_notification(std::string{message}); }};
    core::CancellationSource cancellation_;
    mutable std::mutex recent_owner_mutex_;
    std::optional<core::CancellationSource> recent_owner_;
    // Game thread only. Only individually addressed, admitted player text and voice turns update this.
    std::optional<NpcEditorTarget> last_addressed_;
    std::atomic_size_t profileWrites_{};
    std::atomic_size_t globalsWrites_{}; // Must outlive network_ and its task captures.
    std::atomic_bool plugin_sync_in_flight_{false};
    std::atomic_bool plugin_sync_dirty_{false};
#if !defined(SYNTH_WITH_F4SEVR)
    std::shared_ptr<CommonEditor> commonEditor_;
#endif
    tasks::TaskLanes network_;
    protocol_native::PlayerMood player_mood_;
    tasks::TaskLanes control_{{tasks::LaneConfig{"control", 4, 4, 4}}, 1};
    // Borrows the client and network lane declared above; its sync tasks capture it and ~PluginSession joins the lane first.
    SpectatorSync spectator_{{client_, network_, cancellation_.token()}};
    std::atomic_bool terminal_{};
    // steady_clock ticks of the last runtime actor flush submission (pump_runtime_actors: at most one a second).
    std::atomic<std::chrono::steady_clock::rep> runtime_actor_submitted_{};
    std::atomic<std::uint64_t> rollback_checked_generation_{};
    // Game thread only: a Continue Speaking from the chat window, as (generation, target form id), until the window closes.
    std::optional<std::pair<std::uint64_t, std::uint32_t>> continue_pending_;
    bool player_in_combat_{}; // Game thread only, from observe_player_combat.
    std::atomic_bool runtime_paused_{};
    // Steady-clock tick count of the last pause start; read on resume to extend the bored clock.
    std::atomic<core::SnapshotClock::rep> runtime_paused_since_{};
    std::atomic_bool composing_{};
    // A bored-trigger ambient exchange is still playing or continuing; cleared once idle or when the player speaks.
    std::atomic_bool nearby_exchange_{};
    std::atomic_bool halting_{};
    std::atomic_size_t halt_requests_{};
    // Location catalog export and first-entry upserts: one worker of its own, so a slow catalog batch never waits in
    // front of, or behind, dialogue work. Joined by the destructor before the borrowed client is destroyed.
    tasks::TaskLanes locations_{{tasks::LaneConfig{std::string{LocationCatalogSync::lane}, 4, 0, 1}}, 1};
    LocationCatalogSync location_sync_{{client_, locations_, terminal_, cancellation_.token(),
                                        [this](std::string message) { push_notification(std::move(message)); }}};
    // Initialize SYNTH: the location export, then the missing voice samples. Game thread only.
    utilities::InitializeSynth initialize_;
    [[nodiscard]] std::pair<utilities::InitializeSynth::Port, utilities::InitializeSynth::Port> initialize_ports() {
        using Phase = voice::Progress::Phase;
        return {{[this] { (void)location_sync_.start_manual(); },
                 [this] { return location_sync_.manual_pending() || location_sync_.running(); },
                 [this] { (void)location_sync_.stop_manual(); }},
                {[this] { voice_samples_.request_all(); },
                 [this] {
                     const auto progress = voice_samples_.progress(cancellation_.token());
                     return progress.bulkPending || (progress.phase >= Phase::queued && progress.phase <= Phase::cancelling);
                 },
                 [this] { voice_samples_.cancel(); }}};
    }
    // Automatic item description reports: one worker of their own, one small request at a time.
    tasks::TaskLanes items_{{tasks::LaneConfig{std::string{ItemDescriptionSync::lane}, 2, 0, 1}}, 1};
    ItemDescriptionSync item_descriptions_{{client_, items_, terminal_, cancellation_.token()}};
    // Voice My Dialogue Choices (flat): its own worker, one small request at a time.
    tasks::TaskLanes menu_voice_lane_{{tasks::LaneConfig{std::string{PlayerMenuVoice::lane}, 2, 0, 1}}, 1};
    std::uint64_t menu_voice_lines_{};
    PlayerMenuVoice menu_voice_{{client_, menu_voice_lane_, terminal_, cancellation_.token(),
        [this](PlayerMenuVoice::Audio audio, std::uint64_t generation) {
            speech_.play_player_menu_line(std::move(audio), generation, dialogue_.background_turn(),
                                          "menu-voice-" + std::to_string(++menu_voice_lines_));
        }}};
    // Voice Silent Game Lines (flat): its own two workers, so the next line is prepared while one is still on its way.
    tasks::TaskLanes silent_line_lane_{{tasks::LaneConfig{std::string{SilentLineVoice::lane}, 4, 0, 1}}, 2};
    std::uint64_t silent_line_count_{};
    std::optional<core::CancellationSource> silent_line_clip_; // Ends one line without ending the player's turn.
    SilentLineVoice silent_lines_{{client_, silent_line_lane_, cancellation_.token(),
        [this](SilentLineVoice::Audio audio, const core::DialogueLine& line, std::uint64_t generation) {
            silent_line_clip_.emplace(dialogue_.background_turn());
            return speech_.play_silent_line(std::move(audio), line, generation, silent_line_clip_->token(),
                                            "silent-line-" + std::to_string(++silent_line_count_));
        },
        [this] { if (silent_line_clip_) silent_line_clip_->cancel(); },
        [this] { return speech_.playback_idle(); }}};
    ConversationHolds conversation_holds_;
    // A86-4: the NPC a player line was sent to, looking at the player until its reply starts. Any thread.
    PlayerAttention attention_;
    // A87-1: NPCs whose end_conversation arrived in the turn `ended_turn_` owns; their later lines there are dropped.
    std::mutex ended_speakers_mutex_;
    core::CancellationToken ended_turn_;
    std::vector<std::string> ended_speakers_;
    // Borrows configuration, client, network lane and the terminal flag; owns the confirmed control
    // selection and its pending revision. Its settings RPC captures it; ~PluginSession joins the
    // network lane first. Dialogue, request and activation callbacks read it per call.
    ServerControl server_control_{{configuration_, client_, network_, terminal_, cancellation_.token()}};
    // The single quest event buffer. Declared before both borrowers: context_ acknowledges journal
    // witnesses on its workers, and observations_ owns its scheduling, delivery and stop.
    QuestEventDelivery quest_events_;
    std::shared_ptr<diagnostics::ConversationTrace> trace_{std::make_shared<diagnostics::ConversationTrace>()};
    presentation::NotificationQueue notifications_;
    // Borrows configuration, client, control lane and trace declared above; ~PluginSession joins the
    // control lane, whose cancel tasks capture this owner, before members are destroyed. Also the
    // exact selected-target authority read by context publication, rechat and diary admission.
    PlayerDialogue dialogue_;
    // Borrows client, network lane, terminal flag and holds declared above; its callbacks capture this
    // session. ~PluginSession joins the network lane before members are destroyed, so every queued,
    // running, rejected or expired request task (and its response-count guard) is gone first.
    DialogueRequests requests_;
    // Declared after every borrowed dependency, so it is destroyed before them. ~PluginSession joins
    // network, then speech jobs, then control, then halts playback; the member destructor repeats
    // join/halt as idempotent no-ops. If a later member's constructor throws, that fallback alone
    // runs, before any pump could have queued a receipt drain on the still-live network lane. Captions
    // are built on the delivering worker with the holds passed per call; presentation validation runs
    // on the game thread and returns a result the session routes.
    SpeechDelivery speech_;
    AuthoredDubs dubs_;
    voice::SampleWorker voice_samples_;
    // Borrows configuration, client, network lane, response accounting, voice samples, quest
    // delivery, the terminal/pause flags and the save store. Its queued tasks (including profile
    // refresh) and the rollback closure in each ContextBinding capture it; ~PluginSession joins the
    // network lane first.
    ContextPublication context_;
    // Borrows client, network lane and response accounting declared above; private work joins the same
    // network and speech lanes before this owner is destroyed.
    PrivateNarrator narrator_;
    std::optional<std::uint64_t> private_voice_state_;
    // speech.name_targeting.v1: the voice turn that offered name candidates (submission), then the server's answer for
    // it (network worker) until the game thread takes it. Guarded by the mutex.
    struct SpeechRetarget final {
        core::CancellationToken turn;
        protocol_native::ControlSelection controls;
        protocol_native::Identity original;
        std::vector<protocol_native::Identity> candidates;
        protocol_native::Identity named;
        std::string transcript;
        std::vector<integration::PromptTarget> actors;
    };
    std::mutex speech_retarget_mutex_;
    std::optional<SpeechRetarget> speech_retarget_offer_;
    std::optional<SpeechRetarget> speech_retarget_;
    // Paces the private narrator's automatic cues for this session; game thread and note hook share it under the mutex.
    std::mutex narrator_triggers_mutex_;
    NarratorTriggers narrator_triggers_{std::chrono::seconds{configuration_.behavior.bored_event_seconds}, NarratorTriggers::Clock::now()};
    bool narrator_state_requested_{};
    std::uint64_t narrator_wakes_seen_{};
    std::uint64_t profile_wakes_seen_{};
    std::uint64_t object_npc_wakes_seen_{};
    std::uint64_t plugin_sync_wakes_seen_{};
    bool plugin_sync_started_{false};
    // Borrows client, network lane, context publication and the terminal/pause flags declared above. Its network tasks
    // capture it and its callbacks capture this session; ~PluginSession joins the network lane first.
    ReadableNotes notes_{{client_, network_, terminal_, runtime_paused_, cancellation_.token(),
        [this](const Snapshot& snapshot, const std::optional<protocol_native::Identity>& target,
               const protocol_native::ControlSelection& controls, core::CancellationToken token) {
            return publish_snapshot(snapshot, target, std::move(token), nullptr, {}, {}, {}, controls);
        },
        [this](std::uint64_t generation, const core::CancellationToken& token) { context_.note_heard_receipt(generation, token); },
        [this](const core::RuntimeSnapshot& snapshot, const integration::PromptTarget& target) {
            return dialogue_.selected_target(snapshot, false, &target).has_value();
        },
        [this](std::string message) { push_notification(std::move(message)); }}};
    // Borrows client, network lane, context publication and the terminal flag. Its network task captures it and its
    // callbacks capture this session; ~PluginSession joins the network lane first.
    HypnosisCommand hypnosis_{{client_, network_, terminal_, cancellation_.token(),
        [this](const Snapshot& snapshot, core::CancellationToken token) { return publish_snapshot(snapshot, std::nullopt, std::move(token)); },
        [this](std::string message) { push_notification(std::move(message)); }}};
    // Borrows client, network lane and the terminal flag. Its network tasks capture it; ~PluginSession joins the network lane
    // first. PlayerDialogue asks it for the aimed object NPC (route set in the constructor body, once every member exists).
    ObjectNpcs object_npcs_{{client_, network_, terminal_, cancellation_.token(),
        [this](std::string message) { push_notification(std::move(message)); },
#if !defined(SYNTH_WITH_F4SEVR)
        &core::object_npc_store()
#else
        nullptr
#endif
    }};
    // Borrows client, network lane and the terminal flag. Its network task captures it; ~PluginSession joins the network lane
    // first.
    NamedPlaceCommand named_places_{{client_, network_, terminal_, cancellation_.token(),
        [this](std::string message) { push_notification(std::move(message)); }}};
    // The Utilities Custom Location card. Same borrowing and lifetime as named_places_.
    utilities::CustomLocation custom_location_{{client_, network_, terminal_, cancellation_.token()}};
    // Borrows configuration, client, network lane, response accounting, context publication and the
    // terminal flag. Its network tasks and progress bindings capture it and its callbacks capture this
    // session; ~PluginSession joins the network lane first. Native visits run only in its game-thread
    // pump and in the action queue's release hook, never from a worker.
    SocialTaskExecution social_;
    // Borrows configuration, client, network lane, dispatcher, dialogue, context and the terminal
    // flag. Its network tasks capture it and its callbacks capture this session; ~PluginSession joins
    // the network lane first. Dispatcher tasks never capture it.
    ActionExecution actions_;
    OrderReplyBinding order_replies_;
    // Borrows configuration, client, network lane, response accounting, speech, context, social
    // tasks, the action queue (for the action-then-rechat gates), dialogue, holds, trace and the
    // terminal/pause flags. Its network tasks capture it and its callbacks capture this session;
    // ~PluginSession joins the network lane first. Speculative media jobs on the speech lane capture
    // only the copied line and shared prefetch.
    RechatContinuation rechat_;
    // Borrows configuration, client, network lane, context, quest delivery and the
    // terminal/pause flags. Its busy, turn and notification callbacks capture this session; busy reads dialogue,
    // response, action and speech state on the game thread. Its network tasks capture it, and
    // ~PluginSession joins the network lane first, so no task outlives it.
    ObservedEventDelivery observations_;
    // Borrows configuration, client, network lane, response accounting, context, dialogue, observed
    // events (selected-actor enrichment) and the terminal/pause/composing flags.
    // Its ambient-mode and line callbacks capture this session. Its network tasks capture it, and
    // ~PluginSession joins the network lane first, so no task outlives it.
    ActivationTriggers activation_;
    // Borrows configuration, client, network lane, context and the terminal/pause/halting flags; owns
    // the diary task counter, pending diary and automatic rest queue. Its network tasks capture it,
    // and ~PluginSession joins the network lane first, so no task or counter guard outlives it.
    DiaryRequests diary_;
    // Declared last: borrows configuration, client, network lane, response accounting, context,
    // dialogue, observed events and the terminal/pause/halting flags; owns the visual task counter.
    // Its line callback captures this session. Its network task captures it, and ~PluginSession
    // joins the network lane first, so no task or counter guard outlives it.
    VisualCapture vision_;
    // Game thread: the locations this session has tried for a background place look.
    PerformerRoleProbe performer_role_probe_;
    PlaceVision places_;
    // Game thread: the NPCs this session has tried for a background look.
    NpcVision npcs_;
    // Game thread: whose view may be pictured next, and whose was sent last.
    NpcView views_;
    std::uint32_t viewed_{};
    // Who replied since the last background snapshot; filled on the network lane, drained on the game thread.
    std::mutex npc_replies_mutex_;
    std::vector<std::string> npc_replies_;
    std::mutex hide_subtitle_mutex_;
    core::CancellationToken hide_subtitle_turn_;
    std::atomic_bool ack_flush_queued_{false};
    void log_auto_portraits_gate_once(std::string_view reason) {
        if (auto_portraits_gate_logged_ == reason) return;
        auto_portraits_gate_logged_ = std::string{reason};
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
        REX::INFO("SYNTH AutoPortraits: gated off ({})", reason);
#endif
    }

    void rotate_recent_owner(bool recreate) noexcept {
        std::scoped_lock lock{recent_owner_mutex_};
        if (recent_owner_) recent_owner_->cancel();
        recent_owner_.reset();
        if (recreate && !terminal_.load(std::memory_order_acquire) &&
            !halting_.load(std::memory_order_acquire) && !cancellation_.is_cancelled()) {
            try {
                recent_owner_.emplace(cancellation_.token());
            } catch (...) {}
        }
    }

    // Network thread (activation completed): confirm the newly managed NPC's portrait status with the server
    // and route the confirmed result through the game-thread apply queue ordered per actor and generation.
    void on_npc_activated(const protocol_native::Identity& actor) {
        if (!portraits_.enabled() || !client_.isolated_portrait_ready() ||
            terminal_.load(std::memory_order_acquire) || halting_.load(std::memory_order_acquire) ||
            actor.playthrough_id.empty() || actor.origin_plugin.empty() || actor.form_id.empty()) {
            return;
        }
        const auto form = confirm::detail::parse_form_id(actor.form_id);
        if (!form || *form == 0 || *form == 0x14 || core::runtime_form_id(*form)) {
            return;
        }
        const auto key = AutoPortraits::actor_key(actor.playthrough_id, actor.origin_plugin, *form);
        const auto playthrough = actor.playthrough_id;
        const auto plugin = actor.origin_plugin;
        const auto display_name = actor.display_name;
        const auto form_id = *form;
        const auto generation = cancellation_.token().generation().value();
        const auto seq = portrait_op_seq_.fetch_add(1, std::memory_order_acq_rel) + 1;
        const auto deadline = tasks::TaskLanes::Clock::now() + std::chrono::seconds{8};
        (void)network_.try_submit("network", tasks::TaskClass::background, deadline, cancellation_.token(),
            [this, key, playthrough, plugin, display_name, form_id, generation, seq, deadline](const core::CancellationToken& cancel) {
                const auto stopped = [&] {
                    return cancel.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
                           halting_.load(std::memory_order_acquire) ||
                           tasks::TaskLanes::Clock::now() >= deadline;
                };
                if (stopped()) return;
                try {
                    int http_status = 0;
                    const auto status = client_.query_npc_portrait_status(
                        playthrough, form_id, plugin, stopped, &http_status);
                    if (stopped() || !status) return;
                    PortraitUpdate update{
                        PortraitUpdate::Kind::status,
                        generation,
                        seq,
                        key,
                        display_name,
                        form_id,
                        false,
                        false,
                        {},
                        status->has_portrait,
                        status->image_id,
                        status->refresh,
                        status->registered,
                    };
                    queue_portrait_update(std::move(update));
                } catch (const std::exception& error) {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                    REX::WARN("SYNTH AutoPortraits: activation status exception for {} (ref={:08X}): {}",
                        display_name.empty() ? key : display_name, form_id, error.what());
#else
                    (void)error;
#endif
                }
            });
    }

    struct PortraitUpdate final {
        enum class Kind : std::uint8_t { capture, status };
        Kind kind{Kind::capture};
        std::uint64_t generation{};
        std::uint64_t seq{};
        std::string key;
        std::string actor_name;
        std::uint32_t form{};
        bool refresh{};
        bool is_automatic{};
        VisualCapture::PortraitResult capture_result{};
        bool status_has_portrait{};
        std::string status_image_id;
        bool status_refresh{};
        bool status_registered{};
    };

    void queue_portrait_update(PortraitUpdate update) {
        std::scoped_lock lock{portrait_completions_mutex_};
        portrait_completions_.push_back(std::move(update));
    }

    void sync_portrait_session(std::uint64_t generation) noexcept {
        const auto& current = client_.runtime_session_id();
        if (portrait_applied_session_ != current || portrait_applied_generation_ != generation) {
            portrait_applied_session_ = current;
            portrait_applied_generation_ = generation;
            portrait_applied_seq_.clear();
            observe_portrait_check_.reset();
            observe_portrait_check_seq_ = 0;
            portraits_.set_session(current);
        }
    }

    // Game thread: apply status checks and committed /itt.php portrait outcomes in per-actor sequence order.
    void drain_portrait_completions(std::uint64_t generation, core::SnapshotClock::time_point now) noexcept {
        sync_portrait_session(generation);
        std::deque<PortraitUpdate> ready;
        {
            std::scoped_lock lock{portrait_completions_mutex_};
            ready.swap(portrait_completions_);
        }
        const bool session_current = !terminal_.load(std::memory_order_acquire) &&
                                     !halting_.load(std::memory_order_acquire) &&
                                     !cancellation_.is_cancelled();
        for (auto& item : ready) {
            if (item.kind == PortraitUpdate::Kind::capture && item.is_automatic) {
                auto_portrait_inflight_ = false;
            }
            if (!session_current || item.generation != generation) continue;
            const auto norm = AutoPortraits::normalize_key(item.key);
            const auto applied = portrait_applied_seq_.find(norm);
            const bool stale_for_actor = applied != portrait_applied_seq_.end() && item.seq < applied->second;

            if (item.kind == PortraitUpdate::Kind::status) {
                if (stale_for_actor) continue;
                portrait_applied_seq_[norm] = item.seq;
                portraits_.on_status_confirmed(
                    norm, client_.runtime_session_id(), item.status_has_portrait, item.status_image_id,
                    item.status_refresh, item.status_registered, now);
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                REX::INFO("SYNTH AutoPortraits: activation status applied for {} (ref={:08X} has_portrait={} image={} registered={})",
                    item.actor_name.empty() ? norm : item.actor_name, item.form, item.status_has_portrait,
                    item.status_image_id, item.status_registered);
#endif
                continue;
            }

            const auto& result = item.capture_result;
            if (result.succeeded) {
                if (!result.media_id.empty()) {
                    if (!stale_for_actor) {
                        portrait_applied_seq_[norm] = item.seq;
                    }
                    if (item.is_automatic) {
                        portraits_.finish_render(norm, true, result.media_id, now, false, item.refresh);
                    } else {
                        portraits_.on_managed(norm, client_.runtime_session_id(), result.media_id, now);
                    }
                    if (stale_for_actor) {
                        portraits_.recheck_after_kept(norm, now);
                    }
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                    REX::INFO("SYNTH AutoPortraits: committed headshot for {} (ref={:08X} media={} kept={} stale_recheck={})",
                        item.actor_name.empty() ? norm : item.actor_name,
                        item.form, result.media_id, result.kept, stale_for_actor);
#endif
                } else if (result.kept) {
                    if (!stale_for_actor) {
                        portrait_applied_seq_[norm] = item.seq;
                    }
                    portraits_.recheck_after_kept(norm, now);
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                    REX::INFO("SYNTH AutoPortraits: server kept existing portrait for {} (ref={:08X}); scheduled status read",
                        item.actor_name.empty() ? norm : item.actor_name, item.form);
#endif
                } else if (item.is_automatic) {
                    portraits_.finish_render(norm, false, {}, now, false, item.refresh);
                }
            } else if (item.is_automatic) {
                portraits_.finish_render(norm, false, {}, now, result.cancelled, item.refresh);
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                REX::WARN("SYNTH AutoPortraits: commit failed for {} (ref={:08X} cancelled={} refresh={})",
                    item.actor_name.empty() ? norm : item.actor_name,
                    item.form, result.cancelled, item.refresh);
#endif
            }
        }
    }

    // Game-thread Afterglow pump for automatic NPC portraits (never takes raw window screenshots).
    void pump_auto_portrait(std::uint64_t generation, runtime::IFalloutRuntime& runtime) noexcept {
        const auto now = core::SnapshotClock::now();
        drain_portrait_completions(generation, now);
        if (!auto_portrait_pending_) return;
        const auto abort = [&](bool succeeded = false, const char* reason = "", bool retry_without_penalty = false,
                               std::string uploaded_media_id = {}) {
            const auto key = auto_portrait_pending_->key;
            const auto name = auto_portrait_pending_->actor_name;
            const auto form = auto_portrait_pending_->actor.form;
            const bool was_refresh = auto_portrait_pending_->refresh;
            const auto* detail = auto_isolated_portrait_.last_poll_detail();
            const auto polls = auto_isolated_portrait_.poll_count();
            const auto elapsed_ms = auto_isolated_portrait_.last_elapsed_ms();
            const auto req_gen = auto_isolated_portrait_.last_request_generation();
            const auto cur_gen = auto_isolated_portrait_.last_observed_generation();
            auto_isolated_portrait_.reset();
            auto_portrait_pending_.reset();
            portraits_.finish_render(key, succeeded, std::move(uploaded_media_id), now, retry_without_penalty, was_refresh);
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
            if (succeeded) {
                REX::INFO("SYNTH AutoPortraits: uploaded isolated headshot for {} (ref={:08X} polls={} elapsed_ms={})",
                    name, form, polls, elapsed_ms);
            } else if (reason && *reason) {
                REX::WARN("SYNTH AutoPortraits: aborted Afterglow headshot for {} (ref={:08X} reason={} detail={} polls={} elapsed_ms={} req_gen={} cur_gen={} refresh={})",
                    name, form, reason, detail, polls, elapsed_ms, req_gen, cur_gen, was_refresh);
            }
#else
            (void)name;
            (void)form;
            (void)reason;
            (void)detail;
            (void)polls;
            (void)elapsed_ms;
            (void)req_gen;
            (void)cur_gen;
#endif
        };
        if (terminal_.load(std::memory_order_acquire) || halting_.load(std::memory_order_acquire) ||
            auto_portrait_pending_->generation != generation) {
            abort(false, "interrupted", false);
            return;
        }
        // Wait cleanly while a menu or runtime pause is active (do not abort or advance deadline);
        // Afterglow's MenuOpenCloseEvent sink may invalidate its generation if an engine menu opened,
        // in which case resuming yields afterglow_stale and retries promptly without penalty.
        if (menu_open_.load(std::memory_order_acquire) || runtime_paused_.load(std::memory_order_acquire)) {
            if (!auto_portrait_pending_->paused_since) {
                auto_portrait_pending_->paused_since = now;
            }
            return;
        }
        if (auto_portrait_pending_->paused_since) {
            const auto paused_span = now - *auto_portrait_pending_->paused_since;
            if (paused_span > core::SnapshotClock::duration::zero()) {
                auto_portrait_pending_->deadline += paused_span;
                auto_isolated_portrait_.extend_deadline(paused_span);
            }
            auto_portrait_pending_->paused_since.reset();
        }
        if (now >= auto_portrait_pending_->deadline) {
            abort(false, "timeout", false);
            return;
        }
        try {
            if (!auto_portrait_pending_->encoded.valid()) {
                media_capture::CapturedPixels pixels;
                const auto state = auto_isolated_portrait_.poll_batch(pixels);
                if (state == IsolatedPortrait::State::pending) return;
                if (state != IsolatedPortrait::State::ready) {
                    const bool stale = state == IsolatedPortrait::State::stale;
                    abort(false, stale ? "afterglow_stale" : "afterglow_failed", stale);
                    return;
                }
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                REX::INFO("SYNTH AutoPortraits: Afterglow render ready for {} (ref={:08X} polls={} elapsed_ms={}), encoding...",
                    auto_portrait_pending_->actor_name, auto_portrait_pending_->actor.form,
                    auto_isolated_portrait_.poll_count(), auto_isolated_portrait_.last_elapsed_ms());
#endif
                auto_portrait_pending_->encoded = encode_isolated_portrait(
                    std::move(pixels), dialogue_.background_turn(), auto_portrait_pending_->deadline);
                if (!auto_portrait_pending_->encoded.valid()) abort(false, "encode_queue_rejected", false);
                return;
            }
            if (auto_portrait_pending_->encoded.wait_for(std::chrono::seconds{0}) != std::future_status::ready) return;
            if (vision_.active()) return;
            auto image = auto_portrait_pending_->encoded.get();
            if (!image) {
                abort(false, "encode_empty", false);
                return;
            }
            if (!auto_isolated_portrait_.current()) {
                abort(false, "stale_after_encode", true);
                return;
            }
            if (terminal_.load(std::memory_order_acquire) || halting_.load(std::memory_order_acquire) ||
                cancellation_.is_cancelled() || !client_.isolated_portrait_ready()) {
                abort(false, "isolated_render_not_ready", false);
                return;
            }
            auto snapshot = runtime.capture_snapshot(now);
            if (!snapshot || snapshot->generation().value() != generation) snapshot = auto_portrait_pending_->snapshot;
            const auto& target_actor = auto_portrait_pending_->actor;
            std::optional<protocol_native::Identity> subject;
            if (snapshot) {
                for (const auto& actor : snapshot->actors()) {
                    if (actor.form_id() == target_actor.form && actor.origin_plugin() == target_actor.plugin) {
                        subject = identity(actor);
                        break;
                    }
                }
            }
            bool submitted{};
            const auto key = auto_portrait_pending_->key;
            const auto name = auto_portrait_pending_->actor_name;
            const auto form = auto_portrait_pending_->actor.form;
            const bool was_refresh = auto_portrait_pending_->refresh;
            if (subject) {
                const auto seq = portrait_op_seq_.fetch_add(1, std::memory_order_acq_rel) + 1;
                VisualCapture::IsolatedFrame frame;
                frame.image = std::move(image);
                frame.current = [this] { return auto_isolated_portrait_.current(); };
                submitted = vision_.submit(std::move(snapshot), "npc_portrait",
                    [&subject](const core::RuntimeSnapshot&) { return subject; },
                    [](std::string) { return core::CancellationToken{}; },
                    dialogue_.background_turn(), nullptr, std::move(frame), !was_refresh,
                    [this, generation, seq, key, name, form, was_refresh](VisualCapture::PortraitResult result) {
                        queue_portrait_update(PortraitUpdate{
                            PortraitUpdate::Kind::capture, generation, seq, key, name, form, was_refresh, true,
                            std::move(result)});
                    });
            }
            if (submitted) {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
                REX::INFO("SYNTH AutoPortraits: submitted isolated headshot for {} (ref={:08X} polls={} elapsed_ms={} refresh={})",
                    name, form, auto_isolated_portrait_.poll_count(), auto_isolated_portrait_.last_elapsed_ms(), was_refresh);
#endif
                auto_isolated_portrait_.reset();
                auto_portrait_pending_.reset();
                auto_portrait_inflight_ = true;
                return;
            }
            abort(false, subject ? "upload_submit_rejected" : "subject_left_snapshot", false);
        } catch (...) {
            abort(false, "exception", false);
        }
    }

    static constexpr auto filler_actor_cooldown = std::chrono::seconds{30};

    [[nodiscard]] bool filler_admissible(const protocol_native::ControlSelection& controls,
                                         const std::string& key,
                                         core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        if (!FillerAdmission::available(filler_variant_) || configuration_.audio.voice_volume_percent == 0)
            return false;
        const bool spoken_mode = controls.mode == "STANDARD" || controls.mode == "WHISPER" ||
                                 controls.mode == "CLOSE" || controls.mode == "SHOUT";
        if (!spoken_mode || controls.audience != protocol_native::AudienceIntent::normal) return false;
        std::scoped_lock lock{filler_cooldown_mutex_};
        std::erase_if(filler_actor_cooldowns_, [now](const auto& entry) { return entry.second <= now; });
        return !filler_actor_cooldowns_.contains(key);
    }

    void note_filler_actor(const std::string& key,
                           core::SnapshotClock::time_point now = core::SnapshotClock::now()) {
        std::scoped_lock lock{filler_cooldown_mutex_};
        filler_actor_cooldowns_[key] = now + filler_actor_cooldown;
    }

    void arm_pre_reply_voice_hold(const protocol_native::Identity& actor,
                                  VoiceMuteHold::Clock::time_point now = VoiceMuteHold::Clock::now()) {
        const auto form = confirm::detail::parse_form_id(actor.form_id);
        if (!form || *form == 0 || *form == 0x14 || actor.origin_plugin.empty() || actor.playthrough_id.empty()) return;
        std::scoped_lock lock{pre_reply_voice_hold_mutex_};
        // Release any previous NPC's pre-reply hold when the player addresses a different NPC.
        pre_reply_voice_hold_.clear();
        pre_reply_voice_hold_.holdForReply({*form, actor.origin_plugin, actor.playthrough_id}, now);
    }

    void release_pre_reply_voice_hold(const protocol_native::Identity& actor) noexcept {
        const auto form = confirm::detail::parse_form_id(actor.form_id);
        if (!form) return;
        std::scoped_lock lock{pre_reply_voice_hold_mutex_};
        pre_reply_voice_hold_.release({*form, actor.origin_plugin, actor.playthrough_id});
    }

    void clear_pre_reply_voice_holds() noexcept {
        std::scoped_lock lock{pre_reply_voice_hold_mutex_};
        pre_reply_voice_hold_.clear();
    }

    AutoPortraits portraits_;
    struct PendingAutoPortrait final {
        std::string key;
        std::string actor_name;
        AutoPortraits::Actor actor;
        Snapshot snapshot;
        std::uint64_t generation{};
        core::SnapshotClock::time_point deadline{};
        bool refresh{};
        std::optional<core::SnapshotClock::time_point> paused_since{};
        std::future<std::shared_ptr<const media_capture::CapturedImage>> encoded;
    };
    IsolatedPortrait auto_isolated_portrait_;
    std::optional<PendingAutoPortrait> auto_portrait_pending_;
    bool auto_portrait_inflight_{};
    std::atomic<std::uint64_t> portrait_op_seq_{0};
    std::string portrait_applied_session_;
    std::uint64_t portrait_applied_generation_{0};
    std::unordered_map<std::string, std::uint64_t> portrait_applied_seq_;
    std::shared_ptr<AutoPortraits::Check> observe_portrait_check_;
    std::uint64_t observe_portrait_check_seq_{0};
    std::mutex portrait_completions_mutex_;
    std::deque<PortraitUpdate> portrait_completions_;
    std::string auto_portraits_gate_logged_;
    bool looks_menu_was_open_{};
    bool line_sent_while_composing_{};
    std::string next_speech_mode_;
    std::mutex filler_cooldown_mutex_;
    std::unordered_map<std::string, core::SnapshotClock::time_point> filler_actor_cooldowns_;
    std::mutex pre_reply_voice_hold_mutex_;
    VoiceMuteHold pre_reply_voice_hold_;
    std::atomic_bool player_portrait_probing_{};
    std::atomic_bool player_portrait_needed_{};
    core::SnapshotClock::time_point player_portrait_next_probe_{};
    int player_portrait_failures_{};
    core::SnapshotClock::time_point player_portrait_backoff_until_{};
    std::string player_portrait_last_unready_reason_;
    core::SnapshotClock::time_point player_portrait_next_unready_log_{};
    // Game thread: whether a game menu (the Pip-Boy included) was open last frame; Use PipVision never captures then.
    std::atomic_bool menu_open_{};
    // Game-thread-only postcombat remark: a child of the turn token, so input and load cancel it too.
    struct CompanionRemark final {
        CompanionRemark(const core::CancellationToken& turn, std::string key, std::uint32_t form)
            : source{turn}, actor_key{std::move(key)}, form_id{form} {}
        core::CancellationSource source;
        std::string actor_key;
        std::uint32_t form_id{};
        std::vector<core::CombatParticipant> participants;
    };
    std::optional<CompanionRemark> companion_remark_;
    // Network thread arms it, the game thread consumes it; its own leaf mutex.
    ReadingContinuation reading_;
    core::CompanionCommentQuiet companion_quiet_;
};

}  // namespace synth::client
