#pragma once

#include "audio/dialogue_audio.hpp"
#include "audio/native_playback.hpp"
#include "audio/wave_silence.hpp"
#include "client/actor_locks.hpp"
#include "client/conversation_holds.hpp"
#include "client/mouth_busy.hpp"
#include "client/rechat_prefetch.hpp"
#include "client/speech_facing_binding.hpp"
#include "client/speech_receipts.hpp"
#include "client/wire_identity.hpp"
#include "client/synth_client.hpp"
#include "features/speech/FillerAdmission.h"
#include "features/speech/LineTiming.h"
#include "core/config.hpp"
#include "core/conversation_trace.hpp"
#include "media_fetch/media_fetch.hpp"
#include "presentation/dialogue_presentation.hpp"
#include "fallout/fallout_runtime.hpp"
#include "core/task_lanes.hpp"

#include <algorithm>
#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstddef>
#include <cstdint>
#include <cstdio>
#include <cstring>
#include <deque>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <ranges>
#include <set>
#include <stdexcept>
#include <string>
#include <thread>
#include <utility>
#include <variant>
#include <vector>

namespace synth::client {

// Owns ordered speech delivery for one session: the single-worker FIFO speech lane and its activity
// count, TTS/media preparation, native playback, captions with their scene admission and copied
// presentation validation, the active spatial frame and the bounded receipt outbox. Native work runs
// only through the IFalloutRuntime passed to game-thread methods; the session supplies the shared
// conversation holds and its pause/composing gate per call and routes a rejected presentation.
// Borrowed dependencies (client, network lane, terminal flag) outlive this object; the session's
// network lane is joined before destruction.
class SpeechDelivery final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Notify = std::function<void(std::string)>;
    using TerminalHook = std::function<void(presentation::DialogueDelivery, bool)>;
    using HeardReceipt = client::HeardReceipt;

    // Resolved Item NPC speaker placement for caption admission, Recent Context, and 3D spatial audio.
    struct ObjectSpeakerLocation final {
        std::uint32_t speaker_form_id{};   // Original plugin FormID (server identity)
        std::uint32_t location_form_id{};  // Current world reference FormID (original or moved 0xFF); 0 while carried
        core::Vec3 position{};             // World ref position, or player position while carried
        bool carried{};
        bool is_object{true};
    };
    using ObjectSpeakerResolver = std::function<std::optional<ObjectSpeakerLocation>(
        const core::RuntimeSnapshot&, const protocol_native::Identity&)>;
    using ObjectLineEndedHook = std::function<void(std::uint32_t)>;

    struct CaptionAdmissionResult final {
        std::shared_ptr<presentation::SceneAdmission> admission;
        bool recent_npc{};
        bool is_object_speaker{};
        std::uint32_t object_speaker_form_id{};
    };

    void set_object_speaker_resolver(ObjectSpeakerResolver resolver) {
        std::scoped_lock lock{resolver_mutex_};
        object_speaker_resolver_ = std::move(resolver);
    }

    void set_object_line_ended_hook(ObjectLineEndedHook hook) {
        std::scoped_lock lock{resolver_mutex_};
        object_line_ended_hook_ = std::move(hook);
    }

    // Resolves an Item NPC speaker against the live resolver first (handling carried inventory items, moved 0xFF
    // dropped items, and all world object kinds), then falls back to exact plugin-ref matches in the snapshot.
    [[nodiscard]] static std::optional<ObjectSpeakerLocation> resolve_object_speaker(
        const core::RuntimeSnapshot& snapshot, const protocol_native::Identity& actor,
        const ObjectSpeakerResolver& resolver = {}) {
        if (resolver) {
            if (auto resolved = resolver(snapshot, actor)) return resolved;
        }
        if (actor.playthrough_id != snapshot.player().playthrough_id()) return std::nullopt;
        const auto key = wire_actor_key(actor);
        for (const auto& item : snapshot.nearby_items()) {
            if (!item.reference_origin_plugin) continue;
            char form_id[11]{};
            std::snprintf(form_id, sizeof(form_id), "0x%08X", item.reference_id);
            if (key == wire_actor_key({form_id, *item.reference_origin_plugin, actor.playthrough_id, {}})) {
                return ObjectSpeakerLocation{item.reference_id, item.reference_id, item.position, item.held, true};
            }
        }
        for (const auto& poi : snapshot.points_of_interest()) {
            if (!poi.reference_origin_plugin || poi.kind == "door" || poi.kind == "map_marker") continue;
            char form_id[11]{};
            std::snprintf(form_id, sizeof(form_id), "0x%08X", poi.reference_id);
            if (key == wire_actor_key({form_id, *poi.reference_origin_plugin, actor.playthrough_id, {}})) {
                return ObjectSpeakerLocation{poi.reference_id, poi.reference_id, poi.position, false, true};
            }
        }
        return std::nullopt;
    }

    // Engine-free caption admission and Recent Context eligibility for actors and Item NPCs (placed, moved 0xFF, carried).
    [[nodiscard]] static CaptionAdmissionResult build_caption_admission(
        const protocol_native::Dialogue& dialogue, const core::CancellationToken& cancellation,
        const Snapshot& snapshot, bool combat_bark, bool has_private_terminal,
        std::optional<core::SnapshotClock::time_point> companion_start_by,
        const ObjectSpeakerResolver& resolver = {}) {
        auto admission = std::make_shared<presentation::SceneAdmission>();
        admission->original = snapshot;
        bool is_object_speaker{};
        std::uint32_t object_speaker_form_id{};
        const auto retain = [&](const protocol_native::Identity& actor, bool is_speaker) {
            if (!snapshot) { admission->rejected.store(true); return; }
            const auto key = wire_actor_key(actor);
            if (key == wire_actor_key(wire_identity(snapshot->player()))) return;
            const auto found = std::ranges::find_if(snapshot->actors(), [&](const auto& value) {
                return wire_actor_key(wire_identity(value)) == key;
            });
            if (found == snapshot->actors().end()) {
                // Item NPC (npc.object.v1): admit placed world objects, moved 0xFF dropped items, and carried items.
                // No RE::Actor is retained, so face animation, gestures, drunk state, and actor facing stay skipped.
                if (const auto resolved = resolve_object_speaker(*snapshot, actor, resolver)) {
                    if (is_speaker) {
                        is_object_speaker = true;
                        object_speaker_form_id = resolved->speaker_form_id;
                    }
                    return;
                }
                admission->rejected.store(true);
                return;
            }
            admission->actors.push_back({cancellation, found->form_id(), found->base_form_id(), found->origin_plugin(),
                found->base_origin_plugin(), found->playthrough_id(), found->name(), true});
        };
        if (const auto* actor = std::get_if<protocol_native::Identity>(&dialogue.speaker)) {
            retain(*actor, true);
            if (!admission->actors.empty())
                admission->speaker_form_id = admission->actors.front().form_id;
            if (combat_bark && !admission->actors.empty())
                admission->combat_speaker_form_id = admission->actors.front().form_id;
            if (companion_start_by) {
                if (admission->actors.empty()) admission->rejected.store(true);
                else admission->companion_speaker_form_id = admission->actors.front().form_id;
                admission->start_by = companion_start_by;
            }
        }
        // Retained NPC speakers AND present Item NPC speakers qualify for Recent Context (`Name: text`).
        // A listener alone cannot turn narration into public chat.
        const bool recent_npc = !has_private_terminal &&
                                std::holds_alternative<protocol_native::Identity>(dialogue.speaker) &&
                                (!admission->actors.empty() || is_object_speaker);
        if (dialogue.listener) retain(*dialogue.listener, false);
        return CaptionAdmissionResult{std::move(admission), recent_npc, is_object_speaker, object_speaker_form_id};
    }

    // Builds the RuntimeSpeechOwner for a 3D-spatialized Item NPC line (world ref or carried on player).
    [[nodiscard]] static std::optional<runtime::RuntimeSpeechOwner> build_object_speech_owner(
        const protocol_native::Line& line, const protocol_native::Dialogue& dialogue,
        const protocol_native::Identity& actor, const ObjectSpeakerLocation& location,
        const core::CancellationToken& cancellation) {
        if (!dialogue.speech || location.speaker_form_id == 0 || actor.origin_plugin.empty() ||
            actor.playthrough_id.empty()) return std::nullopt;
        runtime::RuntimeSpeechOwner owner{
            line.generation, line.request_id, line.turn_id, dialogue.speech->utterance_id,
            {location.speaker_form_id, actor.origin_plugin, actor.playthrough_id}, cancellation};
        owner.object_speaker = true;
        owner.object_location_form_id = location.carried ? 0U : location.location_form_id;
        owner.object_carried = location.carried;
        return owner;
    }

    struct Dependencies final {
        SynthClient& client;
        // Receipts keep background admission on the session's network lane, never the control lane.
        tasks::TaskLanes& network;
        core::CancellationToken session;
        const std::atomic_bool& terminal;
        std::shared_ptr<diagnostics::ConversationTrace> trace;
        Notify notify;
        HeardReceipt heard_receipt{};
    };

    SpeechDelivery(const config::Config& configuration, Dependencies dependencies)
        : audio_{configuration.audio},
          interior_distance_{configuration.activation.interior_distance},
          exterior_distance_{configuration.activation.exterior_distance},
          client_{dependencies.client},
          network_{dependencies.network},
          session_{std::move(dependencies.session)},
          terminal_{dependencies.terminal},
          trace_{std::move(dependencies.trace)},
          notify_{std::move(dependencies.notify)},
          heard_receipt_{std::move(dependencies.heard_receipt)} {
        if (!trace_ || !notify_) throw std::invalid_argument{"speech delivery requires trace and notification sinks"};
    }

    SpeechDelivery(const SpeechDelivery&) = delete;
    SpeechDelivery& operator=(const SpeechDelivery&) = delete;

    // Fallback only: the owning session normally joins the lane and halts playback in its own
    // destructor order. Both operations are idempotent, so repeating them here is a no-op; when the
    // session never got that far (a later member threw) this still joins the worker before any
    // member a task can touch is destroyed. The borrowed network lane may still hold a receipt drain
    // that captures this object, so the owner must join it before this destructor runs.
    ~SpeechDelivery() {
        join_jobs();
        halt_playback();
    }

    // Narrow operations: the session interleaves these with its other owners, so none groups them.
    [[nodiscard]] std::size_t discard_cancelled_jobs() noexcept { return speech_.discard_cancelled(); }
    [[nodiscard]] std::size_t discard_pending_jobs() noexcept { return speech_.discard_pending(); }
    void join_jobs() noexcept {
        {
            std::scoped_lock lock{filler_mutex_};
            cancel_filler();
            if (filler_lane_) filler_lane_->shutdown(tasks::ShutdownMode::cancel_pending);
        }
        speech_.shutdown(tasks::ShutdownMode::cancel_pending);
    }
    // Only the game thread admits a targeted typed turn, before its network job can start.
    void retain_filler(std::shared_ptr<FillerAdmission> admission) noexcept {
        filler_.store(std::move(admission));
    }

    // Optional submission hook. Allocate a separate bounded lane only on the first eligible turn.
    void submit_filler(std::shared_ptr<FillerTurn> turn) {
        std::scoped_lock lock{filler_mutex_};
        const auto admission = filler_.load();
        std::shared_ptr<FillerTurn> empty;
        if (!admission || terminal_.load() || session_.is_cancelled() || jobs_active() ||
            !admission->scene.actors.front().session.child_of(session_) ||
            !turn->token.child_of(admission->scene.actors.front().session) ||
            !admission->request.compare_exchange_strong(empty, turn) || filler_.load() != admission ||
            !playback_.arm_filler(turn->token, admission->drainedSubmission)) {
            turn->cancel();
            return;
        }
        if (!filler_lane_) filler_lane_ = std::make_unique<tasks::TaskLanes>(
            std::vector<tasks::LaneConfig>{{"filler", 1, 0, 1}}, 1);
        (void)filler_lane_->discard_cancelled();
        if (filler_lane_->try_submit("filler", tasks::TaskClass::background, turn->deadline, turn->token,
            [this, turn](const auto&) { client_.pull_filler(*turn); }) != tasks::SubmitResult::accepted) turn->cancel();
    }

    // The host returns this exact admission across reentrant native capture.
    [[nodiscard]] std::shared_ptr<FillerAdmission> filler_candidate(bool awaiting_response) {
        auto admission = filler_.load();
        if (!admission) return {};
        const auto turn = admission->request.load();
        if (!turn) {
            // A rejected context or an unnegotiated session never produces a request child.
            if (!awaiting_response) filler_.compare_exchange_strong(admission, {});
            return {};
        }
        if (turn->token.is_cancelled() || core::SnapshotClock::now() >= turn->deadline + std::chrono::seconds{1}) {
            turn->cancel();
            filler_.compare_exchange_strong(admission, {});
            return {};
        }
        return admission;
    }

    void pump_filler(const std::shared_ptr<FillerAdmission>& admission, const core::CancellationToken& current,
                     std::uint64_t generation, bool live_eligible) {
        if (filler_.load() != admission) return;
        if (const auto turn = admission->request.load()) {
            turn->play(playback_, current, generation, live_eligible && !terminal_.load() && !session_.is_cancelled()
                && current.child_of(session_) && !jobs_active() && playback_idle() && captions_idle_for_filler()
                && !failed_playback_caption_, audio_.voice_volume_percent / 100.0F);
        }
    }

    void cancel_filler() noexcept {
        if (auto admission = filler_.exchange({})) {
            if (auto turn = admission->request.load()) turn->cancel();
        }
        playback_.cancel_filler();
    }
    void warm_engine() noexcept { playback_.warm_engine(); }
    void prepare_dubs() noexcept { playback_.prepare_dubs(); }
    void stop_dub() noexcept { playback_.stop_dub(); }
    void start_dub(const core::CancellationToken& turn, const std::vector<std::int16_t>& samples) {
        if (turn.child_of(session_) && !terminal_.load() && rechat_voice_.idle() && !failed_playback_caption_)
            playback_.start_dub(turn, samples, audio_.voice_volume_percent / 100.0F);
    }
    // Voice My Dialogue Choices: the server's voice of the player's chosen line, behind any queued speech. No caption
    // (the game shows its own subtitle), no lip animation and no speech owner.
    void play_player_menu_line(std::shared_ptr<const std::vector<std::byte>> bytes, std::uint64_t generation,
                               const core::CancellationToken& turn, std::string id) {
        if (!bytes || !turn.child_of(session_) || terminal_.load()) return;
        (void)playback_.enqueue(audio::NativeClip{generation, id, id, id, "player", std::move(bytes),
                                                  audio_.voice_volume_percent / 100.0F, 0.0F, 0, 0, turn});
    }
    // Voice Silent Game Lines: the server's voice of a game line without one. Its NPC owns the clip, so it moves the
    // mouth and is heard from where the NPC stands. No caption; the game shows its own subtitle.
    [[nodiscard]] bool play_silent_line(std::shared_ptr<const std::vector<std::byte>> bytes, const core::DialogueLine& line,
                                        std::uint64_t generation, const core::CancellationToken& turn, const std::string& id) {
        if (!bytes || !turn.child_of(session_) || terminal_.load()) return false;
        const auto& speaker = line.speaker;
        const float volume = audio_.voice_volume_percent / 100.0F;
        std::array<char, 11> form{};
        std::snprintf(form.data(), form.size(), "0x%08X", speaker.form_id);
        audio::NativeClip clip{generation, id, id, id, form.data(), std::move(bytes), volume, 0.0F,
                               audio_.pre_clip_ms, audio_.post_clip_ms, turn};
        clip.speech_owner = runtime::RuntimeSpeechOwner{generation, id, id, id,
            {speaker.form_id, speaker.origin_plugin, speaker.playthrough_id}, turn};
        clip.speech_owner->game_line = true;
        if (audio_.spatial_playback) clip.spatial = speech_spatial_settings(volume);
        clip.hold = mouth_busy_hold(speaker.form_id, generation);
        return playback_.enqueue(std::move(clip));
    }
    void interrupt_playback() noexcept {
        line_timing_.clearPlayerEcho();
        playback_.interrupt();
        rechat_voice_.interrupt();
    }
    void clear_player_echo() noexcept { line_timing_.clearPlayerEcho(); }
    // Stops active (including menu-paused) and queued playback when an Item NPC moves containers, drops, or unloads mid-reply.
    void stop_object_speaker(std::uint32_t speaker_form_id) noexcept {
        if (speaker_form_id == 0) return;
        char form[11]{};
        std::snprintf(form, sizeof(form), "0x%08X", speaker_form_id);
        const bool stopped_primary = playback_.stop_speaker(form);
        const bool stopped_rechat = rechat_voice_.stop_speaker(form);
        if (stopped_primary || stopped_rechat) line_timing_.clearPlayerEcho();
    }
    void halt_playback() noexcept { rechat_voice_.halt(); playback_.halt(); }

#if !defined(SYNTH_WITH_F4SEVR)
    // Dedicated centered diary output voice (#712, Flat-only): scales with VoiceVolume and gates open-mic.
    [[nodiscard]] bool play_diary_wav(std::shared_ptr<const std::vector<std::byte>> wav_bytes) noexcept {
        if (terminal_.load(std::memory_order_acquire)) return false;
        return playback_.play_diary_wav(std::move(wav_bytes), audio_.voice_volume_percent / 100.0F);
    }
    void stop_diary_wav() noexcept { playback_.stop_diary_wav(); }
    [[nodiscard]] bool diary_playing() const noexcept { return playback_.diary_playing(); }
#endif

    [[nodiscard]] bool jobs_active() const noexcept { return speech_jobs_.load(std::memory_order_acquire) != 0; }
    [[nodiscard]] bool playback_idle() const noexcept { return playback_.idle() && rechat_voice_.idle(); }
    [[nodiscard]] bool captions_idle() { return captions_.idle(); }
    [[nodiscard]] bool captions_idle_for_filler() { return captions_.idle_for_filler(); }
    [[nodiscard]] std::optional<audio::PlaybackFrame> playback_frame() const noexcept {
        // Fallout presents a single mouth/subtitle at a time. The new audible voice owns both.
        if (auto incoming = rechat_voice_.active_frame()) return incoming;
        return playback_.active_frame();
    }
    void set_paused(bool paused) noexcept { playback_.set_paused(paused); rechat_voice_.set_paused(paused); }
    // Scales every SYNTH voice line (1 = full volume) for the open mic barge-in duck.
    void set_duck(float factor) noexcept { playback_.set_duck(factor); rechat_voice_.set_duck(factor); }

    // Copied presentation ownership for the host's native capture, which runs outside the session.
    [[nodiscard]] presentation::DialogueCaptions::Caption presentation_capture_candidate(
        core::SnapshotClock::time_point now, bool suspended) {
        if (terminal_.load(std::memory_order_acquire) || suspended) return {};
        auto candidate = rechat_voice_.validation_candidate(now);
        if (!candidate) candidate = playback_.validation_candidate(now);
        return candidate && !candidate->waiting_for_player() ? candidate : captions_.validation_candidate(now);
    }

    enum class PresentationCheck { ignored, accepted, rejected, rejected_combat, rejected_owned };

    // Game thread: validate a candidate's copied scene admission against the fresh capture. A rejected
    // caption is discarded here; the session routes the response invalidation or dialogue Stop.
    [[nodiscard]] PresentationCheck validate_presentation(const presentation::DialogueCaptions::Caption& caption,
                                                          const Snapshot& snapshot) {
        if (!caption || !caption->admission || caption->cancellation.is_cancelled() ||
            terminal_.load(std::memory_order_acquire) || caption->generation != session_.generation().value())
            return PresentationCheck::ignored;
        const auto& admission = *caption->admission;
        const auto now = core::SnapshotClock::now();
        if (const auto reason = admission.rejection_reason(snapshot.get(),now)) {
            trace_->record(*reason,caption->generation,caption->context_sequence,caption->request_id,caption->line_id);
            caption->admission->rejected.store(true,std::memory_order_release);
            caption->mark_delivery(presentation::DialogueDelivery::discarded);
            if (admission.combat_speaker_form_id != 0) return PresentationCheck::rejected_combat;
            if (admission.companion_speaker_form_id != 0) return PresentationCheck::rejected_owned;
            return PresentationCheck::rejected;
        }
        caption->admission->accept(snapshot->captured_at());
        return PresentationCheck::accepted;
    }

    // Line delivery: bind the caption's scene admission (speaker/listener copied from the response
    // snapshot), its facing pair with conversation holds under the line's cancellation, and the receipt.
    [[nodiscard]] presentation::DialogueCaptions::Caption make_caption(
        const protocol_native::Line& line, const protocol_native::Dialogue& dialogue,
        const core::CancellationToken& cancellation, const Snapshot& snapshot, bool combat_bark,
        ConversationHolds& holds, std::optional<core::SnapshotClock::time_point> companion_start_by = std::nullopt,
        std::function<void(presentation::DialogueDelivery, bool)> private_terminal = {},
        bool hide_player_subtitle = false) {
        auto built = build_caption_admission(dialogue, cancellation, snapshot, combat_bark,
                                             static_cast<bool>(private_terminal), companion_start_by,
                                             object_speaker_resolver());
        auto admission = std::move(built.admission);
        const bool recent_npc = built.recent_npc;
        std::optional<presentation::DialogueCaption::Gesture> gesture;
        std::optional<presentation::DialogueCaption::Expression> expression;
        std::optional<std::uint64_t> drunk_until;
        if (std::holds_alternative<protocol_native::Identity>(dialogue.speaker) && !admission->actors.empty()) {
            if (line.runtime_variant == "flat" && !private_terminal)
                drunk_until = combat_bark ? 0 : dialogue.drunk_until_ticks;
            // Only a retained NPC speaker of an ordinary flat line plays the server's gesture.
            if (!combat_bark && !companion_start_by && client_.speech_gestures_ready() && dialogue.gesture &&
                line.runtime_variant == "flat" && !private_terminal) {
                const auto& speaker = admission->actors.front();
                gesture = presentation::DialogueCaption::Gesture{speaker.form_id, speaker.origin_plugin, speaker.playthrough_id,
                    dialogue.gesture->cue, dialogue.gesture->plugin, dialogue.gesture->idle_form_id};
            }
            // Server-resolved facial expression for any retained NPC speaker (not narrator, player, or object speaker).
            if (dialogue.expression && !private_terminal) {
                const auto& speaker = admission->actors.front();
                expression = presentation::DialogueCaption::Expression{speaker.form_id, dialogue.expression->emotion,
                    dialogue.expression->strength, dialogue.expression->clear_on_end};
            }
        }
        const auto facing=snapshot ? bind_speech_facing(line,dialogue,*snapshot,cancellation) : nullptr;
        if (facing) {
            holds.add(facing->speaker,cancellation);
            holds.add(facing->listener,cancellation);
        }
        auto on_terminal = private_terminal ? std::move(private_terminal) : receipt_hook(line, dialogue, snapshot);
        std::function<void()> on_finish;
        if (built.is_object_speaker && built.object_speaker_form_id != 0) {
            if (auto ended = object_line_ended_hook()) {
                on_finish = [ended = std::move(ended), speaker_id = built.object_speaker_form_id] {
                    ended(speaker_id);
                };
            }
        }
        // A fast NPC caption may bypass the media lane. Bind it to this request's queued player line.
        std::scoped_lock lock{player_mutex_};
        std::weak_ptr<const presentation::DialogueCaption> preceding_player;
        std::erase_if(queued_players_, [&](const auto& weak) {
            const auto player = weak.lock();
            if (!player || player->cancellation.is_cancelled()) return true;
            if (player->generation == line.generation && player->request_id == line.request_id)
                preceding_player = player;
            return false;
        });
        const bool is_player_speaker = snapshot && std::holds_alternative<protocol_native::Identity>(dialogue.speaker) &&
            wire_actor_key(std::get<protocol_native::Identity>(dialogue.speaker)) == wire_actor_key(wire_identity(snapshot->player()));
        const bool silent_player_echo = is_player_speaker && (!dialogue.speech || dialogue.speech->status == "failed");
        const bool echo_holds_reply = silent_player_echo && dialogue.speak_player_lines.value_or(client_.speak_player_lines());
        const std::string speaker_name = std::visit([](const auto& value) {
            return value.display_name.empty() ? std::string{"SYNTH"} : value.display_name;
        }, dialogue.speaker);
        std::function<void(presentation::DialogueDelivery, bool)> on_feedback;
        if (!dialogue.action_feedback.empty()) {
            const std::string feedback_speaker = std::visit([](const auto& value) {
                return value.display_name;
            }, dialogue.speaker);
            on_feedback = [notify = notify_, code = dialogue.action_feedback, item = dialogue.action_feedback_item,
                           feedback_speaker](presentation::DialogueDelivery terminal, bool cancelled) {
                if (cancelled || (terminal != presentation::DialogueDelivery::spoken &&
                                  terminal != presentation::DialogueDelivery::text_complete)) {
                    return;
                }
                if (auto notice = presentation::format_action_feedback_notice(code, item, feedback_speaker); !notice.empty()) {
                    notify(std::move(notice));
                }
            };
        }
        auto caption = std::make_shared<const presentation::DialogueCaption>(presentation::DialogueCaption{
            .generation = line.generation,
            .speaker = speaker_name,
            .text = dialogue.text, .cancellation = cancellation,
            .facing = facing,
            .trace = trace_, .request_id = line.request_id, .line_id = line.line_id, .context_sequence = line.context_sequence,
            .admission = std::move(admission), .on_terminal = std::move(on_terminal), .on_finish = std::move(on_finish),
            .on_feedback = std::move(on_feedback),
            .recent_npc_pending = recent_npc, .spectator_revision = dialogue.spectator_revision,
            .preceding_player = preceding_player, .gesture = std::move(gesture),
            .expression = std::move(expression),
            .drunk_until_ticks = drunk_until,
            .prepare_rechat = dialogue.timing == protocol_native::Dialogue::Timing::prepare && client_.timed_rechat_ready(),
            .music_song_intro = dialogue.music_song_intro,
            .music_song = dialogue.music_song,
            .silent_player_echo = silent_player_echo,
            .echo_holds_reply = echo_holds_reply,
            .hide_subtitle = is_player_speaker && hide_player_subtitle});
        if (is_player_speaker &&
            (echo_holds_reply ||
             (dialogue.speech && dialogue.speech->message_id && dialogue.speech->utterance_id.starts_with("autochat."))))
            queued_players_.emplace_back(caption);
        return caption;
    }

    [[nodiscard]] presentation::DialogueCaptions::Caption subtitle_frame(
        std::uint64_t generation, const std::optional<audio::PlaybackFrame>& playback,
        bool hidden, core::SnapshotClock::time_point now) {
        return captions_.frame(generation, playback ? playback->caption : nullptr, hidden, now);
    }

    // Release local speech synchronously before coordinator retirement; no network or worker joins.
    [[nodiscard]] bool stop_on_game_thread(runtime::IFalloutRuntime& runtime, bool discard) noexcept {
        try {
            runtime.assert_game_thread();
            line_timing_.clearPlayerEcho();
            runtime.restore_music_safely();
            const bool retired = rechat_voice_.stop_on_game_thread([&runtime](const auto& owner, bool forget) {
                return runtime.set_rechat_owner(owner, forget);
            }, discard);
            return playback_.stop_on_game_thread([&runtime](const auto& owner, bool forget) {
                return runtime.set_speech_owner(owner, forget);
            }, discard) && retired;
        } catch (...) { return false; }
    }

    // Game-thread presentation pump: start/retire clips, surface failed audio as text, refresh the
    // active spatial frame and trigger one bounded receipt drain.
    void pump(std::uint64_t generation, runtime::IFalloutRuntime& runtime, bool menu_open = false) {
        const auto gain = runtime.speech_gain();
        playback_.set_game_mix(mixing_ ? gain * 0.5F : gain, menu_open, audio_.muffle);
        rechat_voice_.set_game_mix(gain, menu_open, audio_.muffle);
        MouthBusy::get().open(generation);
        ActorLocks::get().open(generation);
        if (generation != last_generation_) {
            last_generation_ = generation;
            line_timing_.clearPlayerEcho();
        }
        const auto timing = client_.speech_timing();
        line_timing_.configure(timing ? LineTiming::Settings{timing->gap_ms, timing->variation_percent,
            timing->overlap_chance, timing->overlap_ms, timing->voices} : LineTiming::Settings{});
        if (failed_playback_caption_ && failed_playback_caption_->music_song) {
            failed_playback_caption_->mark_delivery(presentation::DialogueDelivery::discarded);
            failed_playback_caption_.reset();
        }
        captions_.enqueue_failed(failed_playback_caption_);
        if (!menu_open) {
            if (const auto song_speaker = playback_.active_music_song_speaker(generation);
                song_speaker && !runtime.can_continue_performance(*song_speaker)) {
                playback_.interrupt_music_song(generation);
            }
        }
        const auto primary_owner_pump = [&runtime](const std::optional<runtime::RuntimeSpeechOwner>& owner, bool discard) {
            if (owner && owner->object_speaker) {
                return runtime.set_speech_owner(std::nullopt, discard) && !owner->cancellation.is_cancelled();
            }
            return runtime.set_speech_owner(owner, discard);
        };
        if (!failed_playback_caption_ && !playback_.pump(generation, primary_owner_pump,
            &failed_playback_caption_, core::SnapshotClock::now(), !rechat_voice_.idle(),
            !line_timing_.ready(LineTiming::Clock::now()))) {
            notify_(failed_playback_caption_ ? "SYNTH voice playback failed; dialogue remains available as text"
                                             : "SYNTH voice playback failed");
        }
        if (!menu_open) {
            if (const auto song_speaker = playback_.active_music_song_speaker(generation);
                song_speaker && !runtime.can_continue_performance(*song_speaker)) {
                playback_.interrupt_music_song(generation);
            }
            refresh_active_speech_spatial(playback_, primary_pose_, generation, runtime);
        }
        // Settings > Conversations timing: when the last line became audible decides the gap, and each line draws once
        // whether its reply may start over its end. A reply not offered here waits in the ordinary queue.
        const auto line = playback_.started_token();
        line_timing_.heard(0, line, LineTiming::Clock::now());
        if (!menu_open && client_.timed_rechat_ready() && line_timing_.secondVoice())
            playback_.offer_rechat(rechat_voice_, generation,
                line_timing_.ready(LineTiming::Clock::now()) ? line_timing_.overlap(line) : 0);
        const auto rechat_owner_pump = [&runtime](const std::optional<runtime::RuntimeSpeechOwner>& owner, bool discard) {
            if (owner && owner->object_speaker) {
                return runtime.set_rechat_owner(std::nullopt, discard) && !owner->cancellation.is_cancelled();
            }
            return runtime.set_rechat_owner(owner, discard);
        };
        if (!rechat_voice_.pump(generation, rechat_owner_pump))
            notify_("SYNTH reply playback failed");
        if (!menu_open) {
            refresh_active_speech_spatial(rechat_voice_, rechat_pose_, generation, runtime);
            const auto [speaker, interrupted] = playback_.commit_rechat(rechat_voice_);
            if (speaker && interrupted) notify_(speaker->speaker + " interrupts " + interrupted->speaker);
        }
        line_timing_.heard(1, rechat_voice_.started_token(), LineTiming::Clock::now());
        if (playback_.take_lock_skipped() || rechat_voice_.take_lock_skipped())
            notify_("SYNTH skipped a line: another mod locked the speaker");
        if (playback_.take_hold_skipped() || rechat_voice_.take_hold_skipped())
            notify_("SYNTH skipped a line: another mod is using the speaker's mouth");
        // If menu pause is disabled, keep the running mix. Never capture actors in a menu.
        const bool original = playback_.audible_foreground(generation);
        const bool reply = rechat_voice_.audible_foreground(generation);
        const bool song_playing = playback_.playing_music_song(generation);
        if (mixing_ != (original && reply)) {
            mixing_ = original && reply;
            playback_.set_game_mix(mixing_ ? gain * 0.5F : gain, menu_open, audio_.muffle);
        }
        runtime.duck_music((audio_.duck_music && (original || reply)) || song_playing);
        if (failed_playback_caption_ && failed_playback_caption_->music_song) {
            failed_playback_caption_->mark_delivery(presentation::DialogueDelivery::discarded);
            failed_playback_caption_.reset();
        }
        captions_.enqueue_failed(failed_playback_caption_);
        flush_speech_receipts(generation);
    }

    // Terminal caption hook for native v2 turns and enrolled ordinary NPC lines (receipt_required, with the
    // response snapshot's canonical player). Only completed native audio becomes audio_completed.
    [[nodiscard]] TerminalHook receipt_hook(const protocol_native::Line& line, const protocol_native::Dialogue& dialogue,
                                            const Snapshot& snapshot = {}) {
        if (dialogue.receipt_required)
            return snapshot ? ordinary_speech_receipt_hook(speech_receipts_, line, dialogue, wire_identity(snapshot->player()),
                client_.delivery_receipts_ready()) : TerminalHook{};
        return speech_receipt_hook(speech_receipts_, line, dialogue, client_.native_turn_ready());
    }

    // Rechat release gate for an enrolled parent line: its exchanged receipt outcome, nullopt until then.
    [[nodiscard]] std::optional<bool> receipt_settled(std::uint64_t generation, const std::string& request_id,
                                                      const std::string& line_id) const {
        return speech_receipts_->settled(generation, request_id, line_id);
    }

    // Instant local typed player echo (0ms on Send): enqueues a short 2s preview subtitle and records it
    // so the server's later silent_player_echo for the same turn & text is deduplicated cleanly.
    void show_typed_echo(std::uint64_t generation, std::string speaker, std::string text,
                         core::CancellationToken owner) {
        if (text.empty() || text.size() > 8192 || owner.is_cancelled() ||
            terminal_.load(std::memory_order_acquire)) return;
        auto caption = std::make_shared<const presentation::DialogueCaption>(presentation::DialogueCaption{
            .generation = generation,
            .speaker = speaker.empty() ? std::string{"Player"} : std::move(speaker),
            .text = text,
            .cancellation = owner,
            .silent_player_echo = true,
            .echo_holds_reply = false});
        {
            std::scoped_lock lock{player_mutex_};
            std::erase_if(typed_echoes_, [](const TypedEcho& entry) {
                return entry.owner.is_cancelled();
            });
            if (typed_echoes_.size() >= 16) typed_echoes_.pop_front();
            typed_echoes_.push_back(TypedEcho{std::move(owner), std::move(text), LineTiming::Clock::now()});
        }
        captions_.enqueue(std::move(caption));
    }

    // Text-only and failed speech go straight to captions; ready/pending speech joins the ordered lane.
    void deliver(const protocol_native::Line& line, const protocol_native::Dialogue& dialogue,
                 const Snapshot& snapshot, const core::CancellationToken& cancellation,
                 const presentation::DialogueCaptions::Caption& caption,
                 const std::shared_ptr<RechatPrefetch>& prefetch = {}) {
        // Even a text-only reply ends the wait before caption or worker admission.
        cancel_filler();
        if (dialogue.music_song && (!dialogue.speech || dialogue.speech->status == "failed")) {
            if (caption) caption->mark_delivery(presentation::DialogueDelivery::discarded);
            return;
        }
        const bool is_player_speaker = snapshot &&
            std::holds_alternative<protocol_native::Identity>(dialogue.speaker) &&
            wire_actor_key(std::get<protocol_native::Identity>(dialogue.speaker)) == wire_actor_key(wire_identity(snapshot->player()));
        if (!dialogue.speech || dialogue.speech->status == "failed") {
            const auto local_sent_at = (caption && caption->silent_player_echo)
                ? consume_typed_echo(cancellation, caption->text)
                : std::nullopt;
            if (local_sent_at && !caption->echo_holds_reply) {
                // Player already saw their exact typed line at 0ms: complete cleanly without double-displaying.
                caption->mark_delivery(presentation::DialogueDelivery::text_complete);
            } else {
                if (caption && caption->echo_holds_reply && !caption->hide_subtitle) {
                    const auto base = local_sent_at.value_or(LineTiming::Clock::now());
                    line_timing_.holdPlayerEcho(base + LineTiming::readingTime(caption->text));
                }
                if (local_sent_at && caption && caption->echo_holds_reply &&
                    LineTiming::Clock::now() >= *local_sent_at + LineTiming::readingTime(caption->text)) {
                    caption->mark_delivery(presentation::DialogueDelivery::text_complete);
                } else {
                    if (local_sent_at && caption) {
                        // Compute reading expiration from Send time (avoiding a doubled hold) and prevent
                        // VR HUD from reposting the exact line already posted on Send.
                        caption->started_at = *local_sent_at;
                        caption->posted->store(true, std::memory_order_release);
                    }
                    captions_.enqueue(caption);
                }
            }
        } else if (is_player_speaker && caption && !caption->hide_subtitle) {
            // Voiced player clip for a typed line already shown locally on Send: prevent VR HUD double-post.
            if (consume_typed_echo(cancellation, caption->text).has_value()) {
                caption->posted->store(true, std::memory_order_release);
            }
        }
        if (dialogue.speech) {
            queue_speech(line, dialogue, snapshot, cancellation, caption, prefetch);
        }
    }

    // A single speculative job uses the existing speech lane and is cancelled with its exact parent.
    void prepare_rechat_media(const protocol_native::Line& line, const std::shared_ptr<RechatPrefetch>& prefetch) {
        const auto speech = *std::get<protocol_native::Dialogue>(line.payload).speech;
        const auto deadline = tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{speech.deadline_ms};
        const auto accepted = speech_.try_submit("speech", tasks::TaskClass::current_turn, deadline, line.reply_token,
            tasks::TaskLanes::track_activity(speech_jobs_, [this, line, speech, deadline, prefetch](const core::CancellationToken& token) {
                RechatPrefetch::MediaBytes bytes;
                try { bytes = prepare_speech_media(line, speech, token, deadline); }
                catch (const std::exception&) { /* Failure stays invisible until normal text delivery is admitted. */ }
                if (!bytes && !token.is_cancelled()) trace_->record(diagnostics::ConversationStage::media_failed,
                    line.generation,line.context_sequence,line.request_id,line.line_id);
                // Prepare only copied mouth shapes while the parent speaks. The playback
                // clock and actor lease still start together after fresh scene admission.
                std::shared_ptr<const audio::SpeechAnimation> animation;
                if (bytes && !token.is_cancelled()) {
                    try {
                        animation = std::make_shared<const audio::SpeechAnimation>(
                            std::get<protocol_native::Dialogue>(line.payload).text);
                    } catch (...) {} // Native enqueue can retry without losing the prepared voice.
                }
                prefetch->finish_media(std::move(bytes), std::move(animation));
            }));
        // Queue saturation leaves the line unprepared; normal release can attempt it once.
        if (accepted != tasks::SubmitResult::accepted)
            trace_->record(diagnostics::ConversationStage::media_failed,line.generation,line.context_sequence,line.request_id,line.line_id);
    }

private:
    [[nodiscard]] bool stopped(const core::CancellationToken& cancellation) const noexcept {
        return cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire);
    }

    // Game-thread trigger only: one background worker drains copied receipts. Receipts never use the
    // control lane reserved for cancellation, are never retried, and are revalidated before encoding.
    void flush_speech_receipts(std::uint64_t generation) {
        auto lease = SpeechReceiptOutbox::try_begin_drain(speech_receipts_);
        if (!lease) return;
        auto pending = speech_receipts_->take(generation);
        if (pending.empty() || (!client_.native_turn_ready() && !client_.delivery_receipts_ready())) return;
        const auto deadline = tasks::TaskLanes::Clock::now() + std::chrono::seconds{10};
        (void)network_.try_submit("network", tasks::TaskClass::background, deadline, session_,
            [this, lease = std::move(lease), pending = std::move(pending)](const core::CancellationToken& cancellation) {
                for (const auto& value : pending) {
                    if (stopped(cancellation) || value.generation != cancellation.generation().value()) break;
                    try {
                        // Each terminal hook pushes once and receipts are never retried, so heard fires once per line.
                        const auto exchange = exchange_speech_receipt(client_, value, cancellation, terminal_, heard_receipt_);
                        speech_receipts_->settle(value, exchange.heard);
                        trace_->record(exchange.accepted_state
                            ? diagnostics::ConversationStage::receipt_accepted : diagnostics::ConversationStage::receipt_rejected,
                            value.generation, value.context_sequence, value.receipt.dialogue_request_id, value.receipt.line_id);
                    } catch (const std::exception&) {
                        speech_receipts_->settle(value, false);
                        trace_->record(diagnostics::ConversationStage::receipt_rejected, value.generation,
                            value.context_sequence, value.receipt.dialogue_request_id, value.receipt.line_id);
                    }
                }
            });
    }

    void queue_speech(const protocol_native::Line& line,
                      const protocol_native::Dialogue& dialogue,
                      const Snapshot& snapshot, const core::CancellationToken& cancellation,
                      presentation::DialogueCaptions::Caption caption,
                      std::shared_ptr<RechatPrefetch> prefetch = {}) {
        const auto& speech = *dialogue.speech;
        if (line.generation != snapshot->generation().value() || speech.status == "failed" ||
            terminal_.load(std::memory_order_acquire)) {
            return;
        }
        const auto effective_deadline_ms = dialogue.music_song
            ? std::max<std::uint64_t>(speech.deadline_ms, SynthClient::music_song_wait_timeout_ms)
            : speech.deadline_ms;
        const auto deadline = std::min(tasks::TaskLanes::Clock::now() +
                              std::chrono::milliseconds{effective_deadline_ms},
            caption && caption->admission && caption->admission->start_by
                ? *caption->admission->start_by : tasks::TaskLanes::Clock::time_point::max());
        // A speculative caption or failed song cannot fall through to the independent text-only subtitle queue.
        const auto fallback = [this, caption, prefetch, is_music_song = dialogue.music_song](std::string message) {
            const auto parent = prefetch ? prefetch->timed_parent() : nullptr;
            if (is_music_song || (parent && parent->prepare_rechat)) {
                if (caption) caption->mark_delivery(presentation::DialogueDelivery::discarded);
            } else {
                notify_(std::move(message));
                captions_.enqueue(caption);
            }
        };
        const auto initial_wake_epoch = client_.wake_signal().epoch();
        auto order_ticket = make_speech_order_ticket();
        // The lane silently drops expired tasks. Keep the media deadline inside the FIFO caption owner.
        const auto accepted = speech_.try_submit(
            "speech", tasks::TaskClass::current_turn, tasks::TaskLanes::Deadline::max(), cancellation,
            tasks::TaskLanes::track_activity(speech_jobs_,
            [this, line, dialogue, snapshot, deadline, caption, prefetch, fallback, initial_wake_epoch,
             order_ticket = std::move(order_ticket)](const core::CancellationToken& cancellation) {
                if (stopped(cancellation) || session_.is_cancelled() ||
                    line.generation != cancellation.generation().value() || line.generation != session_.generation().value()) return;
                if (caption && caption->scene_rejected()) {
                    caption->mark_delivery(presentation::DialogueDelivery::discarded);
                    return;
                }
                try {
                    std::optional<RechatPrefetch::MediaBytes> prepared;
                    std::shared_ptr<const audio::SpeechAnimation> animation;
                    RechatPrefetch::MediaBytes bytes;
                    if (tasks::TaskLanes::Clock::now() < deadline) {
                        // An engaged null pointer means preparation failed. Do not fetch the result again.
                        if (prefetch) prepared = prefetch->prepared_media(line.line_id, &animation);
                        if (stopped(cancellation)) return;
                        bytes = prepared ? *prepared : prepare_speech_media(line, *dialogue.speech, cancellation, deadline, initial_wake_epoch);
                    }
                    if (stopped(cancellation)) return;
                    // Wait until all earlier lines in arrival order have committed or failed, so parallel
                    // media preparation across 2 workers never reorders playback or fallback captions.
                    if (!wait_speech_order(*order_ticket, cancellation)) return;
                    if (stopped(cancellation)) return;
                    if (tasks::TaskLanes::Clock::now() >= deadline || !bytes) {
                        if (caption && caption->admission && caption->admission->start_by &&
                            tasks::TaskLanes::Clock::now() >= *caption->admission->start_by) {
                            caption->mark_delivery(presentation::DialogueDelivery::discarded);
                            return;
                        }
                        trace_->record(diagnostics::ConversationStage::media_failed,
                            line.generation,line.context_sequence,line.request_id,line.line_id);
                        fallback("SYNTH voice failed; delivering text only");
                        return;
                    }
                    if (prepared) trace_->record(diagnostics::ConversationStage::media_reused,
                        line.generation,line.context_sequence,line.request_id,line.line_id);
                    enqueue_prepared_speech(line, dialogue, std::move(bytes), snapshot, cancellation, deadline, caption,
                                            std::move(animation), prefetch ? prefetch->timed_parent() : nullptr);
                } catch (const std::exception& error) {
                    if (stopped(cancellation)) return;
                    (void)wait_speech_order(*order_ticket, cancellation);
                    if (stopped(cancellation)) return;
                    trace_->record(diagnostics::ConversationStage::media_failed,
                        line.generation,line.context_sequence,line.request_id,line.line_id);
                    fallback(std::string{"SYNTH voice unavailable; delivering text only: "} +
                            error.what());
                }
            }));
        if (accepted != tasks::SubmitResult::accepted) {
            fallback("SYNTH speech queue is full; delivering text only");
        }
    }

    // Waits for the queued result of one line and takes it once. The first fetch of a completed message returns it and the
    // server never returns it again (with message.outbox, not after the acknowledgement), so a result is kept or dropped here,
    // never fetched twice. A `message_available` hint
    // ends the wait at once; without a live channel the loop polls every 100 ms, with one it keeps a 250 ms safety poll. A
    // result of another session or generation, or of another line, is stale and dropped. Returns true with speech.media set
    // when the line's audio is ready; false for text only (failed, stale, cancelled, expired, already delivered, deadline).
    [[nodiscard]] bool await_queued_speech(const protocol_native::Line& line, protocol_native::Speech& speech,
                                           const core::CancellationToken& cancellation,
                                           tasks::TaskLanes::Clock::time_point deadline,
                                           std::optional<std::uint64_t> initial_wake_epoch = std::nullopt) {
        const auto cancelled = [this, cancellation] { return stopped(cancellation); };
        // When TTS is still pending and the WS wake channel is live, wait briefly for the push hint
        // instead of firing an immediate guaranteed-409-pending HTTP round-trip. Ready speech fetches at 0ms.
        if (speech.status == "pending" && client_.wake_signal().connected() &&
            !stopped(cancellation) && tasks::TaskLanes::Clock::now() < deadline) {
            const auto seen = initial_wake_epoch.value_or(client_.wake_signal().epoch());
            (void)client_.wake_signal().wait_until(
                std::min(deadline, tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{200}), seen);
        }
        while (!stopped(cancellation) && tasks::TaskLanes::Clock::now() < deadline) {
            // Read before the fetch: a hint that lands during it ends the wait below at once.
            const auto wake_epoch = client_.wake_signal().epoch();
            const auto outcome = client_.fetch_message(speech.message_id, cancelled, deadline);
            if (outcome.status == RequestStatus::cancelled) return false;
            if (outcome.status == RequestStatus::complete && outcome.value) {
                const auto& result = *outcome.value;
                if (outcome.http_status == 200) {
                    // Cache keys can repeat across requests. Only consume this request's terminal result.
                    const auto verdict = protocol_native::judge_queued_speech(
                        result, client_.runtime_session_id(), line.generation, speech.cache_key);
                    if (verdict == protocol_native::QueuedSpeechVerdict::stale || result.request_id != line.request_id ||
                        stopped(cancellation) || session_.is_cancelled() || line.generation != session_.generation().value() ||
                        line.generation != cancellation.generation().value()) return false;
                    if (!client_.take_speech_message(result.message_id, cancellation, deadline)) return false;
                    if (verdict == protocol_native::QueuedSpeechVerdict::failed) return false;
                    speech.status = "ready";
                    speech.media = result.payload->media;
                    return true;
                }
                // Only "pending" is worth waiting for; delivered (taken by an earlier fetch), cancelled, expired and
                // unknown are final for this line.
                if (result.status != "pending") return false;
            }
            // Pending, a busy server and a failed request all wait the same: for a hint or the poll interval.
            (void)client_.wake_signal().wait_until(std::min(
                deadline, tasks::TaskLanes::Clock::now() + client_.wake_signal().message_poll_interval()), wake_epoch);
        }
        return false;
    }

    // Poll and verify immutable WAV bytes on a worker; this never presents text/audio or executes actions.
    [[nodiscard]] RechatPrefetch::MediaBytes prepare_speech_media(
        const protocol_native::Line& line, protocol_native::Speech speech,
        const core::CancellationToken& cancellation, tasks::TaskLanes::Clock::time_point deadline,
        std::optional<std::uint64_t> initial_wake_epoch = std::nullopt) {
        trace_->record(diagnostics::ConversationStage::media_prepare_started,
            line.generation,line.context_sequence,line.request_id,line.line_id);
        // A queued line (the server named a message id and this session offered message.queue) is fetched by id; any other
        // line, and any server that does not queue, keeps the status poll below.
        if (speech.message_id != 0 && client_.message_queue_enabled()) {
            if (!await_queued_speech(line, speech, cancellation, deadline, initial_wake_epoch)) return {};
        }
        while (!stopped(cancellation) &&
               tasks::TaskLanes::Clock::now() < deadline && speech.status != "ready") {
            // Read before the status request: a wake-up hint that lands during it ends the wait below at once.
            const auto wake_epoch = client_.wake_signal().epoch();
            const auto status = client_.fetch_tts_status(speech.cache_key, [this, cancellation] {
                return stopped(cancellation);
            }, deadline);
            if (status.status == RequestStatus::complete && status.value) {
                if (status.value->status == "failed") return {};
                if (status.value->status == "ready" && status.value->media) {
                    speech.status = "ready";
                    speech.media = status.value->media;
                    break;
                }
            }
            // Polling is the default; a live wake-up channel only makes the wait end early and the interval longer.
            (void)client_.wake_signal().wait_until(std::min(
                deadline, tasks::TaskLanes::Clock::now() + client_.wake_signal().poll_interval()), wake_epoch);
        }
        if (stopped(cancellation) ||
            tasks::TaskLanes::Clock::now() >= deadline || speech.status != "ready" || !speech.media) return {};
        trace_->record(diagnostics::ConversationStage::speech_ready,
            line.generation,line.context_sequence,line.request_id,line.line_id);
        const auto& media = *speech.media;
        if (media.content_type != "audio/wav" || media.media_id != "media/" + media.sha256 ||
            media.size == 0 || media.size > 16U * 1024U * 1024U) {
            throw std::invalid_argument{"unsupported or invalid TTS media reference"};
        }
        const auto response = client_.fetch_media(media.media_id, [this, cancellation] {
            return stopped(cancellation);
        }, deadline);
        if (!response.delivered() || response.response.status != 200 ||
            response.response.content_type != media.content_type ||
            response.response.body.size() != media.size) {
            throw std::runtime_error{"native TTS media fetch failed"};
        }
        media_fetch::Bytes bytes(response.response.body.size());
        if (!bytes.empty()) {
            std::memcpy(bytes.data(), response.response.body.data(), bytes.size());
        }
        if (media_fetch::sha256_hex(bytes) != media.sha256) {
            throw std::runtime_error{"native TTS media hash mismatch"};
        }
        // Digital silence is no speech: the empty result sends the line to its text-only caption.
        // The caller records media_failed and notifies once, as for every other failed preparation.
        if (audio::wave_is_silent(bytes)) return {};
        if (stopped(cancellation) ||
            tasks::TaskLanes::Clock::now() >= deadline) return {};
        trace_->record(diagnostics::ConversationStage::media_prepared,
            line.generation,line.context_sequence,line.request_id,line.line_id);
        return std::make_shared<const std::vector<std::byte>>(std::move(bytes));
    }

    [[nodiscard]] audio::SpatialPlaybackSettings speech_spatial_settings(float volume) const {
        return {volume, audio_.distance_scale,
                std::max(1.0, static_cast<double>(interior_distance_)),
                std::max(1.0, static_cast<double>(exterior_distance_)),
                audio_.interior_dropoff_percent / 100.0,
                audio_.exterior_dropoff_percent / 100.0,
                audio_.invert_heading};
    }

    // Another mod holds this NPC's mouth (wait up to MouthBusyWaitSeconds, then skip) or speech-locked it
    // via SetLocked (skip immediately before the line starts; a line already playing finishes).
    [[nodiscard]] std::function<audio::PlaybackHold()> mouth_busy_hold(std::uint32_t form_id, std::uint64_t generation) const {
        return [form_id, generation, wait = std::chrono::seconds{audio_.mouth_busy_wait_seconds}] {
            if (ActorLocks::get().is_speech_locked(form_id, generation)) return audio::PlaybackHold::skip_locked;
            const auto since = MouthBusy::get().marked_since(form_id, generation);
            if (!since) return audio::PlaybackHold::none;
            return MouthBusy::Clock::now() - *since < wait ? audio::PlaybackHold::wait : audio::PlaybackHold::skip;
        };
    }

    void enqueue_prepared_speech(const protocol_native::Line& line,
                                const protocol_native::Dialogue& dialogue,
                                RechatPrefetch::MediaBytes shared,
                                const Snapshot& snapshot, const core::CancellationToken& cancellation,
                                tasks::TaskLanes::Clock::time_point deadline,
                                presentation::DialogueCaptions::Caption caption,
                                std::shared_ptr<const audio::SpeechAnimation> animation,
                                presentation::DialogueCaptions::Caption timed_parent) {

        float volume = static_cast<float>(audio_.head_voice_volume_percent) / 100.0F;
        float pan{};
        std::string speaker_id{"narrator"};
        std::optional<runtime::RuntimeSpeechOwner> speech_owner;
        std::optional<audio::SpatialPlaybackSettings> spatial_settings;
        if (const auto* actor = std::get_if<protocol_native::Identity>(&dialogue.speaker)) {
            volume = static_cast<float>(audio_.voice_volume_percent) / 100.0F;
            speaker_id = actor->form_id;
            const core::ActorSnapshot* source{};
            const auto matches = [&](const core::ActorSnapshot& value) {
                char form_id[11]{};
                std::snprintf(form_id, sizeof(form_id), "0x%08X", value.form_id());
                return form_id == actor->form_id &&
                       value.origin_plugin() == actor->origin_plugin &&
                       value.playthrough_id() == actor->playthrough_id;
            };
            if (matches(snapshot->player())) source = &snapshot->player();
            for (const auto& candidate : snapshot->actors()) {
                if (source == nullptr && matches(candidate)) source = &candidate;
            }
            std::optional<core::Vec3> source_position;
            if (source) {
                speech_owner = runtime::RuntimeSpeechOwner{
                    line.generation, line.request_id, line.turn_id, dialogue.speech->utterance_id,
                    {source->form_id(), source->origin_plugin(), source->playthrough_id()}, cancellation};
                source_position = source->position();
                if (source->form_id() != 0x14 && audio_.spatial_playback) {
                    spatial_settings = speech_spatial_settings(volume);
                }
            } else if (const auto object_location = resolve_object_speaker(*snapshot, *actor, object_speaker_resolver())) {
                // Item NPC (npc.object.v1): play 3D spatial audio from its world reference (or player pose when carried),
                // without actor mouth hold, lip sync, expression, gesture, or facing.
                speech_owner = build_object_speech_owner(line, dialogue, *actor, *object_location, cancellation);
                source_position = object_location->position;
                animation.reset();
                if (speech_owner && audio_.spatial_playback) {
                    spatial_settings = speech_spatial_settings(volume);
                } else if (!speech_owner) {
                    speaker_id = "narrator";
                }
            }
            const auto* listener = snapshot->effective_listener_pose(core::SnapshotClock::now());
            if (source_position.has_value() && listener != nullptr && audio_.spatial_playback) {
                audio::SpatialScene scene;
                const auto make_pose = [](const core::WorldPose& pose) {
                    const auto& forward = pose.forward().value();
                    const auto& up = pose.up().value();
                    return audio::Pose{{pose.position().x, pose.position().y, pose.position().z},
                                       {forward.x, forward.y, forward.z}, {up.x, up.y, up.z}, 1};
                };
                const auto listener_pose = make_pose(*listener);
                const auto view = snapshot->variant() == core::RuntimeVariant::vr
                                      ? audio::RuntimeView::vr
                                      : audio::RuntimeView::flat;
                (void)scene.update_listener(view, listener_pose,
                                            view == audio::RuntimeView::vr
                                                ? std::optional{listener_pose}
                                                : std::nullopt,
                                            1);
                (void)scene.set_source(speaker_id,
                                       {source_position->x, source_position->y, source_position->z});
                if (const auto azimuth = scene.azimuth_sine(speaker_id)) {
                    pan = static_cast<float>(audio_.invert_heading ? -*azimuth : *azimuth);
                }
                if (const auto distance = scene.distance_to(speaker_id)) {
                    const auto interior = snapshot->world().has_value() && snapshot->world()->interior;
                    const auto maximum = std::max(
                        1.0, static_cast<double>(interior
                                                     ? interior_distance_
                                                     : exterior_distance_));
                    const auto dropoff = static_cast<double>(
                        interior ? audio_.interior_dropoff_percent
                                 : audio_.exterior_dropoff_percent) / 100.0;
                    const auto scaled_distance = *distance * audio_.distance_scale;
                    volume *= static_cast<float>(
                        std::clamp(1.0 - (scaled_distance / maximum) * dropoff, 0.0, 1.0));
                }
            }
        }
        if (stopped(cancellation)) return;
        if (tasks::TaskLanes::Clock::now() >= deadline) {
            if (dialogue.music_song || (timed_parent && timed_parent->prepare_rechat)) {
                if (caption) caption->mark_delivery(presentation::DialogueDelivery::discarded);
                return;
            }
            notify_("SYNTH voice deadline reached; delivering text only");
            captions_.enqueue(caption);
            return;
        }
        std::function<audio::PlaybackHold()> hold;
        if (speech_owner && !speech_owner->object_speaker) hold = mouth_busy_hold(speech_owner->speaker.form_id, line.generation);
        // A missed overlap window returns to the serial receipt barrier, including a pause during recapture.
        std::function<audio::PlaybackHold()> parent_receipt;
        if (timed_parent && timed_parent->prepare_rechat) {
            parent_receipt = [parent = timed_parent, receipts = speech_receipts_, deadline] {
                if (parent->delivered()) {
                    const auto heard = receipts->settled(parent->generation, parent->request_id, parent->line_id);
                    if (!heard && tasks::TaskLanes::Clock::now() < deadline) return audio::PlaybackHold::wait;
                    if (heard != true) return audio::PlaybackHold::skip;
                }
                return audio::PlaybackHold::none;
            };
        }
        auto facing = (speech_owner && speech_owner->object_speaker)
                          ? nullptr
                          : bind_speech_facing(line, dialogue, *snapshot, cancellation);
        // The flat adapter may also silence the addressed NPC's vanilla voice ([Audio] MuteListenerVoice).
        if (speech_owner && !speech_owner->object_speaker && facing && facing->listener.form_id != 0x14)
            speech_owner->listener = facing->listener;
        const auto parent_state = timed_parent ? timed_parent->delivery->load() : presentation::DialogueDelivery::spoken;
        if (timed_parent && (timed_parent->scene_rejected() || timed_parent->cancellation.is_cancelled() ||
            (parent_state != presentation::DialogueDelivery::spoken && parent_state != presentation::DialogueDelivery::playing))) {
            if (caption) caption->mark_delivery(presentation::DialogueDelivery::discarded);
            return;
        }
        if (!playback_.enqueue(audio::NativeClip{line.generation, line.request_id, line.turn_id,
                                                 dialogue.speech->utterance_id, std::move(speaker_id),
                                                 std::move(shared), volume, pan,
                                                 dialogue.music_song ? 0U : audio_.pre_clip_ms,
                                                 dialogue.music_song ? 0U : audio_.post_clip_ms, cancellation,
                                                 std::move(facing),
                                                 caption, std::move(animation), std::move(speech_owner), std::move(spatial_settings),
                                                 std::move(hold), std::move(timed_parent),
                                                 dialogue.timing == protocol_native::Dialogue::Timing::interrupt,
                                                 std::move(parent_receipt),
                                                 dialogue.music_song_intro,
                                                 dialogue.music_song})) {
            throw std::runtime_error{"native playback queue rejected speech"};
        }
        trace_->record(diagnostics::ConversationStage::audio_queued,line.generation,line.context_sequence,line.request_id,line.line_id);
    }

    struct PoseClock {
        core::SnapshotClock::time_point last{};
        std::uint64_t session{}, token{};
    };

    void refresh_active_speech_spatial(audio::NativeAudioPlayback& lane, PoseClock& pose,
                                       std::uint64_t generation, runtime::IFalloutRuntime& runtime) {
        const auto request = lane.active_spatial_request(generation);
        if (!request) {
            pose = {};
            return;
        }
        const auto now = core::SnapshotClock::now();
        const bool new_clip = pose.session != request->playback_session || pose.token != request->playback_token;
        if (!new_clip && now - pose.last < std::chrono::milliseconds{50}) return;
        pose = {now, request->playback_session, request->playback_token};
        std::optional<audio::SpatialMix> mix;
        try {
            if (const auto captured = runtime.capture_speech_spatial(request->owner)) {
                const auto& forward = captured->listener_pose.forward().value();
                const auto& up = captured->listener_pose.up().value();
                const auto& listener = captured->listener_pose.position();
                const auto& source = captured->speaker_position;
                mix = audio::spatial_mix(request->settings, {source.x, source.y, source.z},
                    audio::Pose{{listener.x, listener.y, listener.z}, {forward.x, forward.y, forward.z}, {up.x, up.y, up.z}, 1},
                    captured->interior);
                if (mix && audio_.muffle) mix->muffle = captured->muffle;
            }
        } catch (const std::exception&) {}
        // The request's generation and exact clip token are checked again after native capture.
        (void)lane.set_spatial_mix(*request, mix, generation);
    }

    const config::AudioConfig audio_;
    const std::uint32_t interior_distance_;
    const std::uint32_t exterior_distance_;
    SynthClient& client_;
    tasks::TaskLanes& network_;
    const core::CancellationToken session_;
    const std::atomic_bool& terminal_;
    const std::shared_ptr<diagnostics::ConversationTrace> trace_;
    const Notify notify_;
    const HeardReceipt heard_receipt_;
    // Declared before the lane: activity, captions, playback and the outbox outlive every task copy.
    std::atomic_size_t speech_jobs_{};
    std::shared_ptr<SpeechReceiptOutbox> speech_receipts_{std::make_shared<SpeechReceiptOutbox>()};
    audio::NativeAudioPlayback playback_;
    LineTiming line_timing_; // Game thread only.
    audio::NativeAudioPlayback rechat_voice_{1}; // Borrower must retire before playback_ releases XAudio2.
    std::mutex filler_mutex_;
    std::atomic<std::shared_ptr<FillerAdmission>> filler_{};
    std::unique_ptr<tasks::TaskLanes> filler_lane_;
    [[nodiscard]] ObjectSpeakerResolver object_speaker_resolver() const {
        std::scoped_lock lock{resolver_mutex_};
        return object_speaker_resolver_;
    }
    [[nodiscard]] ObjectLineEndedHook object_line_ended_hook() const {
        std::scoped_lock lock{resolver_mutex_};
        return object_line_ended_hook_;
    }

    mutable std::mutex resolver_mutex_;
    ObjectSpeakerResolver object_speaker_resolver_;
    ObjectLineEndedHook object_line_ended_hook_;
    struct TypedEcho final {
        core::CancellationToken owner;
        std::string text;
        LineTiming::Clock::time_point sent_at{};
    };

    [[nodiscard]] std::optional<LineTiming::Clock::time_point> consume_typed_echo(
        const core::CancellationToken& cancellation, std::string_view text) {
        std::scoped_lock lock{player_mutex_};
        std::erase_if(typed_echoes_, [](const TypedEcho& entry) {
            return entry.owner.is_cancelled();
        });
        const auto found = std::ranges::find_if(typed_echoes_, [&](const TypedEcho& entry) {
            return entry.text == text &&
                (cancellation.same_owner(entry.owner) || cancellation.child_of(entry.owner));
        });
        if (found == typed_echoes_.end()) return std::nullopt;
        const auto sent_at = found->sent_at;
        typed_echoes_.erase(found);
        return sent_at;
    }

    struct SpeechOrderState final {
        std::mutex mutex;
        std::condition_variable cv;
        std::set<std::uint64_t> active;
        std::uint64_t next_seq{1};
    };

    struct SpeechOrderTicket final {
        std::shared_ptr<SpeechOrderState> state;
        std::uint64_t seq{};
        ~SpeechOrderTicket() { release(); }
        void release() noexcept {
            if (!state || seq == 0) return;
            {
                std::scoped_lock lock{state->mutex};
                state->active.erase(seq);
            }
            state->cv.notify_all();
            seq = 0;
        }
    };

    [[nodiscard]] std::shared_ptr<SpeechOrderTicket> make_speech_order_ticket() {
        auto ticket = std::make_shared<SpeechOrderTicket>();
        ticket->state = speech_order_;
        std::scoped_lock lock{speech_order_->mutex};
        ticket->seq = speech_order_->next_seq++;
        speech_order_->active.insert(ticket->seq);
        return ticket;
    }

    [[nodiscard]] bool wait_speech_order(const SpeechOrderTicket& ticket,
                                         const core::CancellationToken& cancellation) {
        auto wake = [state = ticket.state] {
            {
                std::scoped_lock lock{state->mutex};
            }
            state->cv.notify_all();
        };
        auto reg_turn = cancellation.on_cancel(wake);
        auto reg_session = session_.on_cancel(wake);
        std::unique_lock lock{ticket.state->mutex};
        ticket.state->cv.wait(lock, [&] {
            return stopped(cancellation) || session_.is_cancelled() ||
                ticket.state->active.empty() || *ticket.state->active.begin() == ticket.seq;
        });
        return !stopped(cancellation) && !session_.is_cancelled();
    }

    std::mutex player_mutex_;
    std::vector<std::weak_ptr<const presentation::DialogueCaption>> queued_players_;
    std::deque<TypedEcho> typed_echoes_;
    presentation::DialogueCaptions captions_;
    presentation::DialogueCaptions::Caption failed_playback_caption_;
    PoseClock primary_pose_, rechat_pose_;
    std::uint64_t last_generation_{}; // Game thread only.
    bool mixing_{}; // Game thread only.
    std::shared_ptr<SpeechOrderState> speech_order_{std::make_shared<SpeechOrderState>()};
    // Two delivery workers overlap sentence downloads while SpeechOrderTicket preserves strict playback order.
    tasks::TaskLanes speech_{{tasks::LaneConfig{"speech", 16, 4, 3}}, 2};
};

}  // namespace synth::client
