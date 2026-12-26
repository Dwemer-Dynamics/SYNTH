#pragma once

#include "client/context_publication.hpp"
#include "client/dialogue_requests.hpp"
#include "client/observed_event_delivery.hpp"
#include "client/player_dialogue.hpp"
#include "client/synth_client.hpp"
#include "core/config.hpp"
#include "context/context.hpp"
#include "core/snapshot.hpp"
#include "media_capture/window_capture.hpp"
#include "media_fetch/media_fetch.hpp"
#include "targeting/targeting.hpp"
#include "core/task_lanes.hpp"

#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
#include <REX/REX.h>
#endif

#include <algorithm>
#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <cstdio>
#include <exception>
#include <functional>
#include <future>
#include <memory>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <string>
#include <unordered_map>
#include <utility>
#include <variant>
#include <vector>

namespace synth::client {

// Owns one session's PipVision capture request: mode and subject validation (the pointed subject is
// resolved by the session per call; the nearest describing NPC here), the copied nearby audience and
// world, the frozen pixel buffer, and the network task that encodes, hashes and uploads the image,
// publishes context, sends the visual capture and, for "describe", requests the subject's reaction
// and advances the save frontier. Manual work can preempt a cancelled automatic portrait. Use PipVision
// (action.use_pipvision) shares the same freeze, upload and bound reaction: begin_action() freezes the
// action actor's frame from the action pump and describe_action() runs on that action's worker.
// A background place look ("place_describe", vision.place_background.v1) names no subject, shows no
// notice on success and asks for no reaction; PlaceVision decides when the session submits one.
// A background NPC look ("npc_describe", vision.npc_background.v1) is the same for one named NPC; NpcVision picks it.
// An NPC view picture ("npc_view", vision.npc_view.v1) is of what its subject sees, under the same rules; NpcView picks it.
//
// The session keeps the flat/VR hotkey entry, selected-actor targeting, player turn replacement
// (passed per call and invoked at most once, only for "describe") and response line routing. The
// existing window capture primitive freezes pixels on the game thread at the same point as before;
// encoding and upload run only on the worker.
//
// Locks: none of its own. visual_tasks_ is an admission counter released by the task guard; the
// worker holds no lock across encoding, HTTP or a callback.
//
// Lifetimes: the borrowed configuration, client, network lane, response accounting, context
// publication, dialogue, observed-event owner and flags outlive this object; the session declares
// it after them. Its network task captures this object, the copied snapshot, identities, world and
// the shared immutable pixel buffer; its line callback routes into the session. The session joins
// the network lane in its destructor body before any member is destroyed; a rejected, expired or
// discarded task is destroyed unrun and releases both visual_tasks_ and the response count once.
class VisualCapture final {
public:
    using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
    using Notify = std::function<void(std::string)>;
    // Session response routing for the "describe" reaction's lines.
    using LineSink = std::function<void(const protocol_native::Line&, const Snapshot&, const core::CancellationToken&)>;

    struct Dependencies final {
        const config::Config& configuration;
        SynthClient& client;
        tasks::TaskLanes& network;
        DialogueRequests& requests;
        ContextPublication& context;
        PlayerDialogue& dialogue;
        ObservedEventDelivery& observations;
        const std::atomic_bool& terminal;
        const std::atomic_bool& paused;
        const std::atomic_bool& halting;
        core::CancellationToken session;
        LineSink line;
        Notify notify;
    };

    explicit VisualCapture(Dependencies dependencies)
        : configuration_{dependencies.configuration},
          client_{dependencies.client},
          network_{dependencies.network},
          requests_{dependencies.requests},
          context_{dependencies.context},
          dialogue_{dependencies.dialogue},
          observations_{dependencies.observations},
          terminal_{dependencies.terminal},
          paused_{dependencies.paused},
          halting_{dependencies.halting},
          session_{std::move(dependencies.session)},
          line_{std::move(dependencies.line)},
          notify_{std::move(dependencies.notify)} {
        if (!line_ || !notify_) throw std::invalid_argument{"visual capture requires line and notification sinks"};
    }

    VisualCapture(const VisualCapture&) = delete;
    VisualCapture& operator=(const VisualCapture&) = delete;

    // Send the worker JPEG back to the pump for final actor and appearance checks.
    [[nodiscard]] std::future<std::shared_ptr<const media_capture::CapturedImage>> encode_isolated_portrait(
        media_capture::CapturedPixels pixels, const core::CancellationToken& turn, tasks::TaskLanes::Deadline deadline) {
        using Image = std::shared_ptr<const media_capture::CapturedImage>;
        auto encode = std::make_shared<std::packaged_task<Image()>>([pixels = std::move(pixels)] {
            return std::make_shared<const media_capture::CapturedImage>(media_capture::encode_jpeg(pixels));
        });
        auto result = encode->get_future();
        if (network_.try_submit("network", tasks::TaskClass::current_turn, deadline, turn,
                [encode](const core::CancellationToken& token) {
                    if (!token.is_cancelled()) (*encode)();
                }) != tasks::SubmitResult::accepted) return {};
        return result;
    }

    // Committed outcome of an NPC portrait capture delivered after the server response or cancellation.
    struct PortraitResult final {
        bool succeeded{};
        bool kept{};
        bool cancelled{};
        std::string media_id;
    };
    using PortraitComplete = std::function<void(PortraitResult)>;

    // Only the immutable image may cross to the worker. The revision check runs on the game thread.
    struct IsolatedFrame final {
        std::shared_ptr<const media_capture::CapturedImage> image;
        std::function<bool()> current;
    };

    // Bind subject/context and freeze pixels on the pump; encode/hash/upload only on the worker.
    // `pointed` resolves the session's pointed subject for "npc_portrait"; `begin_turn` replaces the
    // player turn for "describe". Each is invoked at most once, during this call.
    // Automatic background portraits MUST supply an isolated Afterglow frame (never raw window capture).
    template <class Pointed, class BeginTurn>
    [[nodiscard]] bool submit(Snapshot snapshot, std::string interaction_mode, Pointed&& pointed, BeginTurn&& begin_turn,
                              core::CancellationToken automatic = {}, media_capture::WindowReader read_window = nullptr,
                              IsolatedFrame isolated = {}, bool only_if_missing = false,
                              PortraitComplete on_portrait_complete = {}) {
        const bool background_portrait = automatic.generation().valid();
        if (background_portrait && (!isolated.image || interaction_mode != "npc_portrait" || !automatic.child_of(session_) ||
            automatic.is_cancelled() || !snapshot || snapshot->variant() != core::RuntimeVariant::flat || active())) return false;
        if (!snapshot || snapshot->generation() != session_.generation() || !client_.ready() ||
            terminal_.load(std::memory_order_acquire) ||
            paused_.load(std::memory_order_acquire) || halting_.load(std::memory_order_acquire)) {
            return false;
        }
        const bool player_portrait = interaction_mode == "player_portrait";
        if (isolated.image && ((interaction_mode != "npc_portrait" && !player_portrait) ||
            snapshot->variant() != core::RuntimeVariant::flat || !client_.isolated_portrait_ready() ||
            !isolated.current)) return false;
        // Admission is game-thread-only; a worker only releases this lifetime counter.
        if (visual_tasks_.load(std::memory_order_acquire) != 0) {
            if (background_mode(interaction_mode)) {
                log_background(interaction_mode, "refused", "another capture is active");
            } else if (!player_portrait && !background_portrait) {
                notify_("SYNTH PipVision capture is still processing");
            }
            return false;
        }
        std::optional<protocol_native::Identity> subject;
        if (player_portrait) {
            if (!isolated.image) return false;
            subject = identity(snapshot->player());
        } else if (interaction_mode == "npc_portrait") {
            subject = std::forward<Pointed>(pointed)(*snapshot);
            if (!subject) {
                notify_("SYNTH PipVision: target an NPC first");
                return false;
            }
        } else if (interaction_mode == "describe") {
            if (auto target = nearest_subject(*snapshot)) subject = identity(*target);
            if (!subject) {
                notify_("SYNTH PipVision: no nearby NPC can describe the scene");
                return false;
            }
        } else if (interaction_mode == "place_describe") {
            if (!client_.place_vision_ready()) {
                log_background(interaction_mode, "refused", "place_vision grant not negotiated (check VISION_BACKGROUND_PLACES on server)");
                return false;
            }
        } else if (interaction_mode == "npc_describe") {
            if (!client_.npc_vision_ready()) {
                log_background(interaction_mode, "refused", "npc_vision grant not negotiated (check VISION_BACKGROUND_NPCS on server)");
                return false;
            }
            subject = std::forward<Pointed>(pointed)(*snapshot);
            if (!subject) {
                log_background(interaction_mode, "refused", "no eligible subject");
                return false;
            }
        } else if (interaction_mode == "npc_view") {
            if (!client_.npc_view_ready()) {
                log_background(interaction_mode, "refused", "npc_view grant not negotiated");
                return false;
            }
            subject = std::forward<Pointed>(pointed)(*snapshot);
            if (!subject) {
                log_background(interaction_mode, "refused", "no eligible subject");
                return false;
            }
        } else if (interaction_mode != "store_only") {
            return false;
        }

        const bool is_background_capture = background_mode(interaction_mode);
        const std::string background_mode_name = is_background_capture ? interaction_mode : std::string{};
        auto frozen = freeze(std::move(snapshot), std::move(interaction_mode), std::move(subject),
                             background_portrait ? read_window : nullptr, isolated.image);
        if (!frozen) return false;
        if (background_mode(frozen->interaction_mode)) {
            const auto target_label = frozen->subject && !frozen->subject->display_name.empty()
                ? frozen->subject->display_name
                : (frozen->world ? frozen->world->location : std::string{"unknown"});
            log_background(frozen->interaction_mode, "triggered", target_label);
        }
        if (isolated.image && (!isolated.current() || !client_.isolated_portrait_ready())) return false;
        const auto deadline = tasks::TaskLanes::Clock::now() +
                              std::chrono::milliseconds{request_timeout_ms() * 2ULL};
        const auto background_look = background_mode(frozen->interaction_mode);
        // A background look must not die on a turn an autochat departure or a failed reply already cancelled.
        auto turn = background_portrait ? automatic : frozen->interaction_mode == "describe"
            ? std::forward<BeginTurn>(begin_turn)(frozen->subject ? actor_key(*frozen->subject) : std::string{})
            : (background_look || player_portrait) ? dialogue_.background_turn() : dialogue_.current_turn();
        // A menu must permanently revoke even an upload that is still waiting for the network lane.
        if (isolated.image) {
            isolated_upload_.emplace(turn);
            turn = isolated_upload_->token();
        }
        const auto claimed = frozen->subject;
        struct PortraitCompletionGuard final {
            explicit PortraitCompletionGuard(PortraitComplete cb) : callback{std::move(cb)} {}
            PortraitComplete callback;
            std::atomic_bool delivered{false};

            void deliver(PortraitResult result) noexcept {
                if (!delivered.exchange(true, std::memory_order_acq_rel) && callback) {
                    callback(std::move(result));
                }
            }

            void disarm() noexcept {
                delivered.store(true, std::memory_order_release);
            }

            ~PortraitCompletionGuard() {
                if (!delivered.exchange(true, std::memory_order_acq_rel) && callback) {
                    callback(PortraitResult{.succeeded = false, .kept = false, .cancelled = true, .media_id = {}});
                }
            }
        };
        auto completion_guard = on_portrait_complete
            ? std::make_shared<PortraitCompletionGuard>(std::move(on_portrait_complete))
            : std::shared_ptr<PortraitCompletionGuard>{};
        const auto accepted = network_.try_submit(
            "network", background_portrait ? tasks::TaskClass::background : tasks::TaskClass::current_turn, deadline, turn,
            tasks::TaskLanes::track_activity(background_portrait ? automatic_tasks_ : visual_tasks_,
            requests_.track_response(
            [this, frozen = std::move(*frozen), deadline, background_portrait, only_if_missing,
             completion_guard](const core::CancellationToken& cancellation) mutable {
                if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) {
                    if (completion_guard) {
                        completion_guard->deliver(PortraitResult{.succeeded = false, .kept = false, .cancelled = true, .media_id = {}});
                    }
                    return;
                }

                try {
                    // Held from the context publish through the reaction, as one context turn.
                    std::unique_lock<std::recursive_mutex> context_turn;
                    bool was_cancelled = false;
                    const auto described = describe(frozen, cancellation, deadline, context_turn, {},
                                                    background_portrait, only_if_missing, &was_cancelled);
                    if (!described || (frozen.isolated && cancellation.is_cancelled())) {
                        if (completion_guard) {
                            completion_guard->deliver(PortraitResult{
                                .succeeded = false,
                                .kept = false,
                                .cancelled = was_cancelled || cancellation.is_cancelled(),
                                .media_id = {},
                            });
                        }
                        return;
                    }
                    const bool is_npc_portrait = frozen.interaction_mode == "npc_portrait";
                    const bool portrait_kept = described->code == "portrait_kept";
                    const std::string committed_media_id = described->portrait_media ? described->portrait_media->media_id : std::string{};
                    const bool portrait_committed = !is_npc_portrait || (!committed_media_id.empty() && !portrait_kept);
                    if (completion_guard) {
                        completion_guard->deliver(PortraitResult{
                            .succeeded = !is_npc_portrait || !committed_media_id.empty() || portrait_kept,
                            .kept = portrait_kept,
                            .cancelled = false,
                            .media_id = committed_media_id,
                        });
                    }
                    if (background_portrait) return;
                    if (is_npc_portrait && !portrait_committed) {
                        const auto subject_name = frozen.subject ? frozen.subject->display_name : std::string{};
                        notify_(subject_name.empty()
                                    ? std::string{"SYNTH PipVision: NPC portrait could not be updated."}
                                    : "SYNTH PipVision: the portrait of " + subject_name + " could not be updated.");
                        return;
                    }
                    if (frozen.interaction_mode == "describe" && frozen.subject && !react(frozen, *described, cancellation)) return;
                    if (background_mode(frozen.interaction_mode) || frozen.interaction_mode == "player_portrait") return;
                    notify_(is_npc_portrait
                                ? "SYNTH PipVision NPC portrait updated"
                                : frozen.interaction_mode == "describe"
                                      ? "SYNTH PipVision scene described"
                                      : "SYNTH PipVision scene captured");
                } catch (const std::exception& error) {
                    if (completion_guard) {
                        completion_guard->deliver(PortraitResult{
                            .succeeded = false,
                            .kept = false,
                            .cancelled = cancellation.is_cancelled(),
                            .media_id = {},
                        });
                    }
                    if (background_mode(frozen.interaction_mode)) {
                        log_background(frozen.interaction_mode, "error", error.what());
                    } else if ((!background_portrait && !frozen.isolated) || !cancellation.is_cancelled()) {
                        notify_(std::string{"SYNTH PipVision: "} + error.what());
                    }
                }
            })));
        if (accepted != tasks::SubmitResult::accepted) {
            if (completion_guard) completion_guard->disarm();
            if (background_look) {
                log_background(background_mode_name, "refused", "network queue full");
            } else {
                notify_("SYNTH PipVision queue is full");
            }
            return false;
        }
        // Background captures leave external asks alone.
        if (!background_look && !background_portrait && !player_portrait) dialogue_.claim_external(claimed ? std::optional{actor_key(*claimed)} : std::nullopt);
        return true;
    }

    // Game thread only. Cancel the portrait child without interrupting its dialogue turn.
    void cancel_isolated_upload() noexcept {
        if (isolated_upload_) {
            if (active()) isolated_upload_->cancel();
            isolated_upload_.reset();
        }
    }

    // Game thread: whether a capture is still being taken, uploaded or described.
    [[nodiscard]] bool active() const noexcept { return visual_tasks_.load() != 0 || automatic_tasks_.load() != 0; }

    // Game thread: the server's reason for not describing the last npc_view capture, once.
    enum class ViewRefusal : std::uint8_t { none, fresh, limit };
    [[nodiscard]] ViewRefusal take_view_refusal() noexcept { return view_refusal_.exchange(ViewRefusal::none); }

    // Game thread (BackgroundVision follower equipment invalidation): computes a stable worn-equipment
    // fingerprint per teammate/follower and returns the lowercase server NPC keys ("playthrough|plugin|0xform")
    // whose equipment or Power Armor state changed since the prior observation.
    [[nodiscard]] std::vector<std::string> observe_follower_equipment(const core::RuntimeSnapshot& snapshot) {
        std::vector<std::string> changed;
        for (const auto& actor : snapshot.actors()) {
            if (!actor.teammate() || actor.form_id() == 0 || actor.form_id() == 0x14 ||
                actor.origin_plugin().empty() || actor.playthrough_id().empty()) continue;
            auto key = follower_vision_key(actor);
            auto fp = equipment_fingerprint(actor);
            auto [it, inserted] = follower_equipment_.try_emplace(key, fp);
            if (!inserted && it->second != fp) {
                it->second = std::move(fp);
                changed.push_back(std::move(key));
            }
        }
        return changed;
    }

    void clear_follower_equipment_cache() noexcept { follower_equipment_.clear(); }

private:
    // A capture that shows no notice on success and asks for no reaction.
    [[nodiscard]] static bool background_mode(std::string_view mode) noexcept {
        return mode == "place_describe" || mode == "npc_describe" || mode == "npc_view";
    }

    // Concise diagnostic log for background vision lifecycle (compiled out in engine-free unit test builds).
    static void log_background([[maybe_unused]] std::string_view mode,
                               [[maybe_unused]] std::string_view event,
                               [[maybe_unused]] std::string_view detail) {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
        REX::INFO("SYNTH PipVision background [{}] {}: {}", mode, event, detail);
#endif
    }

    // Everything one capture's worker needs, copied and frozen on the game thread.
    struct Frozen final {
        Snapshot snapshot;
        std::string interaction_mode;
        std::shared_ptr<const media_capture::CapturedPixels> pixels;
        std::optional<protocol_native::WorldState> world;
        std::optional<protocol_native::Identity> subject;
        std::vector<protocol_native::Identity> nearby;
        std::string perspective;
        std::shared_ptr<const media_capture::CapturedImage> isolated;
    };

    // A capture the server accepted: the context it is bound to, its id, optional code, and committed portrait media.
    struct Described final {
        ContextBinding binding;
        std::string capture_id;
        std::string code;
        std::optional<protocol_native::Media> portrait_media;
    };

public:
    // Use PipVision (action.use_pipvision): one frozen frame of the action's actor, holding the one-capture admission
    // until it is destroyed. The action worker owns it; the session joins that worker before this object is destroyed.
    struct ActionCapture final {
        Frozen frozen;
        std::shared_ptr<void> admission;
    };

    // Game thread, from the action pump. Refused (with the reason) while another capture runs, the session is paused,
    // halting or a menu is open, or when the actor is absent, dead or disabled in this frame or the load changed since
    // the action arrived. Otherwise freezes one frame with that actor as the subject (not the nearest NPC).
    [[nodiscard]] std::variant<ActionCapture, std::string> begin_action(Snapshot snapshot, core::RuntimeGeneration issued,
                                                                        const protocol_native::Identity& actor, bool menu_open) {
        if (!snapshot || snapshot->generation() != session_.generation() || snapshot->generation() != issued)
            return std::string{"refused: the game load changed"};
        if (!client_.ready() || terminal_.load(std::memory_order_acquire) || paused_.load(std::memory_order_acquire) ||
            halting_.load(std::memory_order_acquire) || menu_open)
            return std::string{"refused: a menu is open or dialogue is paused"};
        if (active()) return std::string{"refused: another PipVision capture is running"};
        std::optional<protocol_native::Identity> subject;
        for (const auto& candidate : snapshot->actors()) {
            if (actor_key(identity(candidate)) != actor_key(actor)) continue;
            if (subject || !candidate.alive() || candidate.disabled()) return std::string{"refused: the NPC is gone"};
            subject = identity(candidate);
        }
        if (!subject) return std::string{"refused: the NPC is gone"};
        auto frozen = freeze(std::move(snapshot), "action_describe", std::move(subject));
        if (!frozen) return std::string{"refused: the NPC is gone"};
        visual_tasks_.fetch_add(1, std::memory_order_acq_rel);
        return ActionCapture{std::move(*frozen), std::shared_ptr<void>{nullptr, [this](void*) {
            visual_tasks_.fetch_sub(1, std::memory_order_acq_rel);
        }}};
    }

    // Action worker. Describes the action's capture under its action id. Empty when the capture failed or was cancelled
    // (a notice says why). On success the returned reaction asks the actor to answer about it; the caller runs it only
    // after the action result is delivered, because the reaction starts a newer turn.
    [[nodiscard]] std::optional<std::function<void()>> describe_action(ActionCapture& capture, const std::string& action_id,
                                                                       const core::CancellationToken& cancellation) {
        const auto deadline = tasks::TaskLanes::Clock::now() + std::chrono::milliseconds{request_timeout_ms() * 2ULL};
        try {
            std::unique_lock<std::recursive_mutex> context_turn;
            const auto described = describe(capture.frozen, cancellation, deadline, context_turn, action_id);
            if (!described) return std::nullopt;
            return std::function<void()>{[this, frozen = capture.frozen, described = *described, cancellation] {
                try {
                    if (react(frozen, described, cancellation)) notify_("SYNTH PipVision scene described");
                } catch (const std::exception& error) {
                    notify_(std::string{"SYNTH PipVision: "} + error.what());
                }
            }};
        } catch (const std::exception& error) {
            notify_(std::string{"SYNTH PipVision: "} + error.what());
            return std::nullopt;
        }
    }

private:
    // Game thread: copy the nearby audience and world and freeze the pixels. Empty when the subject cannot be enriched.
    [[nodiscard]] std::optional<Frozen> freeze(Snapshot snapshot, std::string interaction_mode,
                                               std::optional<protocol_native::Identity> subject,
                                               media_capture::WindowReader read_window = nullptr,
                                               std::shared_ptr<const media_capture::CapturedImage> isolated = {}) {
        if (subject && interaction_mode != "player_portrait" && !observations_.enrich_selected_actor(snapshot, *subject)) {
            if (background_mode(interaction_mode)) {
                log_background(interaction_mode, "refused", "freeze/enrichment failed");
            }
            return std::nullopt;
        }
        std::vector<protocol_native::Identity> nearby;
        const auto hearing_distance = snapshot->world() && snapshot->world()->interior
            ? configuration_.activation.interior_hearing_distance
            : configuration_.activation.exterior_hearing_distance;
        nearby.reserve(std::min<std::size_t>(snapshot->actors().size(), 16));
        const bool flat = snapshot->variant() == core::RuntimeVariant::flat;
        for (const auto& actor : snapshot->actors()) {
            // Every flat portrait, background NPC look or view belongs to one subject. A camera fallback must not add bystanders.
            if ((flat && (interaction_mode == "npc_portrait" || interaction_mode == "npc_describe" || interaction_mode == "npc_view")) || nearby.size() == 16) break;
            if (((subject && actor_key(identity(actor)) == actor_key(*subject)) ||
                 targeting::distance(snapshot->player_pose().position(), actor.position()) <= hearing_distance) &&
                targeting::dialogue_actor_available(actor)) {
                nearby.push_back(identity(actor));
            }
        }
        std::optional<protocol_native::WorldState> world;
        if (snapshot->world()) {
            world = protocol_native::WorldState{
                snapshot->world()->location, snapshot->world()->cell, snapshot->world()->worldspace,
                snapshot->world()->weather, snapshot->world()->interior,
                snapshot->world()->game_time_ticks};
        }
        // Keep the context binding, but the image has no nearby audience or camera perspective.
        if (isolated) return Frozen{std::move(snapshot), std::move(interaction_mode), {},
                                    std::move(world), std::move(subject), {}, "isolated", std::move(isolated)};
        // Share one immutable buffer through std::function copies, not many 128 MB pixel copies.
        auto pixels = std::make_shared<const media_capture::CapturedPixels>(
            media_capture::capture_game_window_pixels(read_window, flat && interaction_mode == "npc_portrait"));
        const auto perspective = snapshot->variant() == core::RuntimeVariant::vr ? "hmd" : "first_person";
        return Frozen{std::move(snapshot), std::move(interaction_mode), std::move(pixels), std::move(world),
                      std::move(subject), std::move(nearby), perspective};
    }

    // Worker: encode, hash and upload the image, publish its context and send the capture (naming the action id for
    // Use PipVision). Empty after a notice when it failed, or silently when it was cancelled or ran out of time.
    // `context_turn` takes the client's context turn before the publish; the caller decides how long to hold it.
    [[nodiscard]] std::optional<Described> describe(Frozen& frozen, const core::CancellationToken& cancellation,
                                                    tasks::TaskLanes::Deadline deadline,
                                                    std::unique_lock<std::recursive_mutex>& context_turn,
                                                    const std::string& action_id = {}, bool background_portrait = false,
                                                    bool only_if_missing = false, bool* was_cancelled = nullptr) {
        const auto mark_cancelled = [&]() noexcept {
            if (was_cancelled) *was_cancelled = true;
        };
        const auto window = frozen.isolated ? media_capture::CapturedImage{} : media_capture::encode_jpeg(*frozen.pixels);
        const auto& image = frozen.isolated ? *frozen.isolated : window;
        frozen.pixels.reset();
        if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
            tasks::TaskLanes::Clock::now() >= deadline) {
            if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) mark_cancelled();
            return std::nullopt;
        }
        const auto sha256 = media_fetch::sha256_hex(image.bytes);
        protocol_native::Media media{"media/" + sha256, image.content_type, sha256,
                                     static_cast<std::uint64_t>(image.bytes.size())};
        std::string body(reinterpret_cast<const char*>(image.bytes.data()), image.bytes.size());
        if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
            tasks::TaskLanes::Clock::now() >= deadline) {
            if (cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire)) mark_cancelled();
            return std::nullopt;
        }
        SynthClient::PortraitUpload receipt;
        auto* isolated = frozen.isolated ? &receipt : nullptr;
        const auto stopped = [this, &cancellation, portrait = isolated != nullptr] {
            return cancellation.is_cancelled() || terminal_.load(std::memory_order_acquire) ||
                (portrait && (!client_.isolated_portrait_ready() || halting_.load()));
        };
        if (stopped()) {
            mark_cancelled();
            return std::nullopt;
        }
        const auto upload = client_.upload_media(media, std::move(body), stopped, isolated);
        if (!upload.delivered() || upload.response.status < 200 || upload.response.status >= 300) {
            if (upload.failure == TransportFailure::cancelled || stopped()) mark_cancelled();
            if (background_mode(frozen.interaction_mode)) {
                log_background(frozen.interaction_mode, "failed", "media upload status=" + std::to_string(upload.response.status));
            } else if ((!background_portrait && !frozen.isolated) || !cancellation.is_cancelled()) {
                notify_("SYNTH PipVision image upload failed");
            }
            return std::nullopt;
        }
        context_turn = client_.begin_context_turn();
        if (stopped()) {
            mark_cancelled();
            return std::nullopt;
        }
        const auto context_outcome = context_.publish(frozen.snapshot, frozen.subject, cancellation);
        if (context_outcome.status != RequestStatus::complete) {
            if (context_outcome.status == RequestStatus::cancelled || stopped()) mark_cancelled();
            if (background_mode(frozen.interaction_mode)) {
                log_background(frozen.interaction_mode, "failed", "context publish: " + context_outcome.detail);
            } else if ((!background_portrait && !frozen.isolated) || !cancellation.is_cancelled()) {
                notify_("SYNTH PipVision capture context failed: " + context_outcome.detail);
            }
            return std::nullopt;
        }
        // Release the dialogue turn lock before background vision/portrait HTTP calls so slow ITT
        // requests never serialize behind or stall active player dialogue turns.
        if (background_portrait || (frozen.interaction_mode != "describe" && frozen.interaction_mode != "action_describe")) {
            context_turn.unlock();
        }
        const auto outcome = client_.send_visual_capture(
            frozen.interaction_mode, frozen.perspective, media, frozen.world, frozen.subject, frozen.nearby,
            stopped, context_outcome.context_binding, action_id, background_portrait && only_if_missing, isolated);
        if (outcome.status != RequestStatus::complete) {
            if (outcome.status == RequestStatus::cancelled || stopped()) mark_cancelled();
            if (background_mode(frozen.interaction_mode)) {
                log_background(frozen.interaction_mode, "refused", outcome.code.empty() ? outcome.detail : outcome.code + ": " + outcome.detail);
            } else if ((!background_portrait && !frozen.isolated) || !cancellation.is_cancelled()) {
                notify_("SYNTH PipVision failed: " + outcome.detail);
            }
            return std::nullopt;
        }
        if (background_mode(frozen.interaction_mode)) {
            log_background(frozen.interaction_mode, outcome.code.empty() ? "stored" : "skipped",
                outcome.code.empty() ? outcome.capture_id : outcome.code);
        }
        if (frozen.interaction_mode == "npc_view" && (outcome.code == "view_fresh" || outcome.code == "view_limit"))
            view_refusal_.store(outcome.code == "view_fresh" ? ViewRefusal::fresh : ViewRefusal::limit);
        return Described{context_outcome.context_binding, outcome.capture_id, outcome.code, outcome.portrait_media};
    }

    // Worker: the subject's reaction bound to the described capture, then the save checkpoint. False after a notice.
    [[nodiscard]] bool react(const Frozen& frozen, const Described& described, const core::CancellationToken& cancellation) {
        const auto reaction = client_.trigger(
            "external_reaction", *frozen.subject,
            [this, snapshot = frozen.snapshot, cancellation](const protocol_native::Line& line) {
                line_(line, snapshot, cancellation);
            }, std::nullopt,
            "Describe the bound PipVision capture naturally from your own point of view.",
            described.binding, described.capture_id);
        if (reaction.status != RequestStatus::complete) {
            notify_("SYNTH PipVision description dialogue failed");
            return false;
        }
        // The original snapshot predates the accepted visual result. Advance the
        // co-save frontier after completion without inventing a new game observation.
        const auto checkpoint = context_.publish(frozen.snapshot, frozen.subject, cancellation);
        if (checkpoint.status != RequestStatus::complete) {
            notify_("SYNTH PipVision described; save checkpoint is not acknowledged");
            return false;
        }
        return true;
    }

    [[nodiscard]] std::optional<context::TargetContext> nearest_subject(const core::RuntimeSnapshot& snapshot) const {
        const context::PlaythroughIdentity playthrough{snapshot.player().playthrough_id()};
        const auto eligible = [](const core::ActorSnapshot& actor) {
            return targeting::dialogue_actor_available(actor);
        };
        return targeting::select_nearest(
                   snapshot, playthrough, snapshot.player_pose().position(),
                   configuration_.activation.automatic_hearing_distance, eligible)
            .target;
    }

    [[nodiscard]] static protocol_native::Identity identity(const core::ActorSnapshot& actor) {
        return PlayerDialogue::identity(actor);
    }
    [[nodiscard]] static protocol_native::Identity identity(const context::TargetContext& actor) {
        return PlayerDialogue::identity(actor);
    }
    [[nodiscard]] static std::string actor_key(const protocol_native::Identity& actor) {
        return PlayerDialogue::actor_key(actor);
    }
    [[nodiscard]] std::uint64_t request_timeout_ms() const noexcept {
        return static_cast<std::uint64_t>(configuration_.behavior.ai_response_timeout_seconds) * 1000ULL;
    }

    [[nodiscard]] static std::string follower_vision_key(const core::ActorSnapshot& actor) {
        char form[16]{};
        std::snprintf(form, sizeof(form), "0x%08x", actor.form_id());
        std::string key = actor.playthrough_id() + "|" + actor.origin_plugin() + "|" + form;
        std::ranges::transform(key, key.begin(), [](unsigned char c) {
            return static_cast<char>(c >= 'A' && c <= 'Z' ? c + 32 : c);
        });
        return key;
    }

    [[nodiscard]] static std::string equipment_fingerprint(const core::ActorSnapshot& actor) {
        std::string fp = actor.in_power_armor() ? "pa:1" : "pa:0";
        if (actor.inventory_observation() == "unavailable") return fp;
        std::vector<std::string> worn;
        for (const auto& item : actor.inventory()) {
            if (!item.equipped) continue;
            char buf[32]{};
            std::snprintf(buf, sizeof(buf), "%08x", item.form_id);
            worn.push_back(item.origin_plugin + ":" + buf);
        }
        std::ranges::sort(worn);
        for (const auto& entry : worn) {
            fp.push_back('|');
            fp += entry;
        }
        return fp;
    }

    const config::Config& configuration_;
    SynthClient& client_;
    tasks::TaskLanes& network_;
    DialogueRequests& requests_;
    ContextPublication& context_;
    PlayerDialogue& dialogue_;
    ObservedEventDelivery& observations_;
    const std::atomic_bool& terminal_;
    const std::atomic_bool& paused_;
    const std::atomic_bool& halting_;
    const core::CancellationToken session_;
    LineSink line_;
    Notify notify_;
    std::optional<core::CancellationSource> isolated_upload_;
    // A cancelled automatic upload may drain while a manual capture takes priority.
    std::atomic_size_t visual_tasks_{}, automatic_tasks_{};
    std::atomic<ViewRefusal> view_refusal_{ViewRefusal::none};
    std::unordered_map<std::string, std::string> follower_equipment_;
};

}  // namespace synth::client
