#include "fallout/flat/flat_menu.hpp"

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
#include "fallout/adapter_descriptor.hpp"
#include "fallout/flat/prisma_settings_host.hpp"
#include "fallout/flat/prisma_settings_store.hpp"
#include "fallout/flat/FlatInteractInspection.h"
#include "fallout/flat/flat_fallout_runtime.hpp"
#include "fallout/flat/flat_server_page.hpp"
#include "fallout/flat/flat_plugins_view.hpp"
#include "fallout/flat/ExchangeTarget.h"
#include "fallout/flat/FlatCharacterSpawn.h"
#include "fallout/flat/flat_menu_pause.hpp"
#include "features/bgl/BglMapTileService.h"
#include "client/menu_panels.hpp"
#include "features/settings/NpcDirectory.h"
#include "features/settings/KnownNpcBridge.h"
#include "client/menu_creator.hpp"
#include "features/settings/NativeNpcEditor.h"
#include "fallout/flat/FlatNpcTravel.h"
#include "client/menu_diary.hpp"
#include "features/diary/DiaryAudioPlayer.h"
#include "features/bgl/MenuLife.h"
#include "features/narrator/MenuNarrator.h"
#include "client/connection_notice.hpp"
#include "net/winhttp_transport.hpp"
#include "client/plugin_session.hpp"
#include "ui/menu_framework_ui.hpp"
#include <PrismaUI_F4_Modern_API.h>

#include <atomic>
#include <cmath>
#include <condition_variable>
#include <cstring>
#include <deque>
#include <map>
#include <mutex>
#include <thread>

namespace synth::adapters::flat_menu {
static bool create_view();
namespace {
namespace api = PRISMA_UI_FLAT_API;
using Codec = client::MenuBridgeCodec;
using Clock = core::SnapshotClock;

api::ViewAPI views{};
api::InteropAPI interop{};
api::CoreAPI provider{};
api::ControllerAPI controller{};
HMODULE module{};
PrismaView view{};

struct LegacyPrismaV1 {
    virtual PrismaView CreateView(const char* htmlPath, api::OnDomReadyCallback onDomReadyCallback) noexcept = 0;
};
LegacyPrismaV1* legacy_v1{};

// Calling IVPrismaUI1::CreateView directly from SYNTH.dll ensures PrismaUI_F4's caller-module
// attribution records owner='SYNTH.dll' so SYNTH appears in the ESC Prisma Dock with its icon.
PrismaView create_owned_view(const char* path, api::OnDomReadyCallback cb, api::ViewRole role) noexcept {
    PrismaView created = legacy_v1 ? legacy_v1->CreateView(path, cb) : views.CreateView(path, cb);
    if (created && controller.SetViewRole) controller.SetViewRole(created, role);
    return created;
}

std::string url_encode_query(std::string_view input) {
    static constexpr char hex[] = "0123456789ABCDEF";
    std::string out;
    out.reserve(input.size() * 3);
    for (unsigned char c : input) {
        if ((c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') ||
            c == '-' || c == '_' || c == '.' || c == '~') {
            out.push_back(static_cast<char>(c));
        } else {
            out.push_back('%');
            out.push_back(hex[c >> 4]);
            out.push_back(hex[c & 0x0F]);
        }
    }
    return out;
}

// Background HTTP worker for NPC Wheel 8-switch reads/writes and Chat Advanced Spectator toggle.
struct WheelApiWorker final {
    enum class Kind : unsigned char { wheel_get, wheel_patch, spectator_get, spectator_patch };

    struct Job final {
        Kind kind{Kind::wheel_get};
        std::uint64_t opening{0};
        std::uint64_t request{0};
        std::string target;
        std::string key;
        std::string body;
    };

    struct Result final {
        Kind kind{Kind::wheel_get};
        std::uint64_t opening{0};
        std::uint64_t request{0};
        std::string key;
        int status{0};
        std::string body;
    };

    WheelApiWorker(std::string base_url, std::uint32_t timeout_ms)
        : transport{std::make_shared<client::WinHttpTransport>(std::move(base_url), timeout_ms)} {}

    void start(std::shared_ptr<WheelApiWorker> self) {
        std::thread([self = std::move(self)] {
            const client::Cancelled is_cancelled = [self] {
                return self->stopped.load(std::memory_order_acquire);
            };
            for (;;) {
                Job job;
                {
                    std::unique_lock lock{self->mutex};
                    self->cv.wait(lock, [&] {
                        return self->stopped.load(std::memory_order_acquire) || !self->jobs.empty();
                    });
                    if (self->stopped.load(std::memory_order_acquire)) break;
                    job = std::move(self->jobs.front());
                    self->jobs.pop_front();
                }
                Result out;
                out.kind = job.kind;
                out.opening = job.opening;
                out.request = job.request;
                out.key = std::move(job.key);
                try {
                    client::HttpRequest req;
                    req.method = (job.kind == Kind::wheel_patch || job.kind == Kind::spectator_patch)
                                     ? client::HttpMethod::patch
                                     : client::HttpMethod::get;
                    req.target = job.target;
                    req.accept = "application/json";
                    req.timeout_ms = 12000;
                    req.maximum_response_bytes = 64U * 1024U;
                    req.send_server_origin = true;
                    if (req.method == client::HttpMethod::patch) {
                        req.content_type = "application/json";
                        req.body = job.body;
                        req.request_marker = "edit-api";
                    }
                    const auto res = self->transport->send(req, is_cancelled);
                    if (res.delivered()) {
                        out.status = res.response.status;
                        out.body = res.response.body;
                    }
                } catch (const std::exception& error) {
                    REX::WARN("SYNTH wheel_api request failed target={} error={}", job.target, error.what());
                } catch (...) {
                    REX::WARN("SYNTH wheel_api request failed target={} error=unknown", job.target);
                }
                if (self->stopped.load(std::memory_order_acquire)) break;
                std::scoped_lock lock{self->mutex};
                if (!self->stopped.load(std::memory_order_acquire)) {
                    self->results.push_back(std::move(out));
                }
            }
        }).detach();
    }

    void enqueue(Job job) {
        {
            std::scoped_lock lock{mutex};
            if (stopped.load(std::memory_order_acquire)) return;
            jobs.push_back(std::move(job));
        }
        cv.notify_one();
    }

    std::vector<Result> take() {
        std::scoped_lock lock{mutex};
        std::vector<Result> out;
        out.reserve(results.size());
        while (!results.empty()) {
            out.push_back(std::move(results.front()));
            results.pop_front();
        }
        return out;
    }

    void stop() noexcept {
        stopped.store(true, std::memory_order_release);
        if (transport) transport->cancel_all();
        {
            std::scoped_lock lock{mutex};
            jobs.clear();
            results.clear();
        }
        cv.notify_all();
    }

    std::shared_ptr<client::WinHttpTransport> transport;
    std::atomic_bool stopped{false};
    std::mutex mutex;
    std::condition_variable cv;
    std::deque<Job> jobs;
    std::deque<Result> results;
};
std::shared_ptr<WheelApiWorker> wheel_api;
std::int64_t wheel_npc_id{};
Codec codec;
std::uint32_t requested_scale{100}, published_scale{100};
// The Theme Colour last handed to this page's theme.js ("r,g,b"); empty until the page is ready.
std::string published_theme;
using Panels = client::MenuPanels<client::SynthClient::ContextReceipt>;
Panels panels;
client::SynthClient::ContextReceipt wheelDirectoryOwner;
client::NpcDirectory<client::SynthClient::ContextReceipt> npcDirectory;
client::SynthClient::KnownGrant wheelKnownGrant;
constexpr std::string_view webPrefix = R"({"type":"settings.web.v1",)";
constexpr std::string_view knownPrefix = R"({"type":"settings.known.v1",)";
constexpr std::string_view npcEditorPrefix = R"({"type":"settings.npc.v1",)";

// Carry the wheel's exact authority across view creation. Only the first snapshot may bind it.
struct KnownSettings {
    using Bridge = client::KnownNpcBridge<client::SynthClient::ContextReceipt, client::SynthClient::KnownGrant>;
    client::SynthClient::ContextReceipt receipt;
    client::SynthClient::KnownGrant grant;
    std::optional<Bridge> bridge;

    void close() {
        if (bridge) bridge->close();
        bridge.reset();
        receipt.reset();
        grant.reset();
    }

    // Busy is retryable after binding. A replaced owner can never authorize this opening again.
    std::optional<std::string> step(client::PluginSession& argOwner, const core::CancellationToken& argSession,
        std::uint64_t argOpening, bool argBound, std::string_view argCommand, std::string* argInitial) {
        auto sample = argOwner.knownSample(receipt, argSession, argOpening, argBound);
        if (!sample.allowed || !grant || sample.grant != grant ||
            (sample.receipt && *sample.receipt != receipt) || (!bridge && !sample.receipt)) {
            sample.allowed = false;
            receipt.reset();
            grant.reset();
        }
        if (argInitial && receipt && !bridge) {
            const std::string_view flag = grant->knownCards ? R"(,"knownNpcs":true,"knownProfiles":true,"knownCards":true)"
                : grant->knownProfiles ? R"(,"knownNpcs":true,"knownProfiles":true)" : R"(,"knownNpcs":true)";
            if (!argInitial->ends_with('}') || argInitial->size() + flag.size() > 65536) {
                close();
                return {};
            }
            bridge.emplace(sample);
            argInitial->insert(argInitial->size() - 1, flag);
        }
        if (!bridge) return {};
        if (!argCommand.empty()) {
            argOwner.queueKnown(bridge->command(sample, argCommand));
            sample = argOwner.knownSample(receipt, argSession, argOpening, argBound);
        }
        return bridge->poll(sample);
    }
};
KnownSettings knownSettings;
client::MenuDiary diary;
std::unique_ptr<synth::diary::DiaryAudioPlayer> diaryAudio;
void stop_diary_audio() noexcept {
    if (diaryAudio) diaryAudio->stop();
}
client::MenuCreator creator;
client::MenuLife life;
// The chat Narrator tab's library editor for the open menu.
client::MenuNarrator narratorMenu;

// The Narrator tab's view of the private narrator: the save's roster, who typed chat goes to and the recent transcript.
Codec::NarratorView narrator_view(const client::PluginSession& owner) {
    Codec::NarratorView result;
    const auto current = owner.narrator_menu_view();
    result.available = current.available;
    result.loaded = current.loaded;
    result.talking = current.talking;
    result.busy = current.busy;
    result.chorus = current.chorus;
    result.object = current.object;
    result.retire = current.state.triggers_known;
    result.selected = current.state.selected ? current.state.selected->definition_id : std::string{};
    result.addressed = current.addressed;
    for (const auto& entry : current.state.definitions) {
        const auto latest = std::ranges::find(current.state.available, entry.definition_id,
                                              &protocol_native::NarratorRef::definition_id);
        result.roster.push_back({entry.definition_id, entry.display_name, entry.revision_id,
                                 latest == current.state.available.end() ? 0 : latest->revision_id});
    }
    // The last lines only, each cut on a character boundary.
    const auto& transcript = current.state.transcript;
    for (auto it = transcript.size() > 8 ? transcript.end() - 8 : transcript.begin(); it != transcript.end(); ++it) {
        auto text = it->text.substr(0, 600);
        while (!text.empty() && text.size() < it->text.size() && (static_cast<unsigned char>(it->text[text.size()]) & 0xC0) == 0x80)
            text.pop_back();
        result.history.emplace_back(it->narrator ? it->display_name : std::string{}, std::move(text));
    }
    if (current.state.dynamic_profile && !current.state.dynamic_profile->empty()) {
        result.dynamic_profile = Codec::NarratorView::DynamicProfile{
            current.state.dynamic_profile->personality,
            current.state.dynamic_profile->style,
            current.state.dynamic_profile->goals,
        };
    }
    return result;
}
using Portraits = client::MenuPortraits<client::SynthClient::ContextReceipt>;
Portraits portraits;
client::SynthClient::ContextReceipt portrait_receipt;

// Fail closed on hosts without the separately negotiated direct portrait operation.
template<class Owner>
client::SynthClient::ContextReceipt portrait_context(Owner& owner, const core::CancellationToken& session) {
    if constexpr (requires { owner.menu_portrait_receipt(session); }) return owner.menu_portrait_receipt(session);
    return {};
}

template<class Owner>
std::optional<client::SynthClient::ContextReceipt> poll_portrait_context(
    Owner& owner, const core::CancellationToken& session) {
    if constexpr (requires { owner.poll_menu_portrait_receipt(session); })
        return owner.poll_menu_portrait_receipt(session);
    return portrait_context(owner, session);
}

template<class Owner>
bool queue_portrait(Owner& owner, std::shared_ptr<Portraits::Work> work) {
    if constexpr (requires { owner.queue_menu_portrait(work); }) return owner.queue_menu_portrait(std::move(work));
    return false;
}

template<class Owner>
bool object_is_private(const Owner& owner, const protocol_native::Identity& id) {
    if constexpr (requires { owner.is_private_object_actor(id); }) return owner.is_private_object_actor(id);
    return false;
}

Clock::time_point deadline{};
std::optional<Target> recipient;
// The menu opened with no NPC: the recipient carries only the session and save, with no actor.
static bool untargeted() noexcept { return recipient && !recipient->form_id; }
std::optional<core::CancellationToken> settings_session;
std::weak_ptr<client::PluginSession::CommonEditor> commonView;
// Retain identity and runtime order readiness. The replacement view must earn its own permissions and voice ticket.
struct UtilitiesReturn {
    Target target;
    std::optional<core::SceneIdentity> scene;
    std::string runtime;
    bool companion_orders_ready{};
};
std::optional<UtilitiesReturn> utilities_return;
bool opening_utilities{}, opening_item_npc{}, opening_chat{}, opening_master{};
bool in_utilities_view{}, in_item_npc_view{};
std::uint64_t settings_revision{};
std::shared_ptr<client::NativeProfiles> profileInspection, profileBase;
client::SynthClient::ContextReceipt profileInspectionReader, profileBaseOwner;
std::uint64_t profileInspectionRequest{};
Clock::time_point profileInspectionDeadline{};
// The NPC editor's pending operation and its last answered read, which a save binds to.
std::shared_ptr<client::NativeNpcEditor> npcEditorWork, npcEditorBase;
client::SynthClient::ContextReceipt npcEditorReader, npcEditorBaseOwner;
std::uint64_t npcEditorRequest{};
Clock::time_point npcEditorDeadline{};
bool settings_open_npc{};
// An NPC editor move waiting for Settings to close, then for the script's answer.
struct PendingMove {
    NpcTravel::Request request;
    core::CancellationToken session;
    std::string ticket;
    Clock::time_point until;
};
std::optional<PendingMove> pending_move;
Clock::time_point settings_timeout{};
bool settings_inbox{}, edit_queued{}; // protected by gate
PrismaView settings_dom{};
std::optional<core::RuntimeGeneration> startup_generation;
std::unique_ptr<client::ConnectionMonitor> startup_probe;
config::ServerConfig probe_config;
std::uint64_t probe_opening{};
Clock::time_point retry_after{};
Codec::Connection connection{};
bool check_requested{}, state_dirty{};
// The server settings the title page was last pumped with, the version its last live answer reported,
// the answer to the last address save on this opening, and which side to update after a protocol mismatch.
config::ServerConfig startup_server;
std::string server_version, startup_notice, startup_advice;
std::vector<Target> native_choices;
Clock::time_point next_probe{};
std::string expected_echo;
std::uint64_t probe_id{};
std::vector<Codec::Row> rows;
std::vector<Target> frozen;
std::optional<core::SceneIdentity> scene_id;
std::string runtime_id, token, startup_nonce;
std::uint64_t serial{};
bool listening{}, focused{}, companion_orders_ready{};
// Survives close(): the menu closes before the game thread can run the page's action.
std::optional<MenuRequest> host_request;
std::optional<Codec::ControlChange> control_change;
std::optional<Codec::Controls> controls_sent;
// The objects the Item NPC panel listed at this opening, in the page's order (PluginSession::item_npc_choices).
std::vector<core::TalkingObjectIdentity> itemNpcChoices;
// Chat Scene drawer Item NPC choices & selected object (1-based index into objectChoices, 0 = none).
std::string page_id;
std::vector<Target> objectChoices;
std::uint32_t selectedObjectIndex{};
bool recipientIsObject{};

// A reply is valid only on the opening and recent context that requested it.
struct Suggestions {
    core::CancellationSource child;
    client::SynthClient::ContextReceipt receipt;
    std::uint64_t opening, request;
    Clock::time_point deadline{Clock::now() + std::chrono::seconds{10}};
    std::shared_ptr<client::PluginSession::SuggestionRead> read{std::make_shared<client::PluginSession::SuggestionRead>()};
    bool displayed{};
    ChatPanel::Recent recent;
    Suggestions(const core::CancellationToken& parent, client::SynthClient::ContextReceipt publication,
                std::uint64_t page, std::uint64_t id)
        : child(parent), receipt(std::move(publication)), opening(page), request(id),
          recent(ChatPanel::get().recent(parent.generation().value())) {}
    ~Suggestions() { child.cancel(); }
};
std::optional<Suggestions> suggestions;
bool directOpening{};

// Preserve the profile-filtered publication order, including same-name actors.
// In manual_group mode, rows after the first non-placed actor cannot be passed to MenuPortraits::begin
// without shifting 1-based rid indices or rejecting the whole group; keep the leading placed prefix.
void start_portraits(bool group) {
    portraits.close();
    if (!portrait_receipt) return;
    std::vector<core::MenuBridge::Actor> actors;
    for (const auto& row : rows) {
        if (!row.profile) break;
        const auto it = std::ranges::find(frozen, row.form, &Target::form_id);
        if (it == frozen.end()) return;
        actors.push_back({it->form_id, it->base_form_id, it->origin_plugin, it->base_origin_plugin, {}});
        if (!group) break;
    }
    if (!actors.empty()) portraits.begin(codec.opening(), portrait_receipt, std::move(actors));
}

// SDK callbacks have no session context. Queue bytes only. The pump additionally
// checks the page nonce, generation and opening before acting on any command.
struct Event {
    PrismaView dom{};
    std::string command;
    bool edit{};
    Clock::time_point expires{Clock::now() + std::chrono::seconds{9}};
};
std::mutex gate;
std::deque<Event> events;
bool receiving{}, overflow{};

void enqueue(PrismaView dom, const char* text, bool settings = false) noexcept {
    std::scoped_lock lock{gate};
    if (!receiving || overflow) return;
    if (!dom && settings != settings_inbox) return;
    const auto size = text ? strnlen(text, std::size_t{32769}) : 0;
    if (settings && !size) return;
    if (dom && settings_dom && dom != settings_dom) return;
    if (dom && dom == settings_dom) mcm::revoke(); // a second DOM retires any live editor
    // Panel reads share the bounded FIFO. A base revision marks a draft save.
    // The pump still validates the complete command before dispatch.
    const std::string_view command{text ? text : "", size};
    // Only NPC editor saves may carry roleplay texts past the ordinary settings command limit.
    const auto limit = settings && !command.starts_with(npcEditorPrefix) ? mcm::Bridge::maximum_command : std::size_t{32768};
    const bool panelRead = ((command.starts_with(R"({"type":"settings.profiles.v1",)") ||
        command.starts_with(npcEditorPrefix)) && command.find(R"(,"base":)") == std::string_view::npos) ||
        command.starts_with(R"({"type":"settings.npcs.v1",)") ||
        command.starts_with(knownPrefix) || command.starts_with(webPrefix) ||
        (command.starts_with(R"({"type":"settings.globals.v1",)") && command.find(R"(,"base":)") == std::string_view::npos);
    const bool edit = settings && !panelRead && !command.starts_with(R"({"type":"mcmProbe",)");
    if (events.size() >= 16 || size > limit || (edit && edit_queued)) {
        if (settings_inbox) mcm::revoke();
        overflow = true;
        return;
    }
    try {
        if (edit) edit_queued = true;
        events.push_back({dom, std::string{command}, edit});
    } catch (...) {
        if (settings_inbox) mcm::revoke();
        overflow = true;
    }
}

bool foreground() noexcept {
    DWORD process{};
    return GetWindowThreadProcessId(GetForegroundWindow(), &process) && process == GetCurrentProcessId();
}

bool publish(std::uint64_t epoch, const std::string& data) {
    if (data.empty() || !view || epoch != serial || (!startup_generation && (!recipient || recipient->session.is_cancelled())) || !foreground() ||
        !available() || !views.IsValid(view) || !views.HasFocus(view)) return false;
    interop.InteropCall(view, "synthReceive", data.c_str());
    return true;
}

// Publishes the Chat Scene drawer's Item NPC list and active selection to menu.js (strict JSON, text-only fields).
bool publish_object_choices(std::uint64_t epoch, const core::RuntimeSnapshot& scene, const client::PluginSession& owner) {
    if (page_id.empty() || !codec.opening().serial) return true;
    json::Value::Array list;
    for (std::size_t i = 0; i < objectChoices.size(); ++i) {
        const auto& choice = objectChoices[i];
        std::uint32_t dist_units{};
        bool held{};
        for (const auto& item : scene.nearby_items()) {
            if (item.reference_id == choice.form_id) {
                dist_units = std::isfinite(item.distance) && item.distance < 1e9 ? static_cast<std::uint32_t>(item.distance) : 0U;
                held = item.held;
                break;
            }
        }
        if (dist_units == 0 && !held) {
            for (const auto& poi : scene.points_of_interest()) {
                if (poi.reference_id == choice.form_id) {
                    dist_units = std::isfinite(poi.distance) && poi.distance < 1e9 ? static_cast<std::uint32_t>(poi.distance) : 0U;
                    break;
                }
            }
        }
        char form_text[11]{};
        std::snprintf(form_text, sizeof(form_text), "0x%08X", choice.form_id);
        const bool is_priv = object_is_private(
            owner, protocol_native::Identity{form_text, choice.origin_plugin, choice.playthrough_id, choice.display_name, {}});
        list.emplace_back(json::Value::Object{
            {"oid", static_cast<std::uint64_t>(i + 1)},
            {"name", choice.display_name},
            {"distance", static_cast<std::uint64_t>(dist_units)},
            {"held", held},
            {"isPrivate", is_priv}
        });
    }
    try {
        const auto payload = json::write(json::Value::Object{
            {"version", std::uint64_t{1}},
            {"type", "chatObjectState"},
            {"page", page_id},
            {"opening", std::to_string(codec.opening().serial)},
            {"token", token},
            {"generation", std::to_string(codec.opening().generation.value())},
            {"selected", static_cast<std::uint64_t>(selectedObjectIndex)},
            {"objects", std::move(list)}
        }, {65536, 6, 4096, 32, 16});
        return publish(epoch, payload);
    } catch (const json::Error&) {
        return false;
    }
}

bool focus_view() {
    views.Show(view);
    if (!views.Focus(view, false, false) || !views.HasFocus(view)) return false;
    if (controller.SetViewOwnsEscape) controller.SetViewOwnsEscape(view, true);
    focused = true;
    next_probe = Clock::now();
    return true;
}

// The worker can only publish a result to this opening's private mailbox.
struct Exchange {
    using Read = client::PluginSession::ExchangeRead;
    client::SynthClient::ContextReceipt receipt;
    core::CancellationSource child;
    std::uint64_t opening, lifetime, frame{};
    std::uint64_t save{commonlib::FlatInteractInspection::exchangeEpoch.load()};
    Clock::time_point captured{}, expires{Clock::now() + std::chrono::seconds{8}};
    std::shared_ptr<Read> read{std::make_shared<Read>()};
    Clock::time_point lastPump{Clock::now()};
    bool confirming{};
    bool offered{};

    Exchange(const Target& target, std::uint64_t stamp)
        : receipt(wheelDirectoryOwner), child(target.session), opening(codec.opening().serial), lifetime(stamp) {}
    ~Exchange() { child.cancel(); }
};
std::optional<Exchange> exchange;
using Inspection = commonlib::FlatInteractInspection;
struct Picker {
    enum class Step { prepare, acquiring, choosing, releasing, resume, recording, result };
    Step step{Step::prepare};
    std::shared_ptr<const core::MenuBridge::InteractRows> rows;
    // Items offered only for a described action; they never reach the transfer path.
    std::shared_ptr<const core::MenuBridge::InteractRows> extras;
    std::uint64_t opening{}, ticks{}, request{};
    Clock::time_point expires{Clock::now() + std::chrono::seconds{30}};
    Clock::time_point lastPump{Clock::now()};
    bool transfer_authorized{}, pause_acquired{}, verified{};
    std::map<std::uint32_t, std::uint64_t> recipientCounts;
    // A described action submitted as an action turn.
    std::optional<protocol_native::PlayerAction> action;
    std::string text;
};
std::optional<Picker> picker;
std::shared_ptr<Exchange::Read> compareOffer;
bool compareReady{};

// Collect eligible player inventory items for Describe-only Interact when exchange transfer is unavailable.
core::MenuBridge::InteractRows collect_describe_only_items(const core::RuntimeSnapshot& scene) {
    core::MenuBridge::InteractRows items;
    const auto& inv = scene.player().inventory();
    std::map<std::uint32_t, unsigned> bases;
    for (const auto& item : inv) ++bases[item.form_id];
    for (const auto& item : inv) {
        if (items.size() >= 512U) break;
        if (!item.valid() || item.form_id == 0xF || item.count == 0 ||
            item.display_name.find_first_not_of(" \t\r\n\v\f") == std::string::npos ||
            item.display_name.size() > 255U || item.display_name.contains('\0') || bases[item.form_id] != 1)
            continue;
        if (item.form_type == 0x1D || item.form_type == 0x2B || item.form_type == 0x2C ||
            item.form_type == 0x30 || item.form_type == 0x23) {
            items.push_back(item);
        }
    }
    return items;
}

// Submit a described Interact action while temporarily releasing runtime_paused_,
// matching Chat send in plugin_entry.cpp so SYNTHPause never causes submit_text() to silently refuse.
bool submit_interact_description(client::PluginSession& owner, const Target& target, const Snapshot& scene,
                                 std::string text, protocol_native::PlayerAction action) {
    if (!scene || text.empty()) return false;
    const auto controls = owner.control_state();
    if (controls.pending || controls.everyone || !protocol_native::player_mood_mode(controls.selection.mode))
        return false;
    const bool was_paused = owner.runtime_paused();
    const bool unpause_for_send = was_paused && !commonlib::external_menu_mode_active();
    if (unpause_for_send) owner.set_runtime_paused(false);
    auto draft = target;
    draft.manual_chat = true;
    draft.automatic = false;
    draft.nearest_fallback = false;
    draft.conversation_mode = controls.selection.mode;
    draft.conversation_model_slot = controls.selection.model_slot;
    const bool sent = owner.submit_text(scene, std::move(text), &draft, nullptr, false, &action);
    if (!sent && unpause_for_send) owner.set_runtime_paused(true);
    return sent;
}

// One game-thread selection. Request numbers correlate UI transitions only.
// The acknowledged receipt, revocable child and one-use preview never cross the bridge.
struct SavedSelection {
    enum class Phase { selected, offering, showing, armed, submitting };
    Phase phase{Phase::selected};
    std::uint64_t opening, request, count;
    core::CancellationSource child;
    client::SynthClient::ContextReceipt receipt;
    client::SynthClient::RecentPreview preview;
    std::shared_ptr<client::PluginSession::SavedWork> job;
    Clock::time_point expires{};

    SavedSelection(const Target& target, const Codec::SavedAction& action)
        : opening(codec.opening().serial), request(action.request), count(action.count), child(target.session) {}
    ~SavedSelection() { child.cancel(); }
};
std::optional<SavedSelection> saved;

// One shown caption's delete at a time, owned by this opening; the worker resolves and deletes the saved line.
struct LineDeletion {
    std::uint64_t opening, request;
    core::CancellationSource child;
    std::shared_ptr<client::PluginSession::LineWork> job;
    Clock::time_point expires{Clock::now() + std::chrono::seconds{17}};

    LineDeletion(const Target& target, std::uint64_t id) : opening(codec.opening().serial), request(id), child(target.session) {}
    ~LineDeletion() { child.cancel(); }
};
std::optional<LineDeletion> line_deletion;

std::string saved_step(client::PluginSession& owner, const Target& target, const core::RuntimeSnapshot& scene,
                       const Codec::SavedAction* action = nullptr) {
    using Phase = SavedSelection::Phase;
    if (action && action->action == "savedCancel") {
        saved.reset();
        return {};
    }
    const bool select = action && action->action == "savedSelect";
    if (action && saved && saved->phase == Phase::submitting) return {};
    if (select) saved.emplace(target, *action);
    if (!saved) return action ? codec.saved_state(action->request, "unavailable") : std::string{};
    auto& state = *saved;
    const auto finish = [&](const char* status) {
        const auto request = action ? action->request : state.request;
        saved.reset();
        return codec.saved_state(request, status);
    };
    const auto stopped = [&] {
        return finish(state.phase == Phase::submitting ? "uncertain" : "unavailable");
    };
    const auto current = owner.saved_receipt(target.session);
    // Never dispatch or display while the publication lock is busy.
    if (!current && !action && (state.phase == Phase::selected || Clock::now() < state.expires)) return {};
    if (select && current) state.receipt = *current;
    const auto& receipt = state.receipt;
    const auto form = target.form_id;
    if (!focused || !codec.saved_editable() || state.opening != codec.opening().serial ||
        !state.child.token().child_of(target.session) || state.child.is_cancelled() ||
        !current || *current != receipt || !Panels::matches(receipt, scene) ||
        !receipt->target || receipt->target->first != core::runtime_form_text(form) ||
        receipt->target->second != target.origin_plugin || !form || form == 0x14 || form == scene.player().form_id() ||
        !Panels::placed(receipt, {form, target.base_form_id, target.origin_plugin, target.base_origin_plugin, {}}) ||
        target.display_name == "Unknown" || target.display_name == "unknown" ||
        target.display_name.find_first_not_of(" \t\r\n") == std::string::npos ||
        std::ranges::count(scene.actors(), target.display_name, &core::ActorSnapshot::name) != 1 ||
        !std::ranges::any_of(scene.actors(), [&](const auto& actor) {
            return target.matches(actor) && actor.name() == target.display_name && actor.alive() && !actor.disabled();
        })) return stopped();
    if (select) return codec.saved_state(state.request, "selected");
    const auto now = Clock::now();
    if (state.phase != Phase::selected && now >= state.expires) return stopped();
    if (action) {
        if (action->previous != state.request || state.job) return stopped();
        state.request = action->request;
        if (action->action == "savedShown" && state.phase == Phase::showing) {
            state.phase = Phase::armed;
            state.expires = now + std::chrono::seconds{4};
            return codec.saved_state(state.request, "armed");
        }
        const bool confirm = action->action == "savedDelete" && state.phase == Phase::armed && state.preview;
        if (!confirm && !(action->action == "savedOffer" && state.phase == Phase::selected)) return stopped();
        auto job = std::make_shared<client::PluginSession::SavedWork>();
        job->session = target.session;
        job->child = state.child.token();
        job->receipt = receipt;
        job->count = state.count;
        job->name = target.display_name;
        job->deadline = confirm ? state.expires : now + std::chrono::seconds{4};
        job->preview = std::move(state.preview);
        state.phase = confirm ? Phase::submitting : Phase::offering;
        state.expires = now + std::chrono::seconds{confirm ? 26 : 17};
        state.job = job;
        if (!owner.queue_saved(job)) return stopped();
        return {};
    }
    if (!state.job || !state.job->done.load(std::memory_order_acquire)) return {};
    auto job = std::move(state.job);
    if (state.phase == Phase::submitting)
        return finish(!job->deleted ? "uncertain" : job->refreshed ? "deleted" : "refreshFailed");
    if (!job->preview || job->preview->count != state.count || !job->preview->found ||
        job->preview->found > state.count) return stopped();
    state.preview = std::move(job->preview);
    // Bound delivery separately. The page also enforces four seconds from display.
    state.phase = Phase::showing;
    state.expires = now + std::chrono::seconds{4};
    return codec.saved_state(state.request, "preview", state.preview->found);
}

// The mod version the startup header and the menu footer show.
static std::string mod_version() {
    return std::to_string(synth_plugin_version.major) + "." + std::to_string(synth_plugin_version.minor) + "." +
        std::to_string(synth_plugin_version.patch);
}

static Codec::StartupInfo startup_info() {
    return {mod_version(), startup_server.base_url, server_version, startup_notice, startup_advice};
}

// The event protocol PluginSession's init speaks; a server whose live range excludes it cannot serve this mod.
constexpr std::uint64_t session_protocol = 2;

// Saves the title page's Server Address as Server.BaseUrl in SYNTH_custom.ini, the file SYNTH Settings writes.
// The settings watcher reloads it, and the startup page checks the new address on its next pump.
static std::string save_address(std::string_view typed) {
    return ui::save_server_address(startup_server, typed).notice;
}

// Capture again before focus or dispatch, retaining the hotkey recipient even when
// the pick disappears. Capture and admission can re-enter session retirement.
bool handle(client::PluginSession* owner, const std::string& raw, Capture capture, Submit submit) {
    if (!listening) return true;
    // Late callbacks from a retired listener must neither renew nor cancel a new view.
    if (raw.starts_with(R"({"version":1,"type":"focusProbe",)")) {
        if (raw != expected_echo) return true;
        expected_echo.clear();
        next_probe = Clock::now() + std::chrono::seconds{1};
        return true;
    }
    // The listener carries no view ID. Only this DOM probe can authorize focus.
    if (!focused) {
        if (!codec.ready(raw, startup_nonce)) return true;
        try {
            const auto parsed = json::parse(raw);
            if (const auto* pg = parsed.find("page"); pg && pg->is_string()) page_id = pg->as_string();
        } catch (...) {}
    }
    if (startup_generation) {
        if (!available() || !views.IsValid(view)) return false;
        if (!focused) {
            if (provider.HasAnyActiveFocus() || views.GetViewHealth(view) < api::ViewHealth::kDomReady) return false;
            if (!focus_view()) return false;
            check_requested = state_dirty = true;
            connection = Codec::Connection::checking;
            return publish(serial, codec.startup_state(token, connection, requested_scale, startup_info()));
        }
        const auto command = codec.startup_command(raw, token);
        if (command.action == Codec::StartupAction::check && connection != Codec::Connection::checking)
            check_requested = true;
        if (command.action == Codec::StartupAction::save_address) {
            startup_notice = save_address(command.address);
            state_dirty = true;
        }
        return command.action != Codec::StartupAction::close;
    }
    if (!owner || !recipient) return false;
    const auto target = *recipient;
    const auto epoch = serial;
    const auto scene = capture(target.form_id);
    if (!view || epoch != serial) return true;
    if (!scene || target.session.is_cancelled() || scene->generation() != target.session.generation() ||
        !foreground() || !scene->world() || scene->world()->scene != scene_id ||
        ((untargeted() || recipientIsObject) ? scene->player().playthrough_id() != target.playthrough_id :
            !std::ranges::any_of(scene->actors(), [&](const auto& actor) {
                return !actor.disabled() && target.matches(actor);
            })) || (!recipientIsObject && core::runtime_form_id(target.form_id) &&
                    runtime_id != core::runtime_actor_store().id_for(target.form_id))) {
        close();
        return true;
    }
    if (!available() || !views.IsValid(view)) return false;
    if (!focused) {
        if (provider.HasAnyActiveFocus() || views.GetViewHealth(view) < api::ViewHealth::kDomReady) return false;
        const auto target_actor = std::ranges::find_if(scene->actors(), [&](const auto& actor) {
            return target.matches(actor);
        });
        const bool npc_dead = target_actor == scene->actors().end() || !target_actor->alive();
        const bool npc_active = !npc_dead && owner->wheel_npc_active(*scene, target);
        const bool npc_follower = target_actor != scene->actors().end() && target_actor->teammate();
        const std::string npc_location = scene->world() ? scene->world()->location : std::string{};
        // The snapshot keeps the race's editor ID for targeting; the wheel shows its displayed name, or nothing.
        std::string npc_race;
        if (const auto* actor = target.form_id ? RE::TESForm::GetFormByID<RE::Actor>(target.form_id) : nullptr; actor && actor->race) {
            const char* name = actor->race->GetFullName();
            if (name && *name) npc_race.assign(name, std::min<std::size_t>(std::strlen(name), 64));
        }
        const bool direct_chat_eligible = opening_chat && !untargeted() && !recipientIsObject &&
            !npc_dead && !owner->actor_deactivated(*scene, target);
        const bool chat_allowed = npc_active || direct_chat_eligible;
        Codec::Permissions allowed{.chat = chat_allowed, .send = chat_allowed, .activate = !npc_dead,
                                   .deactivate = npc_active && owner->can_deactivate_npc(*scene, target),
                                   .portrait = false,
                                   .continue_speaking = npc_active, .halt = true, .controls = chat_allowed,
                                   .advanced = chat_allowed, .dashboard = true,
                                   .settings = mcm::owner.load() != mcm::Owner::unavailable,
                                   .write_diary = npc_active, .update_npc = npc_active, .wait_here = npc_active,
                                   .follow_player = npc_active && companion_orders_ready && owner->configuration().behavior.companion_orders};
        allowed.manual_group = npc_active && owner->manual_group_ready();
        const auto menu_pub = owner->menu_receipt(target.session);
        const bool menu_matched = Panels::matches(menu_pub, *scene);
        if (!rows.empty() && menu_matched) {
            allowed.read_note = allowed.save_note = allowed.clear_note = npc_active;
            // Menu capabilities apply to the whole group. Never offer a profile
            // for a runtime form or another row outside the acknowledged audience.
            const auto eligible = [&](const Codec::Row& row) {
                const auto& actors = scene->actors();
                const auto it = std::ranges::find(actors, row.form, &core::ActorSnapshot::form_id);
                const auto original = std::ranges::find(frozen, row.form, &Target::form_id);
                return it != actors.end() && original != frozen.end() && original->matches(*it) &&
                    it->alive() && !it->disabled() && Panels::placed(menu_pub, {row.form, it->base_form_id(),
                    it->origin_plugin(), it->base_origin_plugin(), {}});
            };
            allowed.suggestions = npc_active && owner->suggestions_ready() && exchangeTarget(menu_pub, target, *scene);
            if (eligible(rows.front())) {
                if (allowed.manual_group) {
                    // Keep real scene actors visible even without a profile grant.
                    for (auto& row : rows) row.profile = eligible(row);
                } else std::erase_if(rows, [&](const auto& row) { return !eligible(row); });
                wheelDirectoryOwner = menu_pub;
                if (portrait_context(*owner, target.session) == menu_pub) portrait_receipt = menu_pub;
                if (npc_active) {
                    allowed.read_profile = allowed.assign = allowed.middle_term = allowed.roleplay = allowed.bgl = true;
                }
            }
        }
        // Control can pause dialogue. Bind the same acknowledged, save-owned receipt it reads.
        if (const auto current = owner->diary_receipt(target.session);
            current && Panels::matches(*current, *scene) && target.playthrough_id == (*current)->playthrough_id) {
            const auto books = owner->diary_opening();
            if (books.receipt == *current) {
                life.receipt = *current;
                allowed.background_life = owner->background_life_allowed();
                diary.opening = books;
                allowed.player_diary = books.player;
                allowed.narrator_diary = books.narrator;
                allowed.npc_diary = books.npc;
            }
        }
        // Create Character only while this session answers character.spawn and SYNTH.esp carries the bases.
        allowed.character_creator = owner->character_creator_allowed() && synth::FlatCharacterSpawn::available();
        allowed.narrator = owner->narrator_menu_ready();
        allowed.narrator_address = allowed.narrator && owner->narrator_address_ready();
        allowed.narrator_chorus = allowed.narrator && owner->narrator_chorus_ready();
        // Refresh present Item NPC choices for the Scene drawer (even when opened with no human NPC).
        if (objectChoices.empty()) {
            for (const auto& candidate : owner->prepare_chat_targets(scene)) {
                if (candidate.form_id == 0 || candidate.display_name.empty()) continue;
                const bool is_actor = std::ranges::any_of(scene->actors(), [&](const auto& actor) {
                    return candidate.matches(actor);
                });
                if (!is_actor && std::ranges::none_of(objectChoices, [&](const auto& seen) {
                        return seen.form_id == candidate.form_id;
                    })) {
                    objectChoices.push_back(candidate);
                }
            }
        }
        // With no NPC, Chat opens for an Item NPC (if present), the private narrator, or untargeted/Everyone chat modes.
        if (recipientIsObject) {
            allowed.chat = allowed.send = true;
            allowed.activate = allowed.deactivate = allowed.portrait = allowed.write_diary =
                allowed.update_npc = allowed.wait_here = allowed.follow_player = allowed.read_profile =
                allowed.assign = allowed.middle_term = allowed.roleplay = allowed.bgl = allowed.suggestions = false;
        } else if (untargeted()) {
            const auto ctrl = owner->control_state();
            const bool untargeted_mode = ctrl.selection.mode == "NARRATOR" || ctrl.selection.mode == "INJECTION_LOG" ||
                ctrl.everyone || ctrl.pending_audience == "everyone";
            allowed.chat = allowed.send = owner->connection_ready() &&
                (allowed.narrator || !objectChoices.empty() || untargeted_mode || opening_chat);
            allowed.controls = allowed.chat && owner->connection_ready();
            allowed.advanced = allowed.chat && owner->connection_ready();
        }
        // Standing Scene Note belongs to the playthrough: offer it in both targeted and untargeted Chat.
        if (menu_matched && allowed.chat) {
            allowed.read_note = allowed.save_note = allowed.clear_note = true;
        }
        allowed.initial_chat = opening_chat && allowed.chat;
        if (owner->connection_ready()) {
            allowed.voice_ticket = ui::detail::voice_import.ticket();
            allowed.locations = owner->location_readback().phase != utilities::LocationReadback::Phase::unavailable;
            allowed.initialize = true;
            allowed.quest_stop = owner->quest_stop_readback().phase != utilities::QuestStopReadback::Phase::unavailable;
            allowed.custom_location = owner->place_readback().phase != utilities::PlaceReadback::Phase::unavailable;
            allowed.map_tiles = true;
        }
        const bool utilities = opening_utilities;
        if (utilities && (!allowed.voice_ticket || owner->halting() ||
            scene->player().playthrough_id() != target.playthrough_id)) return false;
        allowed.initial_utilities = utilities;
        allowed.hud_corners = true;
        // Item NPC: the aimed or held item first, then named single items nearby, nearest first.
        const bool initial_item_npc = opening_item_npc;
        itemNpcChoices.clear();
        if (!utilities && owner->connection_ready() && owner->object_npcs_ready()) {
            std::vector<std::string> labels;
            const auto scan = core::scan_talking_object(*scene, core::talking_object_look_ray_range);
            for (const auto& item : owner->item_npc_choices(*scene)) {
                const bool aimed = labels.empty() && scan.object && scan.object->identity == item.identity;
                // About 70 game units to the metre.
                const auto metres = std::max<long long>(1, std::llround(item.distance / 70.0));
                labels.push_back(item.display_name + (item.held ? " (held)" : aimed ? " (aimed at)"
                    : ", " + std::to_string(metres) + " m away"));
                itemNpcChoices.push_back(item.identity);
            }
            codec.item_npc_items(std::move(labels));
            allowed.item_npc = true;
            allowed.initial_item_npc = initial_item_npc;
        } else if (initial_item_npc) {
            opening_item_npc = false;
            return false;
        }
        allowed.place_stored = owner->place_stored(*scene);
        const bool prisma_hud = available();
        const auto info_hud = prisma_hud ? std::optional<bool>{ui::is_info_hud_enabled()}
                                         : ui::MenuFramework::status_hud_shown();
        allowed.info_hud = prisma_hud || info_hud.has_value();
        auto state = codec.open(*scene, target.session, token, rows, allowed, true,
                                npc_location, npc_follower, npc_active, npc_dead, mod_version(), npc_race,
                                info_hud.value_or(false));
        if (state.empty()) return false;
        // Augment opening state with openMaster, embedded HUD corners, unmanaged/dead NPC flags, real portraitUrl
        // (only when AutoPortraits knows a valid media/... or profile/... ID), and wheel switch / spectator support.
        try {
            const auto parsed = json::parse(state, {131072, 12, 65536, 128, 32});
            if (parsed.is_object()) {
                auto obj = parsed.as_object();
                if (opening_master && !opening_chat) obj.emplace_back("openMaster", true);
                if (owner->connection_ready()) obj.emplace_back("spectatorOffered", true);
                try {
                    PrismaSettingsStore store{false};
                    const auto corners = store.load().hud_corners;
                    obj.emplace_back("hudCorners", json::Value::Object{
                        {"contextCorner", std::uint64_t{corners.context}},
                        {"infoHudCorner", std::uint64_t{corners.status}},
                        {"recentContext", corners.recent}
                    });
                } catch (...) {}
                if (!untargeted() && !recipientIsObject) {
                    const std::string_view reg = owner->actor_registration_state(
                        target.form_id, target.origin_plugin, target.playthrough_id);
                    const bool npc_managed = npc_active || reg != "none";
                    const auto actor_key = client::AutoPortraits::actor_key(
                        target.playthrough_id, target.origin_plugin, target.form_id);
                    const auto portrait_url = client::AutoPortraits::portrait_url_for(
                        owner->server_base_url(), owner->portrait_media_for(actor_key));
                    for (auto& [k, v] : obj) {
                        if (k == "npc" && v.is_object()) {
                            auto nobj = v.as_object();
                            bool had_managed = false;
                            for (auto& [nk, nv] : nobj) {
                                if (nk == "managed") { nv = npc_managed; had_managed = true; }
                            }
                            if (!had_managed) nobj.emplace_back("managed", npc_managed);
                            nobj.emplace_back("wheelSwitches", npc_managed && !npc_dead && owner->connection_ready());
                            if (!portrait_url.empty()) nobj.emplace_back("portraitUrl", portrait_url);
                            v = json::Value{std::move(nobj)};
                            break;
                        }
                    }
                }
                state = json::write(json::Value{std::move(obj)}, {131072, 12, 65536, 128, 32});
            }
        } catch (...) {}
        if (!focus_view()) return false;
        if (wheelDirectoryOwner && scene->player().playthrough_id() == target.playthrough_id) {
            const auto sample = owner->knownSample(wheelDirectoryOwner, target.session, epoch, true);
            if (sample.allowed && sample.receipt == wheelDirectoryOwner) wheelKnownGrant = sample.grant;
        }
        if (!utilities && npc_active && exchangeTarget(wheelDirectoryOwner, target, *scene)) {
            const auto stamp = commonlib::FlatInteractInspection::exchangeLifetime(target.playthrough_id);
            if (stamp) {
                auto& offer = exchange.emplace(target, stamp);
                if (!owner->read_exchange(offer.receipt, offer.child.token(), offer.opening, 0, offer.read))
                    exchange.reset();
            }
        }
        native_choices.clear();
        if (!publish(epoch, state)) return false;
        // Always enable Interact immediately for any active living NPC (do not gate on /api/v1/context/exchange).
        if (!utilities && !opening_chat && !untargeted() && !recipientIsObject &&
            npc_active && !npc_dead && owner->connection_ready()) {
            if (!publish(epoch, codec.interactState("available"))) return false;
        }
        if (!objectChoices.empty() && !publish_object_choices(epoch, *scene, *owner)) return false;
        if (view && epoch == serial) {
            in_utilities_view = utilities;
            in_item_npc_view = initial_item_npc;
            opening_utilities = false;
            opening_item_npc = false;
            opening_chat = false;
            opening_master = false;
            if (!utilities) start_portraits(allowed.initial_chat);
        }
        return true;
    }
    const bool has_focus = views.HasFocus(view);
    if (!has_focus) {
        // The initial read-only hudCorners fetch on showMenu can arrive before PrismaUI reports focus for
        // the newly focused view; allow that read-only command without closing, and log all other refusals.
        bool read_only_hud = false;
        std::string action_name = "unknown";
        try {
            const auto parsed = json::parse(raw);
            if (const auto* act = parsed.find("action"); act && act->is_string()) {
                action_name = act->as_string();
                read_only_hud = action_name == "hudCorners";
            }
        } catch (...) {}
        if (!read_only_hud) {
            REX::INFO("SYNTH flat_menu_focus_lost site=handle action={} focused={} opening={}",
                action_name, focused, codec.opening().serial);
            return false;
        }
    }
    const auto previous = codec.opening();
    // Intercept native bridge actions that extend the menu without modifying MenuBridgeCodec:
    // wheelSettings (8 per-NPC switches), spectatorGet/spectatorSet, hypnosis/hypnosisUndo/smartWait
    // (keeping slash syntax strictly internal to C++), chatFollow, serverPlayerDiary, and one-shot
    // speech/mode overrides on chat send.
    std::string effective_raw = raw;
    std::string one_shot_mode;
    if (has_focus && !page_id.empty()) {
        try {
            auto parsed = json::parse(raw, {32768, 8, 16384, 64, 16});
            const auto* act = parsed.is_object() ? parsed.find("action") : nullptr;
            const auto* pg = parsed.is_object() ? parsed.find("page") : nullptr;
            const auto* tok = parsed.is_object() ? parsed.find("token") : nullptr;
            const auto* op = parsed.is_object() ? parsed.find("opening") : nullptr;
            const auto* gen = parsed.is_object() ? parsed.find("generation") : nullptr;
            const bool envelope_ok = act && act->is_string() && pg && pg->is_string() && pg->as_string() == page_id &&
                tok && tok->is_string() && tok->as_string() == token &&
                op && op->is_string() && op->as_string() == std::to_string(previous.serial) &&
                gen && gen->is_string() && gen->as_string() == std::to_string(previous.generation.value());
            if (envelope_ok) {
                const std::string action_name = act->as_string();
                const auto* req_field = parsed.find("request");
                const std::uint64_t req_id =
                    (req_field && std::holds_alternative<std::uint64_t>(req_field->storage()))
                        ? req_field->as_uint64()
                        : 0ULL;

                const auto ensure_worker = [&]() -> bool {
                    if (wheel_api) return true;
                    const auto base = owner->server_base_url();
                    if (base.empty()) return false;
                    try {
                        auto worker = std::make_shared<WheelApiWorker>(base, owner->server_connect_timeout_ms());
                        worker->start(worker);
                        wheel_api = std::move(worker);
                        return true;
                    } catch (...) {
                        return false;
                    }
                };

                if (action_name == "wheelSettings") {
                    const auto* key_val = parsed.find("key");
                    const std::string key = (key_val && key_val->is_string()) ? key_val->as_string() : std::string{};
                    if (key.empty()) {
                        if (untargeted() || recipientIsObject || !ensure_worker()) {
                            const auto fail = json::write(json::Value::Object{
                                {"version", std::uint64_t{1}}, {"type", "wheelSettings"},
                                {"page", page_id}, {"opening", std::to_string(previous.serial)},
                                {"token", token}, {"generation", std::to_string(previous.generation.value())},
                                {"request", req_id}, {"key", ""}, {"ok", false}
                            }, {4096, 6, 1024, 16, 16});
                            return publish(epoch, fail);
                        }
                        char form_buf[11]{};
                        std::snprintf(form_buf, sizeof(form_buf), "0x%08X", target.form_id);
                        std::string path = "/api/v1/edit/npc/wheel/settings?playthrough=" +
                            url_encode_query(target.playthrough_id) + "&actor=" + form_buf +
                            "&plugin=" + url_encode_query(target.origin_plugin);
                        if (!runtime_id.empty()) path += "&runtime=" + url_encode_query(runtime_id);
                        wheel_api->enqueue({WheelApiWorker::Kind::wheel_get, previous.serial, req_id, std::move(path), "", ""});
                        return true;
                    }
                    const auto* on_val = parsed.find("on");
                    const auto* exp_val = parsed.find("expected");
                    if (wheel_npc_id <= 0 || !on_val || !on_val->is_bool() || !exp_val || !ensure_worker()) {
                        const auto fail = json::write(json::Value::Object{
                            {"version", std::uint64_t{1}}, {"type", "wheelSettings"},
                            {"page", page_id}, {"opening", std::to_string(previous.serial)},
                            {"token", token}, {"generation", std::to_string(previous.generation.value())},
                            {"request", req_id}, {"key", key}, {"ok", false}
                        }, {4096, 6, 1024, 16, 16});
                        return publish(epoch, fail);
                    }
                    const auto body = json::write(json::Value::Object{
                        {"key", key}, {"on", on_val->as_bool()}, {"expected", *exp_val}
                    }, {4096, 6, 1024, 16, 16});
                    wheel_api->enqueue({WheelApiWorker::Kind::wheel_patch, previous.serial, req_id,
                        "/api/v1/edit/npc/" + std::to_string(wheel_npc_id) + "/settings", key, body});
                    return true;
                }

                if (action_name == "spectatorGet" || action_name == "spectatorSet") {
                    if (!ensure_worker()) {
                        const auto fail = json::write(json::Value::Object{
                            {"version", std::uint64_t{1}}, {"type", "spectatorState"},
                            {"page", page_id}, {"opening", std::to_string(previous.serial)},
                            {"token", token}, {"generation", std::to_string(previous.generation.value())},
                            {"request", req_id}, {"ok", false}
                        }, {4096, 6, 1024, 16, 16});
                        return publish(epoch, fail);
                    }
                    if (action_name == "spectatorGet") {
                        wheel_api->enqueue({WheelApiWorker::Kind::spectator_get, previous.serial, req_id,
                            "/api/v1/edit/npc/spectator/settings", "", ""});
                    } else {
                        const auto* on_val = parsed.find("on");
                        if (!on_val || !on_val->is_bool()) return true;
                        const auto body = json::write(json::Value::Object{{"value", on_val->as_bool()}}, {1024, 4, 256, 8, 8});
                        wheel_api->enqueue({WheelApiWorker::Kind::spectator_patch, previous.serial, req_id,
                            "/api/v1/edit/npc/spectator/settings", "", body});
                    }
                    return true;
                }

                if (action_name == "serverPlayerDiary") {
                    host_request = MenuRequest{MenuRequest::Kind::server_player_diary, Target{.session = target.session}};
                    return false;
                }

                if (action_name == "chatFollow") {
                    const Target* chosen_target = &target;
                    if (const auto* rid_field = parsed.find("rid");
                        rid_field && std::holds_alternative<std::uint64_t>(rid_field->storage())) {
                        const auto rid_idx = rid_field->as_uint64();
                        if (rid_idx >= 1 && rid_idx <= rows.size()) {
                            const auto form = rows[static_cast<std::size_t>(rid_idx - 1)].form;
                            const auto found = std::ranges::find(frozen, form, &Target::form_id);
                            if (found != frozen.end()) chosen_target = &*found;
                        }
                    }
                    if (chosen_target->form_id != 0) {
                        host_request = MenuRequest{MenuRequest::Kind::follow_player, *chosen_target};
                    }
                    return false;
                }

                if (action_name == "hypnosis" || action_name == "hypnosisUndo" || action_name == "smartWait") {
                    bool accepted = false;
                    if (owner && scene) {
                        const bool was_paused = owner->runtime_paused();
                        const bool unpause_for_action = was_paused;
                        if (unpause_for_action) owner->set_runtime_paused(false);
                        if (action_name == "hypnosisUndo") {
                            accepted = owner->hypnosis_undo(scene);
                        } else if (action_name == "hypnosis") {
                            const auto* txt = parsed.find("text");
                            if (txt && txt->is_string() && !txt->as_string().empty() &&
                                client::PlayerDialogue::text_within_bounds(txt->as_string())) {
                                auto draft = target;
                                if (const auto* rid_field = parsed.find("rid");
                                    rid_field && std::holds_alternative<std::uint64_t>(rid_field->storage())) {
                                    const auto rid_idx = rid_field->as_uint64();
                                    if (rid_idx >= 1 && rid_idx <= rows.size()) {
                                        const auto form = rows[static_cast<std::size_t>(rid_idx - 1)].form;
                                        const auto found = std::ranges::find(frozen, form, &Target::form_id);
                                        if (found != frozen.end()) draft = *found;
                                    }
                                }
                                accepted = owner->hypnosis_apply(scene, txt->as_string(),
                                    draft.form_id != 0 ? &draft : nullptr);
                            }
                        } else {
                            const auto* txt = parsed.find("text");
                            if (txt && txt->is_string() && !txt->as_string().empty() &&
                                client::PlayerDialogue::text_within_bounds(txt->as_string())) {
                                accepted = owner->smart_wait_hold(txt->as_string());
                            }
                        }
                        if (!accepted && unpause_for_action) owner->set_runtime_paused(true);
                    }
                    if (!view || epoch != serial) return true;
                    const auto reply = json::write(json::Value::Object{
                        {"version", std::uint64_t{1}}, {"type", "chatSendResult"},
                        {"page", page_id}, {"opening", std::to_string(previous.serial)},
                        {"token", token}, {"generation", std::to_string(previous.generation.value())},
                        {"request", req_id}, {"outcome", accepted ? "accepted" : "refused"}
                    }, {4096, 4, 256, 8, 16});
                    const bool delivered = publish(epoch, reply);
                    if (accepted && view && epoch == serial) close();
                    return delivered || !view || epoch != serial;
                }

                // One-shot per-line Speech Mode or Shortcut Mode override on send/sendDirect/sendAuto/untargetedSend:
                // extract and strip extra keys so MenuBridgeCodec validates cleanly.
                if (action_name == "send" || action_name == "sendDirect" || action_name == "sendAuto" ||
                    action_name == "untargetedSend") {
                    auto obj = parsed.as_object();
                    auto strip_field = [&](std::string_view key) -> std::string {
                        for (auto it = obj.begin(); it != obj.end(); ++it) {
                            if (it->first == key) {
                                std::string val = it->second.is_string() ? it->second.as_string() : std::string{};
                                obj.erase(it);
                                return val;
                            }
                        }
                        return {};
                    };
                    const auto speech_ov = strip_field("speech");
                    const auto mode_ov = strip_field("modeOverride");
                    if (mode_ov == "DIRECTOR" || mode_ov == "CHEATMODE" || mode_ov == "AUTOCHAT" || mode_ov == "INJECTION_CHAT") {
                        one_shot_mode = mode_ov;
                    } else if (speech_ov == "WHISPER" || speech_ov == "CLOSE" || speech_ov == "SHOUT") {
                        one_shot_mode = speech_ov;
                    }
                    if (!speech_ov.empty() || !mode_ov.empty()) {
                        effective_raw = json::write(json::Value{std::move(obj)}, {32768, 8, 16384, 64, 16});
                    }
                }
            }
        } catch (...) {}
    }
    // Handle Chat Scene drawer Item NPC selection (objectTalk) and sending to a chosen Item NPC (objectSend).
    if (has_focus && !objectChoices.empty() && !page_id.empty() &&
        (raw.find(R"("action":"objectTalk")") != std::string::npos ||
         raw.find(R"("action":"objectSend")") != std::string::npos)) {
        try {
            const auto parsed = json::parse(raw);
            const auto* act = parsed.find("action");
            const auto* pg = parsed.find("page");
            const auto* tok = parsed.find("token");
            const auto* op = parsed.find("opening");
            const auto* gen = parsed.find("generation");
            const auto* req = parsed.find("request");
            if (act && act->is_string() && pg && pg->is_string() && pg->as_string() == page_id &&
                tok && tok->is_string() && tok->as_string() == token &&
                op && op->is_string() && op->as_string() == std::to_string(previous.serial) &&
                gen && gen->is_string() && gen->as_string() == std::to_string(previous.generation.value()) &&
                req && std::holds_alternative<std::uint64_t>(req->storage())) {
                const auto req_id = req->as_uint64();
                const auto* obj_field = parsed.find("object");
                const std::uint64_t obj_idx =
                    (obj_field && std::holds_alternative<std::uint64_t>(obj_field->storage()))
                        ? obj_field->as_uint64()
                        : 0ULL;
                if (act->as_string() == "objectTalk" && obj_idx <= objectChoices.size()) {
                    const Target* chosen = obj_idx ? &objectChoices[static_cast<std::size_t>(obj_idx - 1)] : nullptr;
                    if (owner->choose_listener(*scene, chosen)) {
                        selectedObjectIndex = static_cast<std::uint32_t>(obj_idx);
                    }
                    return publish_object_choices(epoch, *scene, *owner);
                }
                if (act->as_string() == "objectSend" && obj_idx >= 1 && obj_idx <= objectChoices.size()) {
                    const auto* txt = parsed.find("text");
                    bool accepted{};
                    if (txt && txt->is_string() && client::PlayerDialogue::text_within_bounds(txt->as_string())) {
                        auto draft = objectChoices[static_cast<std::size_t>(obj_idx - 1)];
                        draft.automatic = false;
                        draft.nearest_fallback = false;
                        accepted = submit(scene, draft, txt->as_string(), false);
                    }
                    if (!view || epoch != serial) return true;
                    const auto reply = json::write(json::Value::Object{
                        {"version", std::uint64_t{1}},
                        {"type", "chatSendResult"},
                        {"page", page_id},
                        {"opening", std::to_string(previous.serial)},
                        {"token", token},
                        {"generation", std::to_string(previous.generation.value())},
                        {"request", req_id},
                        {"outcome", accepted ? "accepted" : "refused"}
                    }, {4096, 4, 256, 8, 16});
                    const bool delivered = publish(epoch, reply);
                    if (accepted && view && epoch == serial) close();
                    return delivered || !view || epoch != serial;
                }
            }
        } catch (...) {
            return false;
        }
    }
    codec.set_info_hud_visible(available() ? ui::is_info_hud_enabled()
                                           : ui::MenuFramework::status_hud_shown().value_or(false));
    const auto event = codec.command(*scene, effective_raw);
    if (!has_focus && !(event.hud && !event.hud->panel)) return true;
    if (event.interact) {
        if (untargeted() || recipientIsObject || !owner->wheel_npc_active(*scene, target) ||
            !owner->connection_ready() || (exchange && exchange->confirming)) return false;
        const bool can_transfer = compareReady && exchange && !exchange->read && !exchange->confirming &&
            exchange->opening == previous.serial && exchangeTarget(exchange->receipt, target, *scene);
        auto& active_picker = picker.emplace();
        active_picker.opening = previous.serial;
        active_picker.transfer_authorized = can_transfer;
        active_picker.expires = Clock::now() + std::chrono::seconds{30};
        active_picker.lastPump = Clock::now();
        compareReady = false;
        return true;
    }
    if (event.exchange_cancel) {
        const bool was_offered = exchange && exchange->offered;
        exchange.reset();
        if (was_offered && !publish(epoch, codec.exchange_state(false))) return false;
        if (!untargeted() && !recipientIsObject && owner->wheel_npc_active(*scene, target) && owner->connection_ready()) {
            return publish(epoch, codec.interactState("available"));
        }
        return true;
    }
    if (event.exchange_confirm) {
        if (!owner->wheel_npc_active(*scene, target) || !exchange || exchange->read || exchange->confirming || exchange->child.is_cancelled() || previous.serial != exchange->opening ||
            exchange->save != commonlib::FlatInteractInspection::exchangeEpoch.load() ||
            Clock::now() >= exchange->expires || !exchangeTarget(exchange->receipt, target, *scene) ||
            commonlib::FlatInteractInspection::exchangeLifetime(target.playthrough_id) != exchange->lifetime) return false;
        auto& choice = *exchange;
        // Demand a fresh live-page echo after consent, even if a previous probe was outstanding.
        expected_echo.clear();
        next_probe = Clock::now();
        choice.confirming = true;
        choice.frame = scene->frame();
        choice.captured = scene->captured_at();
        choice.expires = Clock::now() + std::chrono::seconds{3};
        choice.read = std::make_shared<Exchange::Read>();
        return owner->read_exchange(choice.receipt, choice.child.token(), choice.opening, event.exchange_confirm, choice.read);
    }
    if (exchange && previous != codec.opening()) exchange.reset();
    if (exchange && exchange->confirming) return false;
    if (previous != codec.opening()) hud::retire();
    if (event.hud) {
        hud::submit(previous, target.session, *event.hud);
        if (mcm::owner.load() != mcm::Owner::render) {
            hud::dispatch<PrismaSettingsStore>(false, false);
        }
        return true;
    }
    if (event.info_hud) {
        // The same switch as the Status HUD hotkey; the menu stays open and shows the new state.
        if (available()) {
            const bool shown = ui::toggle_info_hud_enabled();
            return publish(epoch, codec.info_hud_reply(*scene, previous, event.info_hud, shown));
        }
        ui::MenuFramework::toggle_status_hud();
        const auto shown = ui::MenuFramework::status_hud_shown();
        return shown && publish(epoch, codec.info_hud_reply(*scene, previous, event.info_hud, *shown));
    }
    if (event.narrator) {
        if (scene->player().playthrough_id() != target.playthrough_id) return false;
        const auto& press = *event.narrator;
        if (press.act == "library" || press.act == "save") {
            // Bind the same acknowledged, save-owned receipt the other menu readers use.
            if (const auto current = owner->diary_receipt(target.session);
                current && *current && Panels::matches(*current, *scene) && target.playthrough_id == (*current)->playthrough_id)
                narratorMenu.receipt = *current;
            if (narratorMenu.startLibrary(*owner, press, target.session, previous.serial)) return true;
            return publish(epoch, codec.narrator_library(press, press.act == "save" ? "not_sent" : "failed", {}, {}, {}, {}, 0));
        }
        // The next state is sent even when the press changed nothing, so the page always settles.
        (void)owner->narrator_menu_press(scene, press.act, press.narrator);
        codec.narrator_resend();
        return true;
    }
    if (event.life) {
        if (scene->player().playthrough_id() != target.playthrough_id) return false;
        stop_diary_audio();
        diary.back();
        return life.start(*owner, *event.life, target.session, previous.serial);
    }
    if (event.creator) {
        if (scene->player().playthrough_id() != target.playthrough_id) return false;
        if (event.creator->operation == "back") {
            creator.back();
            return true;
        }
        creator.start(*owner, *event.creator, previous);
        // Release SYNTHPause immediately when spawning so Papyrus CreateCharacterByFormIds (PlaceAtMe) runs in live frames.
        if (event.creator->operation == "spawn" && creator.spawning()) {
            FlatMenuPause::sync(false);
        }
        return true;
    }
    if (event.life_map) {
        if (scene->player().playthrough_id() != target.playthrough_id) return false;
        // A map read that cannot start is answered as failed; the menu stays open.
        if (life.startMap(*owner, *event.life_map, target.session, previous.serial)) return true;
        return publish(epoch, codec.life_map(*event.life_map, false, {}, {}, {}));
    }
    if (event.life_write) {
        if (scene->player().playthrough_id() != target.playthrough_id) return false;
        // With no NPC, Run and Remove still act on roster rows; Enrol has nobody to add and is refused.
        const Target nobody{};
        // A stale slot or a second action while one is pending is answered as not sent; the menu stays open.
        if (life.startWrite(*owner, *event.life_write, target.session, previous.serial, frozen.empty() ? nobody : frozen.front()))
            return true;
        return publish(epoch, codec.life_write(*event.life_write, "not_sent"));
    }
    if (event.diary_audio) {
        const auto& audio = *event.diary_audio;
        stop_diary_audio();
        if (audio.stop) return true;
        if (!diary.active() || scene->player().playthrough_id() != target.playthrough_id) {
            return publish(epoch, codec.diary_audio_state(audio.request, audio.entry, "error", "Diary audio unavailable."));
        }
        const auto receipt = owner->diary_receipt(target.session);
        if (!receipt || !*receipt) {
            return publish(epoch, codec.diary_audio_state(audio.request, audio.entry, "error", "No active loaded game."));
        }
        const auto& role = diary.current_role();
        synth::diary::DiaryAudioPlayer::PlayRequest req{
            previous.generation.value(),
            previous.serial,
            audio.request,
            (*receipt)->playthrough_id,
            (*receipt)->session_id,
            role,
            role == "npc" ? diary.current_actor() : 0,
            {},
            audio.entry,
        };
        if (role == "narrator") {
            const auto nav = owner->narrator_menu_view();
            if (nav.state.selected) req.definition_id = nav.state.selected->definition_id;
        }
        diaryAudio = std::make_unique<synth::diary::DiaryAudioPlayer>(synth::diary::DiaryAudioPlayer::Callbacks{
            [owner](const synth::diary::DiaryAudioPlayer::PlayRequest& play_req, std::uint32_t part, std::stop_token stop_tok) {
                synth::diary::DiaryAudioPlayer::FetchResult res;
                try {
                    auto body = synth::diary::DiaryAudioPlayer::encode_request_body(play_req, part);
                    auto fetched = owner->fetch_diary_audio(std::move(body), [stop_tok] { return stop_tok.stop_requested(); });
                    res.ok = fetched.ok;
                    res.http_status = fetched.http_status;
                    res.error_code = std::move(fetched.error_code);
                    res.content_type = std::move(fetched.content_type);
                    res.has_more = fetched.has_more;
                    res.wav_bytes = std::move(fetched.wav_bytes);
                } catch (...) {}
                return res;
            },
            [owner](std::shared_ptr<const std::vector<std::byte>> wav) { return owner->play_diary_wav(std::move(wav)); },
            [owner]() { return owner->diary_playing(); },
            [owner]() { owner->stop_diary_wav(); },
        });
        if (!diaryAudio->play(std::move(req))) {
            diaryAudio.reset();
            return publish(epoch, codec.diary_audio_state(audio.request, audio.entry, "error", "Voice unavailable for this diary author."));
        }
        return true;
    }
    if (event.diary) {
        stop_diary_audio();
        life.back();
        if (scene->player().playthrough_id() != target.playthrough_id) return false;
        return diary.start(*owner, *event.diary, previous);
    }
    if (event.voice) {
        if (scene->player().playthrough_id() != target.playthrough_id) return false;
        // Keep Utilities open so live voice progress updates in place until the player closes it.
        if (owner->connection_ready() && !target.session.is_cancelled())
            (void)ui::detail::voice_import.request(
                event.voice->cancel ? ui::VoiceAction::cancel : ui::VoiceAction::import_all, event.voice->ticket);
        codec.voice_resend();
        const auto reply = codec.voice_progress(ui::detail::voice_import.ticket(),
                                                owner->voice_progress(target.session));
        return reply.empty() || publish(epoch, reply);
    }
    if (event.utility != Codec::UtilityAction::none) {
        if (scene->player().playthrough_id() != target.playthrough_id) return false;
        // All Utilities cards keep the window open so live progress updates in place until the player closes it.
        if (event.utility == Codec::UtilityAction::map_tiles_start ||
            event.utility == Codec::UtilityAction::map_tiles_stop) {
            auto& tile_service = features::bgl::BglMapTileService::instance();
            if (owner->connection_ready() && !target.session.is_cancelled()) {
                if (event.utility == Codec::UtilityAction::map_tiles_start) {
                    tile_service.start_build({}, true, owner->server_base_url());
                } else {
                    tile_service.stop();
                }
            }
            codec.map_tiles_resend();
            const auto progress = tile_service.progress();
            const auto reply = codec.map_tiles_state({progress.running, progress.done, progress.total,
                                                      progress.ready, progress.uploaded, progress.message});
            return reply.empty() || publish(epoch, reply);
        }
        if (owner->connection_ready() && !target.session.is_cancelled()) {
            switch (event.utility) {
            case Codec::UtilityAction::locations_start: (void)owner->start_location_export(); break;
            case Codec::UtilityAction::locations_stop: (void)owner->stop_location_export(); break;
            case Codec::UtilityAction::initialize_start: (void)owner->start_initialize(); break;
            case Codec::UtilityAction::initialize_stop: (void)owner->stop_initialize(); break;
            case Codec::UtilityAction::quests_stop: (void)owner->stop_ai_quests(); break;
            case Codec::UtilityAction::map_tiles_start:
            case Codec::UtilityAction::map_tiles_stop:
            case Codec::UtilityAction::none: break;
            }
        }
        std::string reply;
        switch (event.utility) {
        case Codec::UtilityAction::locations_start:
        case Codec::UtilityAction::locations_stop:
            codec.location_resend();
            reply = codec.location_progress(owner->location_readback());
            break;
        case Codec::UtilityAction::initialize_start:
        case Codec::UtilityAction::initialize_stop:
            codec.initialize_resend();
            reply = codec.initialize_progress(owner->initialize_readback());
            break;
        case Codec::UtilityAction::quests_stop:
            codec.quest_stop_resend();
            reply = codec.quest_stop_state(owner->quest_stop_readback());
            break;
        case Codec::UtilityAction::map_tiles_start:
        case Codec::UtilityAction::map_tiles_stop:
        case Codec::UtilityAction::none: break;
        }
        return reply.empty() || publish(epoch, reply);
    }
    if (event.place) {
        // The Custom Location card keeps the menu open; the answer reaches the page through the pump as placeState.
        if (!owner->connection_ready() || target.session.is_cancelled() ||
            scene->player().playthrough_id() != target.playthrough_id) {
            codec.place_resend();
            return false;
        }
        using Action = utilities::CustomLocation::Action;
        const auto& press = *event.place;
        utilities::CustomLocation::Request request{
            press.action == "placeCreate" ? Action::create : press.action == "placeUpdate" ? Action::update
                : press.action == "placeRemove" ? Action::remove : Action::look,
            press.place, press.name, press.description,
            press.radius <= 0xFFFFFFFFULL ? static_cast<std::uint32_t>(press.radius) : 1U, {}};
        for (std::size_t begin = 0; begin < press.types.size();) {
            const auto end = std::min(press.types.find(',', begin), press.types.size());
            request.tags.emplace_back(press.types.substr(begin, end - begin));
            begin = end + 1;
        }
        // A press the card cannot take now (busy, or for a place no longer shown) still gets the state shown again.
        if (!owner->place_action(std::move(request))) codec.place_resend();
        return true;
    }
    if (event.item_npc) {
        // A refused Create NPC keeps the panel open with the reason; a queued one closes the menu, and the HUD tells the
        // result once the server answers.
        const auto& press = *event.item_npc;
        std::string refusal;
        if (!owner->connection_ready() || !owner->object_npcs_ready() || target.session.is_cancelled() ||
            press.item >= itemNpcChoices.size() || scene->player().playthrough_id() != target.playthrough_id)
            refusal = "Item NPCs are not available right now. Close the menu and try again.";
        else if (auto created = client::ObjectNpcs::menu_command(press.name, press.bio, press.is_private, press.voice); !created)
            refusal = "Type a name of up to 64 characters and a description of up to 1000 characters.";
        else
            refusal = owner->make_item_npc(scene, std::move(*created), itemNpcChoices[press.item]);
        if (!refusal.empty()) return publish(epoch, codec.item_npc_state(press.request, std::move(refusal)));
        close();
        return true;
    }
    if (event.settings) {
        // Keep Group independent of the optional paired reader.
        client::NpcDirectory<client::SynthClient::ContextReceipt> directory;
        client::SynthClient::ContextReceipt knownOwner;
        auto grant = wheelKnownGrant;
        if (wheelDirectoryOwner && owner->menu_receipt(target.session) == wheelDirectoryOwner) {
            directory.capture(wheelDirectoryOwner, *scene, rows, frozen);
            if (grant && directory.active() && Panels::matches(wheelDirectoryOwner, *scene) &&
                scene->player().playthrough_id() == target.playthrough_id)
                knownOwner = wheelDirectoryOwner;
        }
        const auto session = target.session;
        UtilitiesReturn back{target, scene_id, runtime_id, companion_orders_ready};
        close();
        if (epoch != serial || session.is_cancelled() || !foreground() || !available() || captures_input()) return true;
        settings_session = session;
        utilities_return = std::move(back);
        // The wheel Profile slot opens the menu target in the NPC editor. It needs the captured group.
        settings_open_npc = event.settings_npc && directory.active();
        npcDirectory = std::move(directory);
        if (knownOwner) {
            knownSettings.receipt = std::move(knownOwner);
            knownSettings.grant = std::move(grant);
        }
        return create_view();
    }
    if (event.saved) {
        suggestions.reset();
        // One history delete at a time: Delete Events waits for a caption's delete to answer.
        if (line_deletion && event.saved->action == "savedSelect")
            return publish(epoch, codec.saved_state(event.saved->request, "unavailable"));
        const auto reply = saved_step(*owner, target, *scene, &*event.saved);
        return reply.empty() || publish(epoch, reply);
    }
    if (event.line_delete) {
        const auto& asked = *event.line_delete;
        if (line_deletion || saved) return publish(epoch, codec.line_deleted(asked.request, "busy"));
        const auto receipt = owner->saved_receipt(target.session);
        if (!receipt || !*receipt) return publish(epoch, codec.line_deleted(asked.request, "unavailable"));
        auto& pending = line_deletion.emplace(target, asked.request);
        auto job = std::make_shared<client::PluginSession::LineWork>();
        job->session = target.session;
        job->child = pending.child.token();
        job->receipt = *receipt;
        job->speaker = asked.speaker;
        job->text = asked.text;
        job->occurrence = asked.occurrence;
        job->deadline = core::SnapshotClock::now() + std::chrono::seconds{15};
        pending.job = job;
        if (owner->queue_line_delete(std::move(job))) return true;
        line_deletion.reset();
        return publish(epoch, codec.line_deleted(asked.request, "unavailable"));
    }
    using Host = Codec::HostAction;
    using Kind = MenuRequest::Kind;
    if (event.host == Host::server_life || event.host == Host::server_life_history) {
        const bool history = event.host == Host::server_life_history;
        if (!host_request && life.ownsTab(previous.serial, history) && life.receipt &&
            scene->player().playthrough_id() == target.playthrough_id && !target.session.is_cancelled() &&
            owner->background_life_allowed() && owner->diary_receipt(target.session) == life.receipt) {
            host_request = MenuRequest{history ? Kind::server_life_history : Kind::server_life, Target{.session = target.session}};
        }
        return false;
    }
    if (event.host != Host::none && event.host != Host::portrait)
        host_request = MenuRequest{event.host == Host::activate ? Kind::activate :
                                   event.host == Host::deactivate ? Kind::deactivate :
                                   event.host == Host::server_home ? Kind::server_home :
                                   event.host == Host::server_player ? Kind::server_player :
                                   event.host == Host::server_narrators ? Kind::server_narrators :
                                   event.host == Host::server_narrator_diary ? Kind::server_narrator_diary :
                                   event.host == Host::plugins ? Kind::plugins :
                                   event.host == Host::continue_speaking ? Kind::continue_speaking :
                                   event.host == Host::vision_store ? Kind::vision_store :
                                   event.host == Host::vision_describe ? Kind::vision_describe :
                                   event.host == Host::wait_here ? Kind::wait_here :
                                   event.host == Host::release_wait ? Kind::release_wait :
                                   event.host == Host::write_diary ? Kind::write_diary :
                                   event.host == Host::update_npc ? Kind::update_npc :
                                   event.host == Host::follow_player ? Kind::follow_player : Kind::halt, target};
    if (event.control) {
        control_change = event.control;
        // Even a repeated refusal must settle this request when the published selection is unchanged.
        controls_sent.reset();
    }
    if (event.closed) return false;
    for (const auto& message : event.receive) if (!publish(epoch, message)) return false;
    if (!view || epoch != serial) return true;
    // Profile filtering can change row order. Map every published row back through the frozen form and full identity.
    const auto choice = [&](std::uint32_t row) -> const Target* {
        if (!row || row > rows.size()) return nullptr;
        const auto form = rows[row - 1].form;
        const auto found = std::ranges::find(frozen, form, &Target::form_id);
        const auto actor = std::ranges::find(scene->actors(), form, &core::ActorSnapshot::form_id);
        if (found == frozen.end() || actor == scene->actors().end() || !found->matches(*actor) ||
            (core::runtime_form_id(form) && found->runtime_id != core::runtime_actor_store().id_for(form))) return nullptr;
        return &*found;
    };
    const auto visible_members = [&] {
        std::vector<std::uint32_t> members;
        for (std::uint32_t row = 1; row <= rows.size(); ++row) {
            const auto* candidate = choice(row);
            if (candidate && std::ranges::any_of(scene->actors(), [&](const auto& actor) {
                return candidate->matches(actor) && owner->group_member(actor);
            })) members.push_back(row);
        }
        return members;
    };
    if (previous != codec.opening()) directOpening = !target.nearest_fallback;
    if (event.dismiss_suggestions || event.control || event.choose_listener || event.toggle_member ||
        previous != codec.opening()) suggestions.reset();
    const auto eligibleReply = [&](const auto& receipt) {
        return directOpening && owner->suggestions_allowed() &&
            receipt == owner->menu_receipt(target.session) && exchangeTarget(receipt, target, *scene);
    };
    if (event.suggest) {
        const auto receipt = owner->menu_receipt(target.session);
        std::vector<std::string> prior;
        if (suggestions && suggestions->displayed && suggestions->receipt == receipt)
            prior = suggestions->read->replies;
        if (eligibleReply(receipt) && (!suggestions || suggestions->displayed)) {
            suggestions.emplace(target.session, receipt, previous.serial, event.suggest);
            if (owner->queue_suggestions(receipt, suggestions->child.token(), previous.serial, event.suggest,
                                         std::move(prior), suggestions->read)) return true;
            suggestions.reset();
        }
        return publish(epoch, codec.suggestions(event.suggest, {}));
    }
    if (event.choose_listener || event.toggle_member || previous != codec.opening()) {
        bool accepted = true;
        if (event.choose_listener) {
            const auto* chosen = choice(*event.choose_listener);
            accepted = (!*event.choose_listener || chosen) && owner->choose_listener(*scene, chosen);
        } else if (event.toggle_member) {
            if (!*event.toggle_member) owner->end_group();
            else {
                const auto* member = choice(*event.toggle_member);
                accepted = member && owner->toggle_member(*scene, *member);
            }
        }
        if (accepted && event.choose_listener) {
            directOpening = *event.choose_listener == 1;
            if (selectedObjectIndex != 0) {
                selectedObjectIndex = 0;
                if (!publish_object_choices(epoch, *scene, *owner)) return false;
            }
        }
        const auto reply = codec.membership(visible_members(), target.nearest_fallback, accepted,
                                            event.choose_listener, owner->group_size(), event.group_request);
        if (!reply.empty() && !publish(epoch, reply)) return false;
    }
    if (previous != codec.opening()) {
        in_utilities_view = false;
        in_item_npc_view = false;
        stop_diary_audio();
        diary = {};
        creator.back();
        life.back();
        life.cancelWrite();
        life.cancelMap();
        life.receipt.reset();
        narratorMenu.reset();
        expected_echo.clear();
        next_probe = Clock::now();
        if (!codec.in_chat()) {
            // Returned from Chat back to Master Menu: re-bind diary, Background Life, and Exchange for the new opening.
            exchange.reset();
            compareOffer.reset();
            compareReady = false;
            if (const auto current = owner->diary_receipt(target.session);
                current && Panels::matches(*current, *scene) && target.playthrough_id == (*current)->playthrough_id) {
                const auto books = owner->diary_opening();
                if (books.receipt == *current) {
                    life.receipt = *current;
                    diary.opening = books;
                }
            }
            if (!recipientIsObject && !untargeted() && owner->wheel_npc_active(*scene, target) &&
                owner->connection_ready()) {
                if (!publish(epoch, codec.interactState("available"))) return false;
            }
            if (!recipientIsObject && !untargeted() && owner->wheel_npc_active(*scene, target) &&
                exchangeTarget(wheelDirectoryOwner, target, *scene)) {
                const auto stamp = commonlib::FlatInteractInspection::exchangeLifetime(target.playthrough_id);
                if (stamp) {
                    auto& offer = exchange.emplace(target, stamp);
                    if (!owner->read_exchange(offer.receipt, offer.child.token(), offer.opening, 0, offer.read))
                        exchange.reset();
                }
            }
            start_portraits(false);
        } else {
            start_portraits(true);
        }
        if (!objectChoices.empty() && !publish_object_choices(epoch, *scene, *owner)) return false;
    }
    if (!event.dispatch) return true;

    const auto& ticket = *event.dispatch;
    const bool narrator = ticket.command.action == core::MenuBridge::Action::narrator;
    const bool untargeted_send = ticket.command.action == core::MenuBridge::Action::untargeted_send;
    if (ticket.command.action != core::MenuBridge::Action::send && !narrator && !untargeted_send) {
        const auto reply = panels.dispatch(codec, scene, ticket, target.session, owner->menu_receipt(target.session),
            [&](auto work) { return owner->queue_menu_panel(std::move(work)); });
        return reply.empty() || publish(epoch, reply);
    }
    bool accepted;
    try {
        const auto* chosen = (narrator || untargeted_send) ? nullptr
            : event.listener && *event.listener ? choice(*event.listener) : &target;
        accepted = false;
        // The chat opened with no NPC: narrator goes to the private narrator; untargeted_send goes through submit_text
        // (for NARRATOR, INJECTION_LOG, and Everyone audience modes).
        if (narrator) {
            const bool was_paused = owner->runtime_paused();
            if (was_paused) owner->set_runtime_paused(false);
            accepted = untargeted() && owner->submit_narrator_text(scene, ticket.command.text);
            if (!accepted && was_paused) owner->set_runtime_paused(true);
        } else if (untargeted_send) {
            auto draft = target;
            draft.conversation_mode = one_shot_mode;
            accepted = untargeted() && submit(scene, draft, ticket.command.text, false);
        }
        const bool approved = !event.pair || (suggestions && suggestions->displayed &&
            suggestions->request == event.pair && suggestions->opening == previous.serial &&
            suggestions->recent == ChatPanel::get().recent(target.session.generation().value()) &&
            !suggestions->child.is_cancelled() && eligibleReply(suggestions->receipt) &&
            std::ranges::find(suggestions->read->replies, ticket.command.text) != suggestions->read->replies.end());
        suggestions.reset();
        if (chosen && approved) {
            auto draft = *chosen;
            draft.conversation_mode = one_shot_mode;
            if (event.listener) {
                draft.automatic = *event.listener == 0;
                draft.nearest_fallback = draft.automatic;
            }
            // Everyone audience and untargeted chat modes need the full scene snapshot, not a single-actor capture.
            // External Papyrus/API prompts targeting a specific NPC keep that actor's snapshot.
            const auto ctrl = owner->control_state();
            const bool need_full_scene = draft.manual_chat && (ctrl.everyone || ctrl.selection.mode == "NARRATOR" ||
                ctrl.selection.mode == "INJECTION_LOG");
            auto send_scene = scene;
            if (need_full_scene && target.form_id != 0) {
                if (auto full = capture(0); full && view && epoch == serial) send_scene = std::move(full);
            }
            // A hidden member must never receive an Auto message, even from older menu assets.
            if (!draft.nearest_fallback || visible_members().size() == owner->group_size())
                accepted = submit(send_scene, draft, ticket.command.text, event.pair != 0);
        }
    } catch (...) {
        (void)codec.finish_send(*scene, ticket, Codec::Decision::refused);
        throw;
    }
    const auto result = codec.finish_send(*scene, ticket,
        accepted ? Codec::Decision::accepted : Codec::Decision::refused);
    if (!view || epoch != serial) return true;
    const bool delivered = publish(epoch, result);
    // Admission ends composition even when the page misses the acknowledgement.
    if (accepted && view && epoch == serial) close();
    return delivered || !view || epoch != serial;
}
}  // namespace

bool interact_resuming() noexcept {
    return (picker && (picker->step == Picker::Step::releasing || picker->step == Picker::Step::resume ||
                       picker->step == Picker::Step::recording)) ||
           creator.spawning();
}

// Keep paused input separate from ordinary panel commands. Never capture inventory in menu mode.
bool pumpInteract(client::PluginSession& owner, FlatFalloutRuntime& runtime, bool blocked) {
    if (!picker) return false;
    using Step = Picker::Step;
    using Pause = Inspection::Pause;
    const auto epoch = serial;
    const auto fail = [&] {
        if (epoch == serial) close();
        return true;
    };
    try {
        if (blocked || !recipient) return fail();
        if (picker->transfer_authorized && !exchange) return fail();
        const auto target = *recipient;
        const auto now_time = Clock::now();
        const auto current = [&] {
            if (epoch != serial || !picker || !focused || !foreground() || !available() ||
                !views.IsValid(view) || !views.HasFocus(view) || views.GetViewHealth(view) < api::ViewHealth::kDomReady ||
                views.GetViewHealth(view) >= api::ViewHealth::kLoadFailed ||
                picker->opening != codec.opening().serial || target.session.is_cancelled() ||
                target.session.generation() != runtime.generation() ||
                now_time >= picker->expires || now_time - picker->lastPump > std::chrono::milliseconds{500} ||
                commonlib::external_menu_mode_active()) return false;
            if (!picker->transfer_authorized) return true;
            if (!exchange || exchange->child.is_cancelled() || exchange->save != Inspection::exchangeEpoch.load() ||
                exchange->opening != codec.opening().serial || now_time >= exchange->expires || !exchange->receipt)
                return false;
            // Allow SYNTHPause and SYNTHInteractPause to transition cleanly across acquiring and releasing frames.
            if (owner.runtime_paused()) {
                if (picker->step == Step::resume || picker->step == Step::recording) return false;
                if (picker->pause_acquired &&
                    (picker->step == Step::acquiring || picker->step == Step::choosing || picker->step == Step::releasing) &&
                    Inspection::observe(picker->opening) == Pause::invalid) return false;
                return owner.diary_receipt(target.session) == exchange->receipt;
            }
            return owner.menu_receipt(target.session) == exchange->receipt;
        };
        if (!current()) return fail();
        picker->lastPump = now_time;
        if (exchange) exchange->lastPump = now_time;
        Event input;
        if (!expected_echo.empty() && now_time >= deadline) return fail();
        bool invalid{}, echoed{};
        {
            std::scoped_lock lock{gate};
            // The page can answer a focus probe in the same frame as one selection.
            invalid = overflow || !receiving || events.size() > 2;
            while (!invalid && !events.empty()) {
                auto& event = events.front();
                if (event.dom || event.command.empty()) invalid = true;
                else if (event.command == expected_echo) {
                    invalid = echoed;
                    echoed = true;
                } else if (input.command.empty()) input = std::move(event);
                else invalid = true;
                events.pop_front();
            }
        }
        if (invalid) return fail();
        if (echoed) {
            expected_echo.clear();
            next_probe = Clock::now() + std::chrono::seconds{1};
        }
        if (expected_echo.empty() && Clock::now() >= next_probe) {
            expected_echo = R"({"version":1,"type":"focusProbe","token":")" + token +
                R"(","opening":")" + std::to_string(picker->opening) + R"(","nonce":")" + std::to_string(++probe_id) + R"("})";
            deadline = Clock::now() + std::chrono::seconds{3};
            if (!publish(epoch, expected_echo) || !current()) return fail();
        }
        if (!input.command.empty() && picker->step != Step::choosing) return fail();
        const auto page = codec.opening();
        const auto clear = [&] {
            if (!current()) return false;
            if (!picker->transfer_authorized) return true;
            return exchange && Inspection::exchangeLifetime(target.playthrough_id) == exchange->lifetime;
        };
        const auto capture = [&]() -> Snapshot {
            auto scene = runtime.capture_actor_snapshot(Clock::now(), target.form_id);
            if (!scene || !clear()) return {};
            auto enriched = runtime.enrich_actor_snapshot(scene, target.form_id);
            if (picker->transfer_authorized) {
                if (!enriched || !clear() || !exchangeTarget(exchange->receipt, target, *enriched)) return {};
                return enriched;
            }
            return enriched ? enriched : scene;
        };
        const auto inspect = [&](const auto& now, const auto& actor, auto items) {
            return Inspection::inspect(runtime, now, actor, items);
        };
        if (picker->step == Step::prepare) {
            if (!clear()) return fail();
            const auto scene = capture();
            if (!scene) return fail();
            if (picker->transfer_authorized) {
                auto rows = codec.interactBridge().offer_interact(*scene, page, target.session, inspect);
                if (!clear()) return fail();
                if (rows && Inspection::acquire(page.serial)) {
                    // Bind the recipient side before pausing. Zero means absent from a complete inventory.
                    if (const auto it = std::ranges::find(scene->actors(), target.form_id, &core::ActorSnapshot::form_id);
                        it != scene->actors().end()) {
                        for (const auto& item : it->inventory()) picker->recipientCounts[item.form_id] += item.count;
                    }
                    core::MenuBridge::InteractRows extras;
                    std::map<std::uint32_t, unsigned> bases;
                    for (const auto& item : scene->player().inventory()) ++bases[item.form_id];
                    for (const auto& item : scene->player().inventory()) {
                        if (item.valid() && item.form_type == 0x23 && item.form_id != 0xF && !item.equipped && bases[item.form_id] == 1)
                            extras.push_back(item);
                    }
                    picker->extras = std::make_shared<const core::MenuBridge::InteractRows>(std::move(extras));
                    picker->rows = std::move(rows);
                    picker->pause_acquired = true;
                    picker->step = Step::acquiring;
                    picker->expires = exchange->expires = Clock::now() + std::chrono::seconds{2};
                    return true;
                }
                // Gracefully degrade to Describe-only Interact when transfer offer/pause cannot be acquired.
                picker->transfer_authorized = false;
            }
            picker->rows = std::make_shared<const core::MenuBridge::InteractRows>();
            picker->extras = std::make_shared<const core::MenuBridge::InteractRows>(collect_describe_only_items(*scene));
            picker->step = Step::choosing;
            picker->expires = Clock::now() + std::chrono::seconds{60};
            return publish(epoch, codec.interactState("choose", *picker->rows, 0, *picker->extras)) || fail();
        }
        if (picker->step == Step::result) return clear() || fail();
        if (picker->step == Step::recording) {
            if (!exchange || !exchange->read) return fail();
            const auto saved = exchange->read->result.load();
            if (!saved) return true;
            picker->step = Step::result;
            return publish(epoch, codec.interactState(saved > 0 && picker->verified ? "given" : "uncertain")) || fail();
        }
        const auto pause = picker->pause_acquired ? Inspection::observe(page.serial) : Pause::released;
        if (picker->pause_acquired && pause == Pause::invalid) return fail();
        if (picker->step == Step::acquiring) {
            if (pause == Pause::waiting) return true;
            if (pause != Pause::held) return fail();
            picker->step = Step::choosing;
            picker->expires = Clock::now() + std::chrono::seconds{60};
            if (exchange) exchange->expires = picker->expires;
            return publish(epoch, codec.interactState("choose", *picker->rows, 0, *picker->extras)) || fail();
        }
        if (picker->step == Step::choosing) {
            if (picker->pause_acquired && pause != Pause::held) return fail();
            if (input.command.empty()) return true;
            if (auto describe = codec.selectDescribe(input.command)) {
                // Resolve the ordinal against the rows the page was shown: transfer rows first, then the extras.
                const auto shown = std::min<std::size_t>(picker->rows->size(), 256);
                const core::InventoryItemSnapshot* item{};
                if (describe->row && describe->row <= shown) item = &(*picker->rows)[describe->row - 1];
                else if (describe->row > shown && describe->row - shown <= std::min(picker->extras->size(), 512 - shown))
                    item = &(*picker->extras)[describe->row - shown - 1];
                if ((describe->row && !item) || (item && describe->amount > item->count) || !current() ||
                    (picker->pause_acquired && Inspection::observe(page.serial) != Pause::held)) return fail();
                std::string name = item ? item->display_name : std::string{};
                std::ranges::replace_if(name, [](char c) { return static_cast<unsigned char>(c) < 0x20 || c == 0x7F; }, ' ');
                if (name.find_first_not_of(' ') == std::string::npos) name.clear();
                protocol_native::PlayerAction player_action{name, name.empty() ? 0U : static_cast<std::uint32_t>(describe->amount)};
                if (picker->pause_acquired) {
                    Inspection::release(0);
                    picker->pause_acquired = false;
                }
                // Submit immediately without stalling on resumedTicks() or SYNTHPause double-pause.
                const auto scene = runtime.capture_actor_snapshot(Clock::now(), target.form_id);
                const bool sent = submit_interact_description(owner, target, scene, std::move(describe->text), std::move(player_action));
                if (!view || epoch != serial || !picker) return true;
                picker->step = Step::result;
                picker->transfer_authorized = false;
                picker->expires = Clock::now() + std::chrono::milliseconds{sent ? 1500 : 15000};
                if (exchange) exchange->expires = picker->expires;
                return publish(epoch, codec.interactState(sent ? "sent" : "refused")) || fail();
            }
            if (!picker->transfer_authorized || !exchange) return fail();
            picker->request = codec.selectInteract(input.command, target.session);
            if (!picker->request || !current() || Inspection::observe(page.serial) != Pause::held) return fail();
            picker->step = Step::releasing;
            picker->expires = exchange->expires = Clock::now() + std::chrono::seconds{5};
            // Release both SYNTHInteractPause and SYNTHPause together so Give/Compare gets live simulation ticks.
            Inspection::release(page.serial);
            FlatMenuPause::sync(false);
            return true;
        }
        if (picker->step == Step::releasing) {
            if (!picker->transfer_authorized || !exchange) return fail();
            if (pause == Pause::held || pause == Pause::waiting) return true;
            if (pause != Pause::released || !clear()) return fail();
            // Ensure SYNTHPause has also drained before sampling baseline resumedTicks().
            if (Inspection::ownMenuPauseActive() || owner.runtime_paused()) {
                FlatMenuPause::sync(false);
                return true;
            }
            // Sample only after the close receipt. A later UI pump or pre-pause tick cannot prove resume.
            picker->ticks = Inspection::resumedTicks(target.playthrough_id, true);
            if (!picker->ticks) return true;
            if (!expected_echo.empty()) return true;
            picker->step = Step::resume;
            // Require a document echo sent after the menu close, including on a fast server.
            next_probe = Clock::now();
            exchange->read = std::make_shared<Exchange::Read>();
            const auto proposal = codec.interactBridge().pendingInteract();
            return (proposal && owner.read_exchange(exchange->receipt, exchange->child.token(), page.serial,
                picker->request, exchange->read, true, proposal, picker->recipientCounts[proposal->item.form_id])) || fail();
        }
        if (!picker->transfer_authorized || !exchange || pause != Pause::released || !clear()) return fail();
        const auto ticks = Inspection::resumedTicks(target.playthrough_id, false);
        const auto result = exchange->read->result.load();
        if (ticks && ticks < picker->ticks) return fail();
        if (result < 0) {
            picker->step = Step::result;
            Inspection::release(0);
            picker->pause_acquired = false;
            return publish(epoch, codec.interactState("unavailable")) || fail();
        }
        if (!result || !ticks || ticks == picker->ticks || !expected_echo.empty()) return true;
        const auto scene = capture();
        if (!scene || scene->game_time_ticks() <= picker->ticks) return fail();
        const auto chosen = codec.interactBridge().confirm_interact(*scene, page, target.session, inspect);
        if (!chosen || !clear() || Inspection::observe(page.serial) != Pause::released) return fail();
        // Only a complete, compatible recipient inventory supplies the pre-dispatch total.
        const auto& actor = *std::ranges::find(scene->actors(), target.form_id, &core::ActorSnapshot::form_id);
        std::uint64_t count{};
        for (const auto& item : actor.inventory()) {
            if (item.form_id != chosen->item.form_id) continue;
            if (!item.valid() || item.origin_plugin != chosen->item.origin_plugin ||
                item.form_type != chosen->item.form_type) return fail();
            count += item.count;
        }
        {
            std::scoped_lock lock{gate};
            invalid = overflow || !receiving || !events.empty();
        }
        if (invalid || !clear() || Inspection::observe(page.serial) != Pause::released) return fail();
        if (chosen->give) {
            if (actor.teammate() != chosen->recipient_teammate ||
                count != picker->recipientCounts[chosen->item.form_id]) return fail();
            const auto receipt = exchange->receipt;
            const auto child = exchange->child.token();
            const auto id = picker->request;
            synth::runtime::RuntimeActionRequest action{synth::runtime::RuntimeActionName::take_item,
                {chosen->donor.form, chosen->donor.plugin, chosen->playthrough}, chosen->item, child,
                exchange->expires, "interact-" + std::to_string(page.serial) + "-" + std::to_string(id),
                synth::runtime::RuntimeActorIdentity{target.form_id, target.origin_plugin, chosen->playthrough}, chosen->amount};
            action.exchange_epoch = exchange->save;
            action.selected_stack.emplace(chosen->stack.base, chosen->stack.unique, chosen->stack.lifetime,
                                          chosen->recipient_teammate);
            // Close wins until we commit the choice. Never call the engine or close under the queue lock.
            {
                std::scoped_lock lock{gate};
                invalid = overflow || !receiving || !events.empty();
                if (!invalid) picker->step = Step::result;
            }
            if (invalid) return fail();
            const auto result = runtime.execute_action(action);
            if (!clear() || child.is_cancelled() || Inspection::observe(page.serial) != Pause::released) return fail();
            client::PluginSession::GiveReceipt proof{};
            // Reconcile the executor's paired postcondition with both complete owner observations.
            const auto total = [&](const auto& observation, std::uint64_t& units) {
                if (observation.observation != "complete") return false;
                for (const auto& item : observation.items) {
                    if (item.form_id != chosen->item.form_id) continue;
                    if (item.origin_plugin != chosen->item.origin_plugin || item.form_type != chosen->item.form_type)
                        return false;
                    units += item.count;
                }
                return true;
            };
            proof.verified = !result.pending && result.status == synth::runtime::RuntimeActionStatus::succeeded &&
                result.transfer && result.transfer->valid_for(action) &&
                total(result.transfer->donor, proof.donor) && total(result.transfer->recipient, proof.recipient) &&
                proof.donor == chosen->item.count - chosen->amount && proof.recipient == count + chosen->amount;
            picker->verified = proof.verified;
            picker->step = Step::recording;
            picker->expires = exchange->expires = Clock::now() + std::chrono::seconds{15};
            Inspection::release(0);
            picker->pause_acquired = false;
            exchange->read = std::make_shared<Exchange::Read>();
            if (!owner.read_exchange(receipt, child, page.serial, id, exchange->read, true, chosen, count, proof))
                exchange->read->result.store(-1);
            return true;
        }
        picker->step = Step::result;
        picker->expires = exchange->expires = Clock::now() + std::chrono::seconds{15};
        Inspection::release(0);
        picker->pause_acquired = false;
        return publish(epoch, codec.interactState("compared", {}, count)) || fail();
    } catch (...) { return fail(); }
}

// Settings reload only updates game-thread state. Delivery waits for the normal focus checks.
void set_scale(std::uint32_t percent) noexcept {
    requested_scale = percent >= 100 && percent <= 200 && percent % 10 == 0 ? percent : 100;
}

// Resolve once after plugin loading. Never allow SDK discovery to select the VR provider.
bool available() noexcept {
    static const bool discovered = [] {
        module = GetModuleHandleW(L"PrismaUI_F4.dll");
        if (module) {
            if (const auto req = reinterpret_cast<void* (*)(std::uint8_t)>(GetProcAddress(module, "RequestPluginAPI"))) {
                legacy_v1 = static_cast<LegacyPrismaV1*>(req(0));
            }
        }
        const bool ok = module && api::Discover<api::ApiFeature::Core>(api::CoreApiVersion, provider) &&
            provider.HasAnyActiveFocus &&
            api::Discover<api::ApiFeature::View>(api::ViewApiVersion, views) &&
            api::Discover<api::ApiFeature::Interop>(api::InteropApiVersion, interop) &&
            views.CreateView && views.IsValid && views.GetViewHealth && views.Show && views.Hide &&
            views.Focus && views.HasFocus && views.Unfocus && views.Destroy &&
            interop.RegisterJSListener && interop.InteropCall;
        if (ok) (void)api::Discover<api::ApiFeature::Controller>(api::ControllerApiVersion, controller);
        return ok;
    }();
    return discovered && module == GetModuleHandleW(L"PrismaUI_F4.dll") &&
        api::GetRuntimeState() == api::RuntimeState::Ready;
}

bool targeted() noexcept { return recipient && recipient->form_id != 0; }

bool active() noexcept { return view != 0; }

std::optional<MenuRequest> take_request() noexcept { return std::exchange(host_request, std::nullopt); }

// Retain the opening's ownership even if the active plugin session has changed.
std::optional<core::CancellationToken> chat_session() noexcept {
    if (!focused || !recipient || recipient->session.is_cancelled()) return {};
    return recipient->session;
}

// Game thread. Publish only a changed state; the chat opening sends the latest one itself.
void publish_controls(Codec::Controls state) {
    if (settings_session || !focused || !view || state == controls_sent) return;
    if (state.pending || state.mode != "AUTOCHAT") suggestions.reset();
    controls_sent = state;
    const auto epoch = serial;
    if (const auto message = codec.controls(std::move(state)); !message.empty()) (void)publish(epoch, message);
}

std::optional<Codec::ControlChange> take_control() noexcept { return std::exchange(control_change, std::nullopt); }

bool is_focused() noexcept { return focused; }

// Recheck the live view on the game thread before a queued placement can touch the game.
bool creator_focused() noexcept {
    return focused && recipient && !recipient->session.is_cancelled() && creator.spawning() &&
           foreground() && available() && views.IsValid(view) && views.HasFocus(view);
}

ActiveView active_view() noexcept {
    if (!view) return ActiveView::none;
    if (startup_generation.has_value()) return ActiveView::startup;
    if (settings_session.has_value()) return ActiveView::settings;
    if (opening_item_npc || in_item_npc_view) return ActiveView::item_npc;
    if (opening_utilities || in_utilities_view) return ActiveView::utilities;
    if (opening_chat || codec.in_chat()) return ActiveView::chat;
    return ActiveView::menu;
}

bool captures_input() noexcept {
    return active() || flat_server_page::active() || flat_plugins_view::active() || !foreground() || (available() && provider.HasAnyActiveFocus());
}

void close() noexcept {
    hud::retire();
    if (wheel_api) {
        wheel_api->stop();
        wheel_api.reset();
    }
    wheel_npc_id = 0;
    opening_master = false;
    in_utilities_view = false;
    in_item_npc_view = false;
    const auto old = std::exchange(view, 0);
    if (!old && !recipient && !startup_generation && !settings_session) return;
    utilities_return.reset();
    opening_utilities = false;
    if (settings_session) {
        mcm::revoke();
        if (auto editor = commonView.lock()) editor->close();
        commonView.reset();
        settings_session.reset();
        settings_revision = 0;
        profileInspection.reset();
        profileInspectionReader.reset();
        profileBase.reset();
        profileBaseOwner.reset();
        profileInspectionRequest = 0;
        npcEditorWork.reset();
        npcEditorBase.reset();
        npcEditorReader.reset();
        npcEditorBaseOwner.reset();
        npcEditorRequest = 0;
        settings_open_npc = false;
        settings_timeout = {};
    }
    if (startup_generation && startup_probe) startup_probe->request_stop();
    startup_generation.reset();
    check_requested = state_dirty = false;
    startup_notice.clear();
    startup_advice.clear();
    {
        std::scoped_lock lock{gate};
        receiving = false;
        events.clear();
    }
    if (picker) Inspection::release(0);
    picker.reset();
    compareOffer.reset();
    compareReady = false;
    opening_item_npc = false;
    itemNpcChoices.clear();
    page_id.clear();
    objectChoices.clear();
    selectedObjectIndex = 0;
    recipientIsObject = false;
    (void)codec.close(true);
    portraits.close();
    exchange.reset();
    wheelDirectoryOwner.reset();
    wheelKnownGrant.reset();
    knownSettings.close();
    npcDirectory = {};
    portrait_receipt.reset();
    suggestions.reset();
    panels.close(codec);
    stop_diary_audio();
    diaryAudio.reset();
    diary = {};
    creator.back();
    life.back();
    life.cancelWrite();
    life.cancelMap();
    life.receipt.reset();
    narratorMenu.reset();
    saved.reset();
    line_deletion.reset();
    recipient.reset();
    control_change.reset();
    controls_sent.reset();
    native_choices.clear();
    expected_echo.clear();
    scene_id.reset();
    rows.clear();
    frozen.clear();
    runtime_id.clear();
    startup_nonce.clear();
    token.clear();
    published_scale = 100;
    published_theme.clear();
    listening = focused = companion_orders_ready = false;
    if (old && module == GetModuleHandleW(L"PrismaUI_F4.dll") && views.IsValid(old)) {
        if (controller.SetViewOwnsEscape) controller.SetViewOwnsEscape(old, false);
        if (views.HasFocus(old)) views.Unfocus(old);
        views.Hide(old);
        views.Destroy(old);
    }
}

static bool create_view() {
    if (serial == UINT64_MAX) {
        close();
        return false;
    }
    token = std::to_string(++serial);
    deadline = Clock::now() + std::chrono::seconds{5};
    {
        std::scoped_lock lock{gate};
        settings_dom = 0;
        settings_inbox = settings_session.has_value();
        edit_queued = false;
        receiving = true;
        overflow = false;
    }
    // Match Game HUD Colour follows a HUD colour changed since the last page.
    ui::theme::refresh();
    const auto path = settings_session ? "SYNTH/config_manager.html" :
        startup_generation ? "SYNTH/startup.html" : "SYNTH/index.html";
    const auto role = startup_generation ? api::ViewRole::kWidget : api::ViewRole::kPanel;
    view = create_owned_view(path, [](PrismaView id) { enqueue(id, nullptr); }, role);
    if (!view) {
        close();
        return false;
    }
    if (settings_session) {
        std::scoped_lock lock{gate};
        settings_dom = view;
    }
    views.Hide(view);
    return true;
}

void collect_startup_probe() noexcept {
    if (startup_probe && startup_probe->retired()) startup_probe.reset();
}

void stop_startup_probe() noexcept { startup_probe.reset(); }

bool startup_active() noexcept { return startup_generation.has_value(); }

bool open_startup(core::RuntimeGeneration generation) {
    if (!available() || captures_input()) return false;
    startup_generation = generation;
    return create_view();
}

bool open(const core::RuntimeSnapshot& scene, const Target& target, const std::vector<Target>& nearby, bool companion_orders, bool open_chat, bool open_master) {
    if (!available() || captures_input() || target.display_name.empty() || (!target.manual_chat && !open_chat)) return false;
    const bool target_is_actor = std::ranges::any_of(scene.actors(), [&](const auto& actor) { return target.matches(actor); });
    const bool target_is_object = !target_is_actor && target.form_id != 0 && !target.origin_plugin.empty();
    if (!target_is_actor && !target_is_object) return false;
    if (!scene.world() || !scene.world()->scene || target.session.is_cancelled() ||
        target.session.generation() != scene.generation()) return false;
    std::string resolved_runtime_id;
    if (target_is_actor && core::runtime_form_id(target.form_id)) {
        resolved_runtime_id = core::runtime_actor_store().id_for(target.form_id);
        if (resolved_runtime_id.empty()) return false;
    }
    runtime_id = std::move(resolved_runtime_id);
    opening_item_npc = false;
    opening_chat = open_chat;
    opening_master = open_master;
    recipient = target;
    recipientIsObject = target_is_object;
    if (!runtime_id.empty()) recipient->runtime_id = runtime_id;
    companion_orders_ready = target_is_actor && companion_orders;
    native_choices = nearby;
    scene_id = scene.world()->scene;
    objectChoices.clear();
    selectedObjectIndex = 0;
    frozen.clear();
    rows.clear();
    // Straight-line game units from the player, as the scene list shows; zero when the actor is not in this capture.
    const auto distance = [&](std::uint32_t form) -> std::uint32_t {
        const auto it = std::ranges::find(scene.actors(), form, &core::ActorSnapshot::form_id);
        if (it == scene.actors().end()) return 0;
        const auto& a = it->position();
        const auto& b = scene.player().position();
        const double units = std::hypot(a.x - b.x, a.y - b.y, a.z - b.z);
        return std::isfinite(units) && units < 1e9 ? static_cast<std::uint32_t>(units) : 0;
    };
    if (target_is_actor) {
        frozen = {*recipient};
        rows = {{target.form_id, target.display_name, {}, true, distance(target.form_id)}};
    } else {
        objectChoices.push_back(*recipient);
        selectedObjectIndex = 1;
    }
    for (const auto& other : nearby) {
        if (other.display_name.empty()) continue;
        const bool is_actor = std::ranges::any_of(scene.actors(), [&](const auto& actor) { return other.matches(actor); });
        if (is_actor) {
            if (rows.size() >= 16 || std::ranges::find(rows, other.form_id, &Codec::Row::form) != rows.end()) continue;
            frozen.push_back(other);
            rows.push_back({other.form_id, other.display_name, {}, true, distance(other.form_id)});
        } else if (other.form_id != 0 && !other.origin_plugin.empty() && objectChoices.size() < 24 &&
                   std::ranges::none_of(objectChoices, [&](const auto& seen) { return seen.form_id == other.form_id; })) {
            objectChoices.push_back(other);
        }
    }
    return create_view();
}

bool open_untargeted(const core::RuntimeSnapshot& scene, const core::CancellationToken& session, bool open_chat) {
    const auto& save = scene.player().playthrough_id();
    if (!available() || captures_input() || !scene.world() || !scene.world()->scene ||
        !scene.world()->scene->valid(scene.world()->interior) || session.is_cancelled() ||
        session.generation() != scene.generation() || save.empty() || save == "unknown") return false;
    runtime_id.clear();
    opening_item_npc = false;
    opening_chat = open_chat;
    opening_master = !open_chat;
    recipient = Target{.session = session, .playthrough_id = save};
    companion_orders_ready = false;
    native_choices.clear();
    scene_id = scene.world()->scene;
    objectChoices.clear();
    selectedObjectIndex = 0;
    recipientIsObject = false;
    frozen.clear();
    rows.clear();
    return create_view();
}

bool open_utilities(const core::RuntimeSnapshot& scene, const core::CancellationToken& session) {
    const auto& save = scene.player().playthrough_id();
    if (!available() || captures_input() || !scene.world() || !scene.world()->scene ||
        !scene.world()->scene->valid(scene.world()->interior) || session.is_cancelled() ||
        session.generation() != scene.generation() || save.empty() || save == "unknown") return false;
    runtime_id.clear();
    opening_item_npc = false;
    opening_chat = false;
    opening_master = false;
    opening_utilities = true;
    recipient = Target{.session = session, .playthrough_id = save};
    companion_orders_ready = false;
    native_choices.clear();
    scene_id = scene.world()->scene;
    objectChoices.clear();
    selectedObjectIndex = 0;
    recipientIsObject = false;
    frozen.clear();
    rows.clear();
    if (!create_view()) {
        opening_utilities = false;
        return false;
    }
    return true;
}

bool open_configure_npc(client::PluginSession& owner, const core::RuntimeSnapshot& scene, const Target& target,
                        const std::vector<Target>& nearby) {
    if (!available() || captures_input() || target.display_name.empty() || target.form_id == 0 ||
        !scene.world() || !scene.world()->scene || target.session.is_cancelled() ||
        target.session.generation() != scene.generation()) return false;
    std::vector<Target> dir_frozen{target};
    std::vector<Codec::Row> dir_rows{{target.form_id, target.display_name, {}, true, 0}};
    for (const auto& other : nearby) {
        if (other.display_name.empty() || other.form_id == 0 || other.form_id == target.form_id) continue;
        if (dir_rows.size() >= 16) break;
        if (std::ranges::any_of(scene.actors(), [&](const auto& actor) { return other.matches(actor); })) {
            dir_frozen.push_back(other);
            dir_rows.push_back({other.form_id, other.display_name, {}, true, 0});
        }
    }
    client::NpcDirectory<client::SynthClient::ContextReceipt> directory;
    if (const auto receipt = owner.menu_receipt(target.session)) {
        directory.capture(receipt, scene, dir_rows, dir_frozen);
    }
    if (!directory.active()) return false;
    settings_session = target.session;
    utilities_return = UtilitiesReturn{target, scene.world()->scene, {}, false};
    settings_open_npc = true;
    npcDirectory = std::move(directory);
    if (!create_view()) {
        close();
        return false;
    }
    return true;
}

bool open_item_npc(const core::RuntimeSnapshot& scene, const core::CancellationToken& session) {
    const auto& save = scene.player().playthrough_id();
    if (!available() || captures_input() || !scene.world() || !scene.world()->scene ||
        !scene.world()->scene->valid(scene.world()->interior) || session.is_cancelled() ||
        session.generation() != scene.generation() || save.empty() || save == "unknown") return false;
    runtime_id.clear();
    recipient = Target{.session = session, .playthrough_id = save};
    companion_orders_ready = false;
    native_choices.clear();
    scene_id = scene.world()->scene;
    objectChoices.clear();
    selectedObjectIndex = 0;
    recipientIsObject = false;
    frozen.clear();
    rows.clear();
    opening_item_npc = true;
    opening_chat = false;
    opening_master = false;
    if (!create_view()) {
        opening_item_npc = false;
        return false;
    }
    return true;
}

// One bounded probe across openings. A retired check can finish, but cannot populate another page.
static bool update_connection(const config::ServerConfig& server) {
    const auto now = Clock::now();
    if (startup_probe) {
        const auto result = startup_probe->notice().last_result();
        if (result) {
            if (probe_opening == serial && probe_config == server) {
                connection = *result ? Codec::Connection::reachable : Codec::Connection::unreachable;
                server_version = *result ? startup_probe->server_version() : std::string{};
                startup_advice.clear();
                // Incompatible state: the server answers, but not in a protocol this mod speaks.
                if (const auto range = *result ? startup_probe->server_protocols() : std::nullopt) {
                    if (range->min_client_protocol > session_protocol) startup_advice = "Update the SYNTH mod.";
                    else if (range->protocol < session_protocol) startup_advice = "Update the SYNTH server.";
                    if (!startup_advice.empty()) connection = Codec::Connection::mismatch;
                }
                state_dirty = true;
            }
            startup_probe.reset();
        }
    }
    if (probe_opening == serial && probe_config != server) check_requested = true;
    if (check_requested && !startup_probe && now >= retry_after) {
        check_requested = false;
        retry_after = now + std::chrono::seconds{1};
        probe_opening = serial;
        probe_config = server;
        try {
            startup_probe = std::make_unique<client::ConnectionMonitor>(
                std::make_unique<client::WinHttpTransport>(server.base_url, server.connect_timeout_ms));
            startup_probe->pump(now);
            connection = Codec::Connection::checking;
        } catch (...) {
            startup_probe.reset();
            connection = Codec::Connection::unavailable;
        }
        state_dirty = true;
    }
    if (check_requested && connection != Codec::Connection::checking) {
        connection = Codec::Connection::checking;
        state_dirty = true;
    }
    if (!state_dirty && published_scale == requested_scale) return true;
    state_dirty = false;
    published_scale = requested_scale;
    auto msg = codec.startup_state(token, connection, published_scale, startup_info());
    try {
        const auto parsed = json::parse(msg, {16384, 6, 4096, 32, 16});
        if (parsed.is_object()) {
            auto obj = parsed.as_object();
            const bool socket_ready = connection == Codec::Connection::reachable && server.wake_channel;
            obj.emplace_back("socket", socket_ready);
            if (connection == Codec::Connection::mismatch && startup_advice == "Update the SYNTH server.") {
                for (auto& [k, v] : obj) {
                    if (k == "status") { v = std::string{"legacy"}; break; }
                }
            }
            msg = json::write(json::Value{std::move(obj)}, {16384, 6, 4096, 32, 16});
        }
    } catch (...) {}
    return publish(serial, msg);
}

// A challenge before focus proves the listener is bound. Later echoes also prove
// the page accepted the last full snapshot, including its opening and revision.
static bool pump_settings(client::PluginSession& argOwner, Capture argCapture, Capture argIdleCapture = nullptr) {
    const auto now = Clock::now();
    // Expired challenges and edits cannot be renewed by a late reply or queued command.
    if ((!expected_echo.empty() && now >= deadline) ||
        (settings_timeout != Clock::time_point{} && now >= settings_timeout)) return false;
    const mcm::Page page{serial, settings_session->generation().value()};
    // Copy readiness on the game thread. Only a validated Refresh can replace the opening sample.
    const auto sampleReady = [&]() -> std::optional<bool> {
        if (!settings_session || serial != page.opening || settings_session->is_cancelled() ||
            settings_session->generation().value() != page.generation || argOwner.halting()) return std::nullopt;
        return argOwner.connection_ready();
    };
    Event event;
    std::string_view npcCommand;
    {
        std::scoped_lock lock{gate};
        if (overflow) return false;
        if (!events.empty()) {
            event = std::move(events.front());
            events.pop_front();
            if (event.edit) edit_queued = false;
        }
    }
    // Recapture at most once per frame, even if the initial snapshot arrives on the focus tick.
    std::optional<bool> knownBound;
    const auto pumpKnown = [&](std::string_view argCommand, std::string* argInitial) {
        if (!knownBound) {
            Snapshot scene;
            if (knownSettings.receipt && utilities_return && argCapture) {
                // A failed optional capture retires Known without dropping an unrelated draft.
                // Keep observing transient losses even when Known has never been opened or was discarded.
                const bool idle = argIdleCapture && !argInitial && argCommand.empty() && knownSettings.bridge &&
                    !knownSettings.bridge->needsFullCapture();
                try { scene = (idle ? argIdleCapture : argCapture)(utilities_return->target.form_id); }
                catch (const std::exception&) {}
            }
            knownBound = scene && scene->variant() == core::RuntimeVariant::flat &&
                Panels::matches(knownSettings.receipt, *scene) && utilities_return &&
                std::ranges::any_of(scene->actors(), [&](const auto& argActor) {
                    return argActor.alive() && !argActor.disabled() && utilities_return->target.matches(argActor);
                });
        }
        if (!settings_session || serial != page.opening || settings_session->is_cancelled() ||
            !foreground() || !available() || !views.IsValid(view) || !views.HasFocus(view) ||
            mcm::live() != page) return false;
        if (auto reply = knownSettings.step(argOwner, *settings_session, page.opening, *knownBound, argCommand, argInitial)) {
            interop.InteropCall(view, mcm::Bridge::receiver, reply->c_str());
            if (!settings_session || serial != page.opening || mcm::live() != page) return false;
        }
        return true;
    };
    // Poll before other panels' early returns. Never submit a Known intent as an editor write.
    const bool knownCommand = event.command.starts_with(knownPrefix);
    if (focused && (knownSettings.receipt || (knownSettings.bridge && knownCommand)) &&
        !pumpKnown(knownCommand && settings_revision ? std::string_view{event.command} : std::string_view{}, nullptr))
        return false;
    if (knownCommand) event.command.clear();
    if (event.dom) {
        if (event.dom != view) return true;
        if (listening) return false;
        listening = true;
        interop.RegisterJSListener(view, mcm::Bridge::listener, [](const char* text) { enqueue(0, text, true); });
        next_probe = now;
    } else if (!event.command.empty() && event.command == expected_echo) {
        expected_echo.clear();
        next_probe = now + std::chrono::seconds{1};
        if (!focused) {
            if (provider.HasAnyActiveFocus() || views.GetViewHealth(view) < api::ViewHealth::kDomReady ||
                !focus_view() || !settings_session || serial != page.opening || settings_session->is_cancelled()) return false;
            settings_timeout = now + std::chrono::seconds{5};
            mcm::begin(page, *settings_session, settings_timeout, sampleReady());
        }
    } else if (focused && event.command.starts_with(R"({"type":"settings.utilities.v1",)")) {
        const auto editor = commonView.lock();
        if (!utilities_return || settings_timeout != Clock::time_point{} ||
            (editor && editor->bridge.busy()) || (profileInspection && !profileInspection->expected.empty()) ||
            (npcEditorWork && npcEditorWork->editor == "save") ||
            !mcm::leave_for_utilities(page, settings_revision, event.command)) return true;
        auto back = std::move(*utilities_return);
        close();
        if (serial != page.opening || back.target.session.is_cancelled() || !available() || captures_input()) return true;
        // Recreate only the original target. handle() recaptures it before granting any access.
        recipient = std::move(back.target);
        scene_id = std::move(back.scene);
        runtime_id = std::move(back.runtime);
        companion_orders_ready = back.companion_orders_ready;
        if (untargeted()) {
            frozen.clear();
            rows.clear();
        } else {
            frozen = {*recipient};
            rows = {{recipient->form_id, recipient->display_name, {}}};
        }
        opening_utilities = true;
        return create_view();
    } else if (!event.command.empty() && focused && !event.command.starts_with(R"({"type":"mcmProbe",)")) {
        if (event.command.starts_with(R"({"type":"settings.globals.v1",)") ||
            event.command.starts_with(R"({"type":"settings.common.)") ||
            event.command.starts_with(R"({"type":"settings.draft.v1",)")) {
            auto editor = argOwner.openCommon();
            if (!settings_revision || settings_session->is_cancelled() || mcm::live() != page) return false;
            if (auto previous = commonView.lock(); previous && previous != editor) return false;
            commonView = editor;
            editor->opening->store(page.opening);
            // Rejections have no callback. The page recovers with a newer read.
            (void)editor->bridge.command(event.command, event.expires);
            return true;
        }
        // Browser activation can steal focus. Accept one canonical handoff, then retire this opening.
        if (event.command.starts_with(webPrefix)) {
            // A reopened page may not have visited Globals yet. Check the retained session draft.
            const auto editor = argOwner.commonEditor().lock();
            if (!settings_revision || settings_timeout != Clock::time_point{} || (editor && editor->bridge.blocksWeb()) || profileInspection || npcEditorWork ||
                !sampleReady().value_or(false) || !foreground() || !available() || !views.IsValid(view) ||
                !views.HasFocus(view) || !mcm::ready_for_web(page)) return true;
            using Page = client::PluginSession::DashboardPage;
            const auto prefix = std::string{webPrefix} + R"("opening":")" + std::to_string(page.opening) +
                R"(","generation":")" + std::to_string(page.generation) + R"(","revision":")" +
                std::to_string(settings_revision) + R"(","destination":")";
            if (!event.command.starts_with(prefix)) return true;
            const auto destination = std::string_view{event.command}.substr(prefix.size());
            // The page opens in the in-game server page once Settings has closed, else in the web browser.
            const auto openPage = [&](const std::string& argUrl, auto argBrowser) {
                return !argUrl.empty() && (flat_server_page::request(argUrl, settings_session->generation()) || argBrowser());
            };
            for (const auto& [name, route] : {std::pair{"models", Page::models}, {"profiles", Page::profiles},
                    {"narrators", Page::narrators}, {"prompts", Page::prompts}, {"settings", Page::settings},
                    {"npcs", Page::npcs}}) {
                if (destination == std::string{name} + R"("})")
                    return !openPage(argOwner.dashboard_url(route), [&] { return argOwner.open_control_panel(route); });
            }
            if (destination.starts_with("profile:") && profileBase && profileBaseOwner &&
                argOwner.globalsReceipt(*settings_session) == profileBaseOwner) {
                for (const auto id : profileBase->editorIds) {
                    if (destination == "profile:" + std::to_string(profileBase->request) + ":" + std::to_string(id) + R"("})")
                        return !openPage(argOwner.dashboard_url(Page::profiles, id),
                                         [&] { return argOwner.open_control_panel(Page::profiles, id); });
                }
            }
            if (destination.starts_with("group:")) {
                const auto& group = npcDirectory.editors(argOwner.diary_receipt(*settings_session));
                for (std::size_t i = 0; i < group.size(); ++i) {
                    if (destination != "group:" + std::to_string(npcDirectory.displayedRequest()) + ":" +
                        std::to_string(i) + R"("})") continue;
                    const auto& actor = group[i];
                    return !openPage(argOwner.placed_editor_url(actor.form_id, actor.playthrough_id, actor.origin_plugin),
                        [&] { return argOwner.open_placed_editor(actor.form_id, actor.playthrough_id, actor.origin_plugin); });
                }
            }
            if (knownSettings.receipt && knownSettings.bridge && knownBound.value_or(false)) {
                const auto request = knownSettings.bridge->displayedRequest();
                if (destination == "known:" + std::to_string(request) + R"("})") {
                    if (const auto item = knownSettings.bridge->editor()) {
                        const auto form = "local-" + item->local;
                        const auto& playthrough = knownSettings.receipt->playthrough_id;
                        return !openPage(argOwner.placed_editor_url(form, playthrough, item->plugin),
                            [&] { return argOwner.open_placed_editor(form, playthrough, item->plugin); });
                    }
                }
            }
            return true;
        }
        if (event.command.starts_with(npcEditorPrefix)) {
            if (!settings_revision) return false;
            auto work = std::make_shared<client::NativeNpcEditor>();
            work->opening = page.opening;
            work->generation = page.generation;
            work->request = npcEditorRequest + 1;
            const auto receipt = argOwner.globalsReceipt(*settings_session);
            // Ignore duplicates without retiring a newer request or consuming its sequence.
            if (!work->accept(event.command, npcEditorBase.get())) return true;
            bool valid = work->editor != "read" && receipt == npcEditorBaseOwner;
            // Moves need the game unpaused. Close Settings, then the pump runs it.
            if (work->editor == "move") {
                const auto form = valid && receipt ? FlatNpcTravel::placedForm(work->actor, work->plugin) : 0;
                // Leave only as Utilities does: no Settings, Globals or profile write may still be waiting.
                const auto editor = commonView.lock();
                if (!form || settings_timeout != Clock::time_point{} || (editor && editor->bridge.busy()) ||
                    (profileInspection && !profileInspection->expected.empty()) || !mcm::leave_for_move(page)) return true;
                using Action = NpcTravel::Action;
                const auto session = *settings_session;
                close();
                pending_move = PendingMove{{form, work->plugin, receipt->playthrough_id,
                    work->move == "visit" ? Action::VISIT : work->move == "teleport" ? Action::TELEPORT : Action::RETURN},
                    session, {}, now + std::chrono::seconds{5}};
                return true;
            }
            // A read names a listed NPC. Resolve it to the placement the web handoff would open.
            if (work->editor == "read" && receipt) {
                if (knownSettings.receipt && knownSettings.bridge && knownBound.value_or(false) &&
                    knownSettings.receipt->playthrough_id == receipt->playthrough_id &&
                    work->target == "known:" + std::to_string(knownSettings.bridge->displayedRequest())) {
                    if (const auto item = knownSettings.bridge->editor()) {
                        work->actor = "local-" + item->local;
                        work->plugin = item->plugin;
                        valid = true;
                    }
                } else if (work->target.starts_with("group:")) {
                    const auto& group = npcDirectory.editors(argOwner.diary_receipt(*settings_session));
                    for (std::size_t i = 0; i < group.size(); ++i) {
                        if (work->target != "group:" + std::to_string(npcDirectory.displayedRequest()) + ":" + std::to_string(i) ||
                            group[i].playthrough_id != receipt->playthrough_id) continue;
                        work->actor = group[i].form_id;
                        work->plugin = group[i].origin_plugin;
                        valid = true;
                    }
                }
            }
            npcEditorBase.reset();
            npcEditorBaseOwner.reset();
            npcEditorRequest = work->request;
            npcEditorWork = work;
            npcEditorReader = receipt;
            npcEditorDeadline = now + std::chrono::seconds{9};
            if (!valid || !npcEditorReader || !argOwner.readNpcEditor(work, npcEditorReader))
                work->result.store(std::make_shared<const std::string>(work->unavailable()));
            return true;
        }
        if (event.command.starts_with(R"({"type":"settings.profiles.v1",)")) {
            if (!settings_revision) return false;
            auto read = std::make_shared<client::NativeProfiles>();
            read->opening = page.opening;
            read->generation = page.generation;
            read->request = profileInspectionRequest + 1;
            const auto receipt = argOwner.globalsReceipt(*settings_session);
            // Ignore duplicates without retiring a newer request or consuming its sequence.
            if (!read->accept(event.command, profileBase.get())) return true;
            const bool valid = read->expected.empty() || receipt == profileBaseOwner;
            profileBase.reset();
            profileBaseOwner.reset();
            profileInspectionRequest = read->request;
            profileInspection = read;
            profileInspectionReader = receipt;
            profileInspectionDeadline = now + std::chrono::seconds{9};
            if (!valid || !profileInspectionReader || !argOwner.readProfiles(read, profileInspectionReader))
                read->result.store(std::make_shared<const std::string>(read->unavailable()));
            return true;
        }
        if (!settings_revision) return false;
        if (event.command.starts_with(R"({"type":"settings.npcs.v1",)")) {
            npcCommand = event.command;
        } else {
            settings_timeout = now + std::chrono::seconds{5};
            if (!expected_echo.empty() && deadline < settings_timeout) settings_timeout = deadline;
            if (!mcm::submit(page, std::move(event.command), settings_timeout, sampleReady())) return false;
        }
    }
    if (!listening) return true;
    if (!settings_session || serial != page.opening || settings_session->is_cancelled() ||
        !foreground() || !available() || !views.IsValid(view) || (focused && !views.HasFocus(view))) return false;
    const auto health = views.GetViewHealth(view);
    if (health < api::ViewHealth::kDomReady || health >= api::ViewHealth::kLoadFailed) return false;
    if (focused) {
        if (mcm::live() != page) return false;
        if (auto editor = commonView.lock()) {
            if (editor != argOwner.commonEditor().lock() || editor->opening->load() != page.opening)
                return false;
            if (auto answer = editor->bridge.pump()) {
                if (settings_session->is_cancelled() || mcm::live() != page) return false;
                interop.InteropCall(view, mcm::Bridge::receiver, answer->c_str());
                return true;
            }
        }
        if (npcDirectory.active() || !npcCommand.empty()) {
            const auto receipt = argOwner.diary_receipt(*settings_session);
            const auto reply = npcDirectory.poll(npcCommand, page.opening, page.generation, receipt);
            if (!reply.empty()) {
                interop.InteropCall(view, mcm::Bridge::receiver, reply.c_str());
                return true;
            }
        }
        if (profileInspection) {
            auto answer = profileInspection->result.load();
            if (now >= profileInspectionDeadline || (answer && (!profileInspectionReader || argOwner.globalsReceipt(*settings_session) != profileInspectionReader)))
                answer = std::make_shared<const std::string>(profileInspection->unavailable());
            if (answer) {
                if (*answer != profileInspection->unavailable()) {
                    profileBase = profileInspection;
                    profileBaseOwner = profileInspectionReader;
                }
                profileInspection.reset();
                profileInspectionReader.reset();
                interop.InteropCall(view, mcm::Bridge::receiver, answer->c_str());
                return true;
            }
        }
        if (npcEditorWork) {
            auto answer = npcEditorWork->result.load();
            if (now >= npcEditorDeadline || (answer && (!npcEditorReader || argOwner.globalsReceipt(*settings_session) != npcEditorReader)))
                answer = std::make_shared<const std::string>(npcEditorWork->unavailable());
            if (answer) {
                if (*answer != npcEditorWork->unavailable()) {
                    npcEditorBase = npcEditorWork;
                    npcEditorBaseOwner = npcEditorReader;
                }
                npcEditorWork.reset();
                npcEditorReader.reset();
                interop.InteropCall(view, mcm::Bridge::receiver, answer->c_str());
                return true;
            }
        }
        if (expected_echo.empty()) {
            if (auto reply = mcm::take(page)) {
                settings_timeout = {};
                if (reply->empty()) return mcm::live() == page; // ignore malformed or replayed events
                if (!settings_revision && reply->ends_with('}') && reply->size() + 11 <= 65536)
                    reply->insert(reply->size() - 1, R"(,"web":true)");
                if (!settings_revision && argOwner.connection_ready() && reply->ends_with('}') && reply->size() + 17 <= 65536)
                    reply->insert(reply->size() - 1, R"(,"connected":true)");
                // This host answers settings.npc.v1. Older views ignore the flag.
                if (!settings_revision && reply->ends_with('}') && reply->size() + 17 <= 65536)
                    reply->insert(reply->size() - 1, R"(,"npcEditor":true)");
                if (!settings_revision && std::exchange(settings_open_npc, false) && reply->ends_with('}') &&
                    reply->size() + 15 <= 65536)
                    reply->insert(reply->size() - 1, R"(,"openNpc":true)");
                if (!settings_revision && knownSettings.receipt && !pumpKnown({}, &*reply)) return false;
                ++settings_revision;
                next_probe = now;
                interop.InteropCall(view, mcm::Bridge::receiver, reply->c_str());
                return true;
            }
        }
        if (!settings_revision) return true;
    }
    if (!expected_echo.empty()) return true;
    if (now >= next_probe) {
        expected_echo = R"({"type":"mcmProbe","opening":")" + token +
            R"(","generation":")" + std::to_string(page.generation) +
            (utilities_return && !argOwner.halting() && argOwner.connection_ready() && ui::detail::voice_import.ticket()
                ? R"(","utilities":true,"revision":")" : R"(","revision":")") + std::to_string(settings_revision) +
            R"(","nonce":")" + std::to_string(++probe_id) + R"("})";
        deadline = now + std::chrono::seconds{5};
        interop.InteropCall(view, mcm::Bridge::receiver, expected_echo.c_str());
    }
    return true;
}

static std::optional<Fallback> pump_view(client::PluginSession* owner, core::RuntimeGeneration generation,
    bool blocked, Capture capture, Submit submit, const config::ServerConfig* server, Capture argIdleCapture) {
    if (!active()) return {};
    if (blocked || !foreground() || (settings_session ?
        (!owner || generation != settings_session->generation() || settings_session->is_cancelled()) : startup_generation ?
        (!server || generation != *startup_generation) :
        (!owner || !recipient || generation != recipient->session.generation() || recipient->session.is_cancelled()))) {
        close();
        return {};
    }
    const auto failure = [] {
        std::optional<Fallback> fallback;
        if (!opening_utilities && active() && recipient && !untargeted() && !recipientIsObject && !focused && foreground() && !recipient->session.is_cancelled() &&
            (!available() || !provider.HasAnyActiveFocus() || (views.IsValid(view) && views.HasFocus(view))))
            fallback = Fallback{*recipient, std::move(native_choices)};
        close();
        return fallback;
    };
    if (!available() || !views.IsValid(view)) return failure();
    if (!focused && (GetAsyncKeyState(VK_ESCAPE) & 0x8000) != 0) {
        close();
        return {};
    }
    if (!focused ? provider.HasAnyActiveFocus() : !views.HasFocus(view)) {
        REX::INFO("SYNTH flat_menu_focus_lost site=pump_view focused={} any_focus={} view_focus={} settings={} startup={}",
            focused, provider.HasAnyActiveFocus(), views.HasFocus(view),
            settings_session.has_value(), startup_generation.has_value());
        close();
        return {};
    }
    const auto health = views.GetViewHealth(view);
    if (health >= api::ViewHealth::kLoadFailed || (!focused && Clock::now() >= deadline) ||
        (focused && health < api::ViewHealth::kDomReady)) return failure();
    // Every SYNTH page loads theme.js; its shared setter applies the Theme Colour before the page is shown.
    if (health >= api::ViewHealth::kDomReady) {
        if (auto hue = ui::theme::css(); hue != published_theme) {
            interop.InteropCall(view, "synthTheme", hue.c_str());
            published_theme = std::move(hue);
        }
    }
    if (settings_session) {
        const auto epoch = serial;
        try {
            if (pump_settings(*owner, capture, argIdleCapture)) return {};
        } catch (...) {}
        if (epoch == serial) close();
        return {};
    }
    if (exchange) {
        const auto now = Clock::now();
        if (now - exchange->lastPump > std::chrono::milliseconds{500}) exchange->child.cancel();
        exchange->lastPump = now;
    }
    // InteropCall has no delivery result. Require a round trip even on an idle page.
    if (focused) {
        const auto now = Clock::now();
        if (!expected_echo.empty() && now >= deadline) return failure();
        if (expected_echo.empty() && now >= next_probe) {
            const auto epoch = serial;
            const auto ping = R"({"version":1,"type":"focusProbe","token":")" + token +
                R"(","opening":")" + std::to_string(startup_generation ? serial : codec.opening().serial) +
                R"(","nonce":")" + std::to_string(++probe_id) + R"("})";
            expected_echo = ping;
            deadline = now + std::chrono::seconds{5};
            if (!publish(epoch, ping)) return failure();
            if (!view || serial != epoch) return {};
        }
    }
    if (focused && startup_generation) {
        try {
            const auto epoch = serial;
            if (!update_connection(*server)) return failure();
            if (!view || serial != epoch) return {};
        } catch (...) { return failure(); }
    } else if (focused) {
        try {
            const auto epoch = serial;
            const auto recent = codec.recent_context();
            if (!recent.empty()) suggestions.reset();
            if (suggestions && owner && recipient) {
                const auto& pending = *suggestions;
                const bool invalid = pending.child.is_cancelled() || pending.opening != codec.opening().serial ||
                    pending.receipt != owner->menu_receipt(recipient->session) || !owner->suggestions_allowed() ||
                    (!pending.displayed && Clock::now() >= pending.deadline);
                if (invalid || (!pending.displayed && pending.read->complete.load(std::memory_order_acquire))) {
                    const auto id = pending.request;
                    const auto now = capture(recipient->form_id);
                    if (!view || epoch != serial || !suggestions || suggestions->request != id || !recipient) return {};
                    auto& job = *suggestions;
                    job.displayed = !invalid && now && codec.saved_editable() && directOpening &&
                        job.recent == ChatPanel::get().recent(recipient->session.generation().value()) &&
                        exchangeTarget(job.receipt, *recipient, *now) && job.read->replies.size() == 2;
                    const auto reply = codec.suggestions(job.request,
                        job.displayed ? job.read->replies : std::vector<std::string>{});
                    if (!job.displayed) suggestions.reset();
                    if (!publish(epoch, reply) || !view || epoch != serial) return failure();
                }
            }
            if (!recent.empty() && !publish(epoch, recent)) return failure();
            if (!view || serial != epoch) return {};
        } catch (...) {
            return failure();
        }
    }
    if (focused && recipient && wheel_api) {
        const auto completed = wheel_api->take();
        for (const auto& done : completed) {
            if (done.opening != codec.opening().serial) continue;
            try {
                if (done.kind == WheelApiWorker::Kind::wheel_get || done.kind == WheelApiWorker::Kind::wheel_patch) {
                    json::Value wheel_val{nullptr};
                    bool ok = false;
                    if (done.status == 200 && !done.body.empty()) {
                        const auto parsed = json::parse(done.body, {32768, 8, 16384, 64, 16});
                        if (parsed.is_object()) {
                            if (const auto* nid = parsed.find("npc_id"); nid && std::holds_alternative<std::int64_t>(nid->storage())) {
                                wheel_npc_id = nid->as_int64();
                            } else if (nid && std::holds_alternative<std::uint64_t>(nid->storage())) {
                                wheel_npc_id = static_cast<std::int64_t>(nid->as_uint64());
                            }
                            if (const auto* w = parsed.find("wheel")) {
                                wheel_val = *w;
                                ok = true;
                            }
                        }
                    }
                    const auto reply = json::write(json::Value::Object{
                        {"version", std::uint64_t{1}}, {"type", "wheelSettings"},
                        {"page", page_id}, {"opening", std::to_string(codec.opening().serial)},
                        {"token", token}, {"generation", std::to_string(codec.opening().generation.value())},
                        {"request", done.request}, {"key", done.key}, {"ok", ok}, {"wheel", std::move(wheel_val)}
                    }, {32768, 8, 16384, 64, 16});
                    if (!publish(serial, reply)) return failure();
                } else {
                    bool ok = false;
                    bool on = false;
                    if (done.status == 200 && !done.body.empty()) {
                        const auto parsed = json::parse(done.body, {16384, 8, 8192, 64, 16});
                        if (parsed.is_object()) {
                            const auto* val = parsed.find("value");
                            if (!val) {
                                if (const auto* item = parsed.find("item"); item && item->is_object()) val = item->find("value");
                            }
                            if (!val) {
                                if (const auto* rec = parsed.find("record"); rec && rec->is_object()) val = rec->find("value");
                            }
                            if (val && val->is_bool()) { on = val->as_bool(); ok = true; }
                            else if (val && val->is_string()) {
                                const auto& s = val->as_string();
                                on = (s == "1" || s == "true" || s == "on" || s == "yes");
                                ok = true;
                            } else if (val && std::holds_alternative<std::int64_t>(val->storage())) {
                                on = val->as_int64() != 0;
                                ok = true;
                            } else if (val && std::holds_alternative<std::uint64_t>(val->storage())) {
                                on = val->as_uint64() != 0;
                                ok = true;
                            }
                        }
                    }
                    const auto reply = json::write(json::Value::Object{
                        {"version", std::uint64_t{1}}, {"type", "spectatorState"},
                        {"page", page_id}, {"opening", std::to_string(codec.opening().serial)},
                        {"token", token}, {"generation", std::to_string(codec.opening().generation.value())},
                        {"request", done.request}, {"ok", ok}, {"on", on}
                    }, {4096, 6, 1024, 16, 16});
                    if (!publish(serial, reply)) return failure();
                }
            } catch (...) {}
        }
    }
    if (focused && recipient) {
        if (auto answer = hud::take()) {
            try {
                const auto epoch = serial;
                const auto now = capture(recipient->form_id);
                if (!view || serial != epoch) return {};
                if (!now || !foreground() || !views.HasFocus(view)) return failure();
                const auto reply = codec.hud_reply(*now, answer->opening, answer->request, answer->status, answer->pair);
                if (reply.empty() || !publish(epoch, reply)) return failure();
                return {};
            } catch (...) { return failure(); }
        }
    }
    if (life.receipt && focused && recipient && owner) {
        try {
            const auto epoch = serial;
            std::string reply;
            const auto session = recipient->session;
            // Recapture only for a completed roster. History and idle pumps need no scene scan.
            const auto resolve = [&](const BglPage& page, const auto& context) -> std::uint64_t {
                const auto now = capture(recipient->form_id);
                if (!view || serial != epoch || !recipient || frozen.empty() || !now ||
                    !foreground() || !views.HasFocus(view)) return 0;
                return client::MenuLife::wheelSlot(page, context, *now, frozen.front(), *recipient);
            };
            if (!life.poll(*owner, session, codec, reply, resolve)) return failure();
            if (!reply.empty() && !publish(epoch, reply)) return failure();
            if (!view || serial != epoch) return {};
            reply.clear();
            if (!life.pollWrite(*owner, session, codec, reply)) return failure();
            if (!reply.empty() && !publish(epoch, reply)) return failure();
            if (!view || serial != epoch) return {};
            reply.clear();
            if (!life.pollMap(*owner, session, codec, reply)) return failure();
            if (!reply.empty() && !publish(epoch, reply)) return failure();
            if (!view || serial != epoch) return {};
        } catch (...) { return failure(); }
    }
    if (creator.active() && focused && recipient && owner) {
        try {
            const auto epoch = serial;
            std::vector<std::string> replies;
            creator.poll(codec, replies);
            for (const auto& reply : replies) {
                if (!publish(epoch, reply)) return failure();
                if (!view || serial != epoch) return {};
            }
        } catch (...) { return failure(); }
    }
    if (focused && recipient && owner && owner->narrator_menu_ready()) {
        try {
            const auto epoch = serial;
            // The narrator state is copied a few times a second, not every frame.
            static Clock::time_point nextNarrator{};
            std::string reply;
            if (const auto now = Clock::now(); now >= nextNarrator) {
                nextNarrator = now + std::chrono::milliseconds{200};
                reply = codec.narrator_state(narrator_view(*owner));
            }
            if (!reply.empty() && !publish(epoch, reply)) return failure();
            if (!view || serial != epoch) return {};
            reply.clear();
            if (!narratorMenu.pollLibrary(*owner, recipient->session, codec, reply)) return failure();
            if (!reply.empty() && !publish(epoch, reply)) return failure();
            if (!view || serial != epoch) return {};
        } catch (...) { return failure(); }
    }
    if (diary.active() && focused && recipient && owner) {
        try {
            const auto epoch = serial;
            std::string reply;
            if (!diary.poll(*owner, codec, reply)) return failure();
            if (!reply.empty() && !publish(epoch, reply)) return failure();
            if (!view || serial != epoch) return {};
            if (diaryAudio) {
                if (const auto update = diaryAudio->poll_status();
                    update && update->opening == codec.opening().serial &&
                    update->generation == codec.opening().generation.value()) {
                    const auto audio_reply = codec.diary_audio_state(update->request, update->entry_id,
                                                                     update->state, update->message);
                    if (!audio_reply.empty() && !publish(epoch, audio_reply)) return failure();
                    if (!view || serial != epoch) return {};
                }
            }
        } catch (...) { return failure(); }
    }
    if (saved && focused && recipient && owner) {
        try {
            const auto epoch = serial;
            const auto target = *recipient;
            auto scene = capture(target.form_id);
            if (!view || serial != epoch) return {};
            if (!scene || !foreground() || !views.HasFocus(view)) return failure();
            const auto reply = saved_step(*owner, target, *scene);
            if (!reply.empty() && !publish(epoch, reply)) return failure();
            if (!view || serial != epoch) return {};
        } catch (...) { return failure(); }
    }
    // A line delete answers once: its outcome; unavailable when the worker never posted the delete in time; unconfirmed
    // when a posted delete has no answer 30 seconds later.
    if (line_deletion && focused && recipient) {
        try {
            const auto epoch = serial;
            const auto& pending = *line_deletion;
            const bool done = pending.job && pending.job->done.load(std::memory_order_acquire);
            const bool started = pending.job && pending.job->started.load(std::memory_order_acquire);
            const auto now = Clock::now();
            if (pending.opening != codec.opening().serial) line_deletion.reset();
            else if (done || (!started && now >= pending.expires) || now >= pending.expires + std::chrono::seconds{30}) {
                const auto reply = done ? codec.line_deleted(pending.request, pending.job->outcome.c_str(), pending.job->reason)
                                        : codec.line_deleted(pending.request, started ? "unconfirmed" : "unavailable");
                line_deletion.reset();
                if (!reply.empty() && !publish(epoch, reply)) return failure();
                if (!view || serial != epoch) return {};
            }
        } catch (...) { return failure(); }
    }
    // Poll even on idle frames. Capture can retire this session and destroy the view.
    if (focused && recipient && panels.due()) {
        try {
            const auto epoch = serial;
            const auto target = *recipient;
            auto now = capture(target.form_id);
            if (!view || serial != epoch) return {};
            if (!now || target.session.is_cancelled() || !now->world() || now->world()->scene != scene_id ||
                now->generation() != generation || now->player().playthrough_id() != target.playthrough_id ||
                (!untargeted() && !recipientIsObject && !std::ranges::any_of(now->actors(), [&](const auto& actor) {
                    return !actor.disabled() && target.matches(actor);
                }))) return failure();
            const auto reply = panels.poll(codec, *now, owner->menu_receipt(target.session));
            if (reply.empty() || !publish(epoch, reply)) return failure();
            return {};
        } catch (...) {
            return failure();
        }
    }
    // Bound scene capture and admission to one event per game pump.
    Event event;
    bool failed, idle;
    {
        std::scoped_lock lock{gate};
        failed = overflow;
        idle = events.empty();
        if (!failed && !idle) {
            event = std::move(events.front());
            events.pop_front();
        }
    }
    if (failed) return failure();
    try {
        if (focused && recipient && published_scale != requested_scale) {
            const auto epoch = serial;
            const auto percent = requested_scale;
            if (publish(epoch, codec.menu_scale(percent)) && view && serial == epoch) published_scale = percent;
            if (!view || serial != epoch) return {};
        }
        if (focused && recipient && codec.voice_ticket()) {
            const auto epoch = serial;
            const auto update = codec.voice_progress(ui::detail::voice_import.ticket(),
                                                     owner->voice_progress(recipient->session));
            if (!update.empty() && !publish(epoch, update)) return failure();
            if (!view || serial != epoch) return {};
            for (const auto& card : {codec.initialize_progress(owner->initialize_readback()),
                                     codec.location_progress(owner->location_readback()),
                                     codec.quest_stop_state(owner->quest_stop_readback()),
                                     codec.place_state(owner->place_readback())}) {
                if (!card.empty() && !publish(epoch, card)) return failure();
                if (!view || serial != epoch) return {};
            }
        }
        if (focused && recipient && !codec.in_chat()) {
            const auto epoch = serial;
            const auto progress = features::bgl::BglMapTileService::instance().progress();
            const auto tile_card = codec.map_tiles_state({progress.running, progress.done, progress.total,
                                                          progress.ready, progress.uploaded, progress.message});
            if (!tile_card.empty() && !publish(epoch, tile_card)) return failure();
            if (!view || serial != epoch) return {};
        }
        // Drain Cancel, close and document replacement before consuming either response.
        if (idle && exchange && owner && focused && recipient) {
            const auto epoch = serial;
            const auto target = *recipient;
            const auto result = exchange->read ? exchange->read->result.load() : 0;
            if (exchange->save != commonlib::FlatInteractInspection::exchangeEpoch.load() ||
                exchange->opening != codec.opening().serial || exchange->child.is_cancelled() ||
                Clock::now() >= exchange->expires || result < 0 ||
                commonlib::FlatInteractInspection::exchangeLifetime(target.playthrough_id) != exchange->lifetime ||
                owner->menu_receipt(target.session) != exchange->receipt) {
                const bool was_offered = exchange->offered;
                exchange.reset();
                if (was_offered) {
                    if (!publish(epoch, codec.exchange_state(false))) return failure();
                    if (!untargeted() && !recipientIsObject && !codec.in_chat() && owner->connection_ready()) {
                        if (!publish(epoch, codec.interactState("available"))) return failure();
                    }
                }
                return {};
            }
            if (!exchange->confirming && compareOffer && compareOffer->result.load() != 0) {
                compareReady = compareOffer->result.load() > 0;
                compareOffer.reset();
                if (compareReady && !publish(epoch, codec.interactState("available"))) return failure();
                return {};
            }
            if (result > 0 && (!exchange->confirming || expected_echo.empty())) {
                const auto now = capture(target.form_id);
                if (!view || epoch != serial || !exchange) return {};
                if (!now || !foreground() || !views.HasFocus(view) || !exchangeTarget(exchange->receipt, target, *now) ||
                    Clock::now() >= exchange->expires || owner->menu_receipt(target.session) != exchange->receipt)
                    return failure();
                if (!exchange->confirming) {
                    exchange->read.reset();
                    exchange->expires = Clock::now() + std::chrono::seconds{30};
                    compareOffer = std::make_shared<Exchange::Read>();
                    if (!owner->read_exchange(exchange->receipt, exchange->child.token(), exchange->opening, 0, compareOffer, true))
                        compareOffer.reset();
                    exchange->offered = true;
                    if (!publish(epoch, codec.exchange_state(true))) return failure();
                    return {};
                }
                if (host_request || now->frame() <= exchange->frame || now->captured_at() <= exchange->captured)
                    return failure();
                {
                    std::scoped_lock lock{gate};
                    if (overflow || !events.empty()) return {};
                    receiving = false;
                }
                MenuRequest handoff{MenuRequest::Kind::exchange, target, exchange->receipt, exchange->lifetime,
                    now->frame(), exchange->opening, now->captured_at(), exchange->save};
                close();
                if (epoch == serial && !captures_input()) host_request = std::move(handoff);
                return {};
            }
        }
        // Portraits run only on idle pumps, after input and ordinary panel completions.
        if (idle) {
            if (!focused || !recipient || !portrait_receipt) return {};
            const auto target = *recipient;
            const auto polled = poll_portrait_context(*owner, target.session);
            if (!polled) return {}; // Transient state_mutex_ contention; retry next frame without retiring portraits.
            const auto& current = *polled;
            if (!portraits.due(current)) return {};
            const auto epoch = serial;
            auto now = capture(target.form_id);
            if (!view || serial != epoch) return {};
            if (target.session.is_cancelled()) return failure();
            if (!now) {
                portraits.close();
                portrait_receipt.reset();
                if (!publish(epoch, codec.clear_portraits())) return failure();
                return {};
            }
            const auto latest_opt = current == portrait_receipt ? poll_portrait_context(*owner, target.session)
                                                                : std::optional<client::SynthClient::ContextReceipt>{nullptr};
            if (!latest_opt) return {};
            const auto& latest = *latest_opt;
            if (latest != portrait_receipt) portrait_receipt.reset();
            const auto reply = portraits.poll(codec, *now, target.session, latest,
                [&](auto work) { return queue_portrait(*owner, std::move(work)); });
            if (!reply.empty() && !publish(epoch, reply)) return failure();
        } else if (event.dom) {
            if (event.dom != view) return {};
            if (listening) return failure();
            listening = true;
            interop.RegisterJSListener(view, "synthCommand", [](const char* text) { enqueue(0, text); });
            startup_nonce = std::to_string(++probe_id);
            const auto probe = R"({"version":1,"type":"probe","nonce":")" + startup_nonce + R"("})";
            interop.InteropCall(view, "synthReceive", probe.c_str());
        } else if (!handle(owner, event.command, capture, submit)) {
            return failure();
        }
    } catch (...) {
        return failure();
    }
    return {};
}

void pump_startup(core::RuntimeGeneration generation, const config::ServerConfig& server) {
    if (!startup_generation) return;
    if (startup_server != server) state_dirty = true;
    startup_server = server;
    (void)pump_view(nullptr, generation, false, nullptr, nullptr, &server, nullptr);
}

// Game thread. Start an NPC editor move once Settings has closed and the game is free, then report the script's answer.
// A load or a new game retires it.
static void pump_move(client::PluginSession& argOwner, core::RuntimeGeneration argGeneration, bool argBlocked) {
    if (!pending_move || view) return;
    auto& move = *pending_move;
    // A load or a new game retires the move silently; NpcTravel drops its job on reset.
    if (move.session.generation() != argGeneration) return pending_move.reset();
    const auto now = Clock::now();
    const auto finish = [&](std::string_view argText) {
        argOwner.notify("SYNTH: " + std::string{argText});
        pending_move.reset();
    };
    if (move.session.is_cancelled()) return pending_move.reset();
    using Outcome = NpcTravel::Outcome;
    const auto report = [&](Outcome argOutcome) {
        const auto action = move.request.action;
        switch (argOutcome) {
        case Outcome::DONE:
            return finish(action == NpcTravel::Action::VISIT ? "You travelled to this NPC." :
                action == NpcTravel::Action::TELEPORT ? "This NPC was brought to you." : "This NPC was moved back.");
        case Outcome::NO_RETURN: return finish("Not moved. Nothing to send back. This NPC was not brought here.");
        case Outcome::FULL: return finish("Not moved. Too many NPCs are away from home. Send some of them back first.");
        case Outcome::BLOCKED: break;
        }
        finish("Not moved. This NPC cannot be moved right now.");
    };
    if (move.ticket.empty()) {
        if (argBlocked) {
            if (now >= move.until) finish("Not moved. This NPC cannot be moved right now.");
            return;
        }
        const auto start = FlatNpcTravel::start(move.request);
        if (!start) return finish("Not moved. This NPC is not in the world right now.");
        if (start->outcome) return report(*start->outcome);
        move.ticket = start->ticket;
        move.until = now + std::chrono::seconds{10};
        return;
    }
    if (const auto result = NpcTravel::get().result(move.ticket)) return report(result->outcome);
    if (now >= move.until) finish("The move did not answer in time. It may still happen.");
}

std::optional<Fallback> pump(client::PluginSession& argOwner, core::RuntimeGeneration argGeneration, bool argBlocked, Capture argCapture, Submit argSubmit, Capture argIdleCapture, bool argMoveBlocked) {
    pump_move(argOwner, argGeneration, argMoveBlocked || argBlocked);
    // Release cancelled work after the view has gone, without publishing to another document.
    if (auto editor = argOwner.commonEditor().lock(); editor && !editor->opening->load())
        (void)editor->bridge.pump();
    return pump_view(&argOwner, argGeneration, argBlocked, argCapture, argSubmit, nullptr, argIdleCapture);
}

// Recent Context viewer: a second, never focused view that shows the
// load's recent lines in the chosen corner while the game has the keyboard. It reads the same ChatPanel buffer
// as the chat's Recent Context and the native caption, which hides while this view is on screen.
namespace recent {
namespace {
PrismaView overlay{};
bool shown{};
std::optional<ChatPanel::Recent> sent;
std::uint64_t sent_generation{};
unsigned sent_corner{4};
std::string sent_theme;

void hide() noexcept {
    synth::ui::prisma_recent_shown.store(false, std::memory_order_relaxed);
    if (shown && overlay && available() && views.IsValid(overlay)) views.Hide(overlay);
    shown = false;
}

// Oldest first, as the page appends them. Escaped text over the limit clears the rows rather than keep stale ones.
std::string lines_message(const ChatPanel::Recent& lines, unsigned corner, bool appear) {
    using Value = json::Value;
    Value::Array rows;
    for (auto it = lines.rbegin(); it != lines.rend(); ++it) {
        if (!*it) continue;
        rows.emplace_back(Value::Object{{"speaker", (*it)->speaker}, {"text", (*it)->text}, {"vanilla", (*it)->vanilla}});
    }
    const auto write = [&](Value::Array list) {
        try {
            return json::write(Value::Object{{"version", 1}, {"type", "recentSet"}, {"corner", std::uint64_t{corner}},
                                             {"appear", appear}, {"lines", std::move(list)}},
                               {131072, 8, 131072, 64, 16});
        } catch (const json::Error&) { return std::string{}; }
    };
    auto message = write(std::move(rows));
    return message.empty() ? write({}) : message;
}
}  // namespace

void pump(bool show, std::uint64_t generation, unsigned corner) noexcept {
    try {
        if (!show || !generation || corner > 3 || !available()) return hide();
        if (overlay && !views.IsValid(overlay)) {
            overlay = 0;
            shown = false;
        }
        if (!overlay) {
            overlay = create_owned_view("SYNTH/recent.html", nullptr, api::ViewRole::kWidget);
            sent.reset();
            sent_theme.clear();
            if (!overlay) return hide();
            views.Hide(overlay);
        }
        // A page that failed to load never counts as shown, so the native caption stays available.
        const auto health = views.GetViewHealth(overlay);
        if (health < api::ViewHealth::kDomReady || health >= api::ViewHealth::kLoadFailed) return hide();
        // The same Theme Colour as every other SYNTH page, applied by theme.js.
        if (auto hue = ui::theme::css(); hue != sent_theme) {
            interop.InteropCall(overlay, "synthTheme", hue.c_str());
            sent_theme = std::move(hue);
        }
        const auto lines = ChatPanel::get().recent(generation);
        const bool appear = !shown;
        if (appear || !sent || *sent != lines || sent_generation != generation || sent_corner != corner) {
            const auto message = lines_message(lines, corner, appear);
            if (message.empty()) return hide();
            interop.InteropCall(overlay, "synthRecentSet", message.c_str());
            sent = lines;
            sent_generation = generation;
            sent_corner = corner;
        }
        if (!shown) {
            // Show only. A focused view would take the mouse and keyboard from the game.
            views.Show(overlay);
            shown = true;
        }
        synth::ui::prisma_recent_shown.store(true, std::memory_order_relaxed);
    } catch (...) {
        hide();
    }
}

void close() noexcept {
    hide();
    const auto old = std::exchange(overlay, 0);
    sent.reset();
    if (old && module == GetModuleHandleW(L"PrismaUI_F4.dll") && views.IsValid(old)) views.Destroy(old);
}
}  // namespace recent

// Passive Info HUD (SYNTH/status_hud.html): a click-through, never-focused corner card showing the crosshair
// actor, its registration state, inline Speaking pill, and active LLM mode.
namespace info_hud {
namespace {
PrismaView overlay{};
bool shown{};
std::uint64_t opening{0};
std::string last_facts;
std::string sent_theme;

std::string limit_utf8(std::string_view text, std::size_t limit) {
    if (text.size() <= limit) return std::string{text};
    std::size_t end = limit;
    while (end > 0 && (static_cast<unsigned char>(text[end]) & 0xC0U) == 0x80U) --end;
    return std::string{text.substr(0, end)};
}

std::string serialize_facts(const State& state) {
    using Value = json::Value;
    Value target{nullptr};
    if (state.target_name && !state.target_name->empty()) {
        std::string reg = state.target_registration;
        if (reg != "active" && reg != "inactive" && reg != "pending" && reg != "none") reg = "none";
        target = Value::Object{
            {"name", limit_utf8(*state.target_name, 128)},
            {"registration", std::move(reg)}
        };
    }
    Value mode{nullptr};
    if (state.mode && !state.mode->empty()) {
        mode = Value{limit_utf8(*state.mode, 64)};
    }
    Value profile{nullptr};
    if (state.profile && !state.profile->empty()) {
        profile = Value{limit_utf8(*state.profile, 64)};
    }
    Value waiting_for{nullptr};
    if (state.waiting_for && !state.waiting_for->empty()) {
        waiting_for = Value{limit_utf8(*state.waiting_for, 80)};
    }
    try {
        return json::write(Value::Object{
            {"speaking", state.speaking},
            {"target", std::move(target)},
            {"mode", std::move(mode)},
            {"profile", std::move(profile)},
            {"waitingFor", std::move(waiting_for)},
            {"corner", std::uint64_t{state.corner <= 3 ? state.corner : 1u}},
            {"stacked", state.stacked}
        }, {2048, 6, 512, 16, 16});
    } catch (const json::Error&) {
        return {};
    }
}

void push_state(std::string_view status, std::string_view facts_json) noexcept {
    if (!overlay || !available() || !views.IsValid(overlay)) return;
    const auto health = views.GetViewHealth(overlay);
    if (health < api::ViewHealth::kDomReady || health >= api::ViewHealth::kLoadFailed) return;
    try {
        std::string payload = "{\"opening\":\"" + std::to_string(opening) + "\",\"status\":\"";
        payload.append(status);
        payload.append("\",\"facts\":");
        payload.append(facts_json.empty() ? "null" : facts_json);
        payload.push_back('}');
        interop.InteropCall(overlay, "synthStatusHudSetState", payload.c_str());
    } catch (...) {}
}
}  // namespace

void hide() noexcept {
    synth::ui::prisma_info_hud_shown.store(false, std::memory_order_relaxed);
    if (shown) {
        push_state("hidden", {});
        ++opening;
        if (overlay && available() && views.IsValid(overlay)) views.Hide(overlay);
        shown = false;
        last_facts.clear();
    }
}

void pump(bool show, std::uint64_t generation, const State& state) noexcept {
    try {
        const bool prisma_ready = available();
        synth::ui::prisma_info_hud_owned.store(prisma_ready, std::memory_order_relaxed);
        if (!prisma_ready) return hide();
        if (overlay && !views.IsValid(overlay)) {
            overlay = 0;
            shown = false;
            last_facts.clear();
        }
        // Keep one live hidden widget view owned by SYNTH.dll during active play so SYNTH always appears in the ESC Prisma Dock.
        if (!overlay && generation) {
            overlay = create_owned_view("SYNTH/status_hud.html", nullptr, api::ViewRole::kWidget);
            last_facts.clear();
            sent_theme.clear();
            if (overlay) views.Hide(overlay);
        }
        if (!show || !generation || state.corner > 3 || !overlay) return hide();
        const auto health = views.GetViewHealth(overlay);
        if (health < api::ViewHealth::kDomReady || health >= api::ViewHealth::kLoadFailed) return hide();
        if (auto hue = ui::theme::css(); hue != sent_theme) {
            interop.InteropCall(overlay, "synthTheme", hue.c_str());
            sent_theme = std::move(hue);
        }
        const auto facts = serialize_facts(state);
        if (facts.empty()) return hide();
        if (!shown) {
            ++opening;
            last_facts.clear();
        }
        if (facts != last_facts) {
            push_state("shown", facts);
            last_facts = facts;
        }
        if (!shown) {
            views.Show(overlay);
            shown = true;
        }
        synth::ui::prisma_info_hud_shown.store(true, std::memory_order_relaxed);
    } catch (...) {
        hide();
    }
}

void close() noexcept {
    hide();
    const auto old = std::exchange(overlay, 0);
    last_facts.clear();
    sent_theme.clear();
    if (old && module == GetModuleHandleW(L"PrismaUI_F4.dll") && views.IsValid(old)) views.Destroy(old);
}
}  // namespace info_hud
}  // namespace synth::adapters::flat_menu
#endif
