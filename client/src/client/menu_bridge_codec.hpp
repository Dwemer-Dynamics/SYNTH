#pragma once

#include "core/menu_bridge.hpp"
#include "ui/hud_layout.hpp"
#include "voice/VoiceProgress.h"
#include "features/utilities/UtilitiesReadback.h"
#include "protocol/json.hpp"
#include "features/diary/DiaryPage.h"

#include <charconv>
#include <string_view>

namespace synth::client {

// Game-thread owner for one view. Transport supplies raw JSON strings, never script.
class MenuBridgeCodec final {
    using Bridge = core::MenuBridge;
    using Action = Bridge::Action;
    using Snapshot = core::RuntimeSnapshot;
    using Value = json::Value;
    using Object = Value::Object;
    using Array = Value::Array;
    using Id = std::uint64_t;

public:
    struct Permissions {
        bool chat{}, send{}, read_note{}, save_note{}, clear_note{};
        bool read_profile{}, assign{}, middle_term{}, random{}, roleplay{}, bgl{};
        bool activate{}, deactivate{}, portrait{}, continue_speaking{}, halt{}, controls{}, advanced{}, dashboard{}, settings{};
        bool player_diary{}, narrator_diary{}, npc_diary{};
        bool write_diary{}, update_npc{}, wait_here{}, follow_player{};
        Id voice_ticket{};
        bool background_life{}, initial_utilities{}, hud_corners{}, manual_group{}, suggestions{};
        bool character_creator{};
        // The main menu's Info HUD switch: the Status HUD hotkey's flag, offered when that card can be drawn.
        bool info_hud{};
        // The chat's PipVision dot for the current place: true stored, false missing, empty unknown.
        std::optional<bool> place_stored{};
        // Utilities cards beside the voice import; each needs voice_ticket, which opens Utilities.
        bool locations{}, initialize{}, quest_stop{}, custom_location{};
        // Background Life terrain tile builder card (keep-open Utilities & BGL Map bridge).
        bool map_tiles{};
        // The Item NPC tile and panel (flat object NPCs negotiated).
        bool item_npc{}, initial_item_npc{};
        // Open directly onto the Chat panel (for TalkToNPC in untargeted/Everyone modes and external API opens).
        bool initial_chat{};
        // The chat Scene drawer's Narrator tab: the private narrator, talking to an unselected roster narrator, and
        // talking to the whole chorus.
        bool narrator{}, narrator_address{}, narrator_chorus{};
    };
    // What the chat's Speech, Mode and Model pickers offer, published by the host from the acknowledged control state.
    struct Option {
        std::string value, label, group;
        bool operator==(const Option&) const = default;
    };
    struct Controls {
        std::string mode, model, status;
        std::vector<Option> modes, models;
        bool pending{};
        std::optional<bool> vanilla_dialogue{};
        std::optional<std::string> mood{};
        std::string custom_mood{};
        // Audience ("normal" or "everyone"), controlled from the Chat Advanced drawer.
        std::string audience{"normal"};
        // The chat's Hypnosis mode and Undo Hypnosis button; absent where in-game Hypnosis does not exist (VR).
        struct Hypnosis {
            bool offered{}, undo{}, busy{};
            std::string reason, undo_name;
            bool operator==(const Hypnosis&) const = default;
        };
        std::optional<Hypnosis> hypnosis{};
        bool operator==(const Controls&) const = default;
    };
    // Picker choices use offered values. The capture switch maps a strict boolean to on/off.
    struct ControlChange { std::string setting, value; };
    struct Row {
        std::uint32_t form{};
        std::string name, role;
        bool profile{true};
        // Game units from the player when the menu opened; the chat shows it in metres as CHIM 4 does.
        std::uint32_t distance{};
    };
    // A host action closes the menu; the host runs it for the menu recipient once the game has input again.
    enum class HostAction { none, activate, deactivate, portrait, continue_speaking, halt, vision_store, vision_describe, wait_here, release_wait, write_diary, update_npc, follow_player, server_home, plugins, server_narrators, server_narrator_diary, server_player, server_life, server_life_history };
    struct SavedAction {
        std::string action;
        Id request{}, previous{}, count{};
    };
    // One shown caption's delete (CHIM 4's per-line delete): its speaker and text, and how many newer shown captions
    // have the same speaker and text, so the host picks this one of several in the saved history.
    struct LineDelete {
        Id request{}, occurrence{};
        std::string speaker, text;
    };
    // A Diaries book read: role diarists (the list), player, narrator or npc (diarist names a listed row).
    struct DiaryAction {
        Id request{};
        std::string role;
        Id diarist{}, offset{};
    };
    // A Diaries audio playback press: Play one entry id, or Stop active diary playback (#712).
    struct DiaryAudioAction {
        Id request{};
        Id entry{};
        bool stop{};
    };
    // The Diaries view contract; the page sends and checks the same number.
    static constexpr Id diary_contract = 2;
    struct BglAction { Id request{}, slot{}; std::string direction, roster; };
    // One Create Character request: the operation and its payload as the JSON text the page sent (the server checks it).
    struct CreatorAction { Id request{}; std::string operation, payload; };
    // A roster row action: run or remove a displayed slot of the bound roster, or enrol the menu's NPC.
    struct BglWriteAction { Id request{}, slot{}; std::string act, roster; };
    // The Map tab's read of the maps, places and NPC points.
    struct BglMapAction { Id request{}; };
    struct VoiceRequest { Id ticket; bool cancel; };
    enum class UtilityAction { none, locations_start, locations_stop, initialize_start, initialize_stop, quests_stop, map_tiles_start, map_tiles_stop };
    // Live progress pushed to Utilities & BGL Map for the terrain tile builder.
    struct MapTilesState final {
        bool running{};
        Id done{}, total{}, ready{}, uploaded{};
        std::string message;
        bool operator==(const MapTilesState&) const = default;
    };
    // One CHIM 4-style contextual quick action offered inside Interact ("choose").
    struct InteractQuickAction final {
        std::string id, label, description;
        bool operator==(const InteractQuickAction&) const = default;
    };
    // One quick action selection returned by the page (`{"action":"interactAction","id":"<action_id>"}`).
    struct InteractAction final {
        Id request{};
        std::string id;
        bool operator==(const InteractAction&) const = default;
    };
    // A Custom Location card press, as the page sent it; the host checks the values (features/utilities/CustomLocation.h).
    // types is the comma-joined list of the ticked types; radius 0 keeps the size on update.
    struct PlaceAction { std::string action, name, description, types; Id place{}, radius{}; };
    // The Item NPC panel's Create NPC: item is the position in the list sent at opening; the host checks the texts.
    struct ItemNpcAction { Id request{}, item{}; std::string name, bio, voice; bool is_private{}; };
    // A Narrator tab press: talk, chorus, npcs, select, retire, comment, library (read) or save. narrator is a definition id, or
    // empty for the selected narrator (talk), the first narrator (library) or a new one (save).
    struct NarratorAction {
        Id request{};
        std::string act, narrator, name, personality, background, style, voice;
        Id profile{};
    };
    // What the Narrator tab draws, from the private narrator's acknowledged state. Published only when it changes.
    struct NarratorView {
        struct Entry {
            std::string id, name;
            Id revision{}, latest{};  // latest: the library's newest revision, 0 when the library retired it
            bool operator==(const Entry&) const = default;
        };
        struct DynamicProfile {
            std::string personality, style, goals;
            bool operator==(const DynamicProfile&) const = default;
        };
        bool available{}, loaded{}, talking{}, busy{}, chorus{}, object{}, retire{};
        std::string selected, addressed;
        std::vector<Entry> roster;
        std::vector<std::pair<std::string, std::string>> history;  // speaker, text; oldest first
        std::optional<DynamicProfile> dynamic_profile;
        bool operator==(const NarratorView&) const = default;
    };
    struct HudAction {
        Id request{};
        std::optional<ui::HudPanel> panel;
        config::HudCorners expected{};
        char digit{};
    };
    struct Event {
        std::optional<Bridge::Ticket> dispatch;
        std::vector<std::string> receive;
        bool closed{};
        HostAction host{};
        std::optional<ControlChange> control;
        std::optional<SavedAction> saved{};
        std::optional<LineDelete> line_delete{};
        std::optional<DiaryAction> diary{};
        std::optional<DiaryAudioAction> diary_audio{};
        bool settings{}, settings_npc{};
        std::optional<VoiceRequest> voice{};
        UtilityAction utility{};
        std::optional<PlaceAction> place{};
        std::optional<ItemNpcAction> item_npc{};
        std::optional<BglAction> life{};
        std::optional<BglWriteAction> life_write{};
        std::optional<BglMapAction> life_map{};
        std::optional<HudAction> hud{};
        std::optional<CreatorAction> creator{};
        std::optional<NarratorAction> narrator{};
        Id group_request{};
        std::optional<std::uint32_t> choose_listener{}; // Zero releases the persistent Talk target.
        std::optional<std::uint32_t> toggle_member{}; // Zero ends the group.
        std::optional<std::uint32_t> listener{}; // Zero is Auto, otherwise a frozen row.
        Id exchange_confirm{};
        Id info_hud{};
        Id suggest{}, pair{};
        bool dismiss_suggestions{};
        bool exchange_cancel{}, interact{};
        std::optional<InteractAction> interact_action{};
    };
    struct Slot { Id id{}; std::string label; };
    struct Connector { std::string role, label; };
    struct Profile {
        std::string revision;
        Slot profile;
        std::vector<Slot> slots;
        bool middle_term{}, random{}, locked{};
        std::vector<Connector> connectors;
        // Present for a server that sends the roleplay text; null text means too long to edit in game.
        std::optional<std::optional<Bridge::Roleplay>> roleplay;
        // Present while Background Life is on for a server that sends it: whether this NPC is on the roster.
        std::optional<bool> bgl;
    };
    enum class Decision { refused, accepted, not_received };

    // Only call for the current DOM listener after a host-initiated probe.
    bool ready(std::string_view raw, std::string_view challenge) {
        auto data = parse(raw);
        if (!page_.empty() || !data || data->as_object().size() != 4 ||
            challenge.empty() || field(*data, "nonce") != challenge ||
            field(*data, "action") != "ready") return false;
        auto page = field(*data, "page");
        std::string_view rest = page;
        for (int i = 0; i < 4; ++i) {
            std::uint32_t word{};
            const auto end = rest.data() + rest.size();
            const auto [next, error] = std::from_chars(rest.data(), end, word);
            if (error != std::errc{} || (next - rest.data() > 1 && rest.front() == '0')) return false;
            if (i == 3) {
                if (next != end) return false;
            } else {
                if (next == end || *next != '-') return false;
                rest.remove_prefix(next - rest.data() + 1);
            }
        }
        page_ = std::move(page);
        return true;
    }

    // The title page never opens a MenuBridge actor session.
    // mismatch: the server answers but its event protocol range excludes this mod's (CHIM 4's Incompatible state).
    enum class Connection { checking, reachable, unreachable, unavailable, mismatch };
    enum class StartupAction { ignore, check, close, save_address };
    struct StartupCommand { StartupAction action{}; std::string address; };
    // What the startup page shows besides the health state. The notice answers the last address save; advice names
    // which side to update when the state is mismatch.
    struct StartupInfo { std::string build, address, server_version, notice, advice; };

    // Version 2 adds the mod build, server version, server address and save notice. Version 3 adds the mismatch state
    // and its advice.
    std::string startup_state(std::string_view token, Connection state, std::uint32_t scale, const StartupInfo& info = {}) const {
        if (page_.empty() || opening_.serial || token.empty()) return {};
        const char* status = state == Connection::reachable ? "reachable" :
            state == Connection::unreachable ? "unreachable" :
            state == Connection::checking ? "checking" :
            state == Connection::mismatch ? "mismatch" : "unavailable";
        try {
            return json::write(Object{{"version", 3}, {"type", "startup"}, {"page", page_},
                {"token", std::string{token}}, {"status", status}, {"scale", static_cast<Id>(scale)},
                {"build", info.build}, {"serverVersion", info.server_version}, {"address", info.address},
                {"notice", info.notice}, {"advice", info.advice}}, {16384, 2, 4096, 1, 16});
        } catch (const json::Error&) { return {}; }
    }

    StartupCommand startup_command(std::string_view raw, std::string_view token) {
        auto data = parse(raw);
        if (page_.empty() || opening_.serial || token.empty() || !data ||
            field(*data, "page") != page_ || field(*data, "token") != token ||
            number(*data, "request") <= last_) return {};
        const auto action = field(*data, "action");
        const auto count = data->as_object().size();
        StartupCommand result;
        if ((action == "close" || action == "check") && count == 5) {
            result.action = action == "close" ? StartupAction::close : StartupAction::check;
        } else if (action == "saveAddress" && count == 6) {
            const auto* address = data->find("address");
            if (!address || !address->is_string() || address->as_string().size() > 2048) return {};
            result = {StartupAction::save_address, address->as_string()};
        } else {
            return {};
        }
        last_ = number(*data, "request");
        return result;
    }

    // Each row must already be eligible and managed. Row one is the wheel target. No rows opens CHIM 4's full menu with
    // no NPC: npc is null and the page hides what needs one.
    [[nodiscard]] std::string open(const Snapshot& now, core::CancellationToken session, std::string token,
                                   std::span<const Row> rows, Permissions allowed, bool server,
                                   std::string location = {}, bool follower = false,
                                   bool active = true, bool dead = false, std::string mod_version = {},
                                   std::string race = {}, bool info_hud_visible = false) {
        if (page_.empty() || opening_.serial || !text(token, 4096) || rows.size() > 16)
            return {};
        std::vector<std::uint32_t> forms;
        Array targets;
        for (const auto& row : rows) {
            if (!text(row.name, 4096)) return {};
            forms.push_back(row.form);
            targets.emplace_back(Object{{"rid", static_cast<int>(forms.size())}, {"name", row.name}, {"role", row.role}, {"profile", row.profile},
                                        {"distance", Id{row.distance}}});
        }
        auto wheel = bridge_.open(now, session, forms);
        if (!wheel) return {};
        opening_ = *wheel;
        token_ = std::move(token);
        allowed_ = allowed;
        if (now.variant() != core::RuntimeVariant::flat) allowed_.hud_corners = false;
        name_ = rows.empty() ? std::string{} : rows.front().name;
        group_ = std::move(targets);
        // The footer shows this as "Mod {version}".
        Object state{{"server", server}, {"modVersion", std::move(mod_version)}, {"capabilities", capabilities()},
            {"infoHudVisible", allowed_.info_hud && info_hud_visible},
            {"npc", rows.empty() ? Value{nullptr} : Value{Object{{"name", name_}, {"race", std::move(race)}, {"location", location},
                {"managed", true}, {"active", active}, {"dead", dead}, {"follower", follower}}}}};
        if (allowed_.item_npc) {
            Array items;
            for (const auto& item : item_npc_items_) items.emplace_back(item);
            state.emplace_back("itemNpc", Object{{"items", std::move(items)}});
        }
        menu_state_template_ = state;
        auto result = message("masterMenuSetState", std::move(state));
        if (result.empty()) close();
        return result;
    }

    // Revoke before replacing the DOM. MenuBridge keeps outstanding writes until settlement.
    std::string close(bool destroy = false) {
        auto result = opening_.serial ? message("close", {}) : std::string{};
        bridge_.close();
        opening_ = {};
        hud_displayed_.reset();
        hud_request_ = 0;
        voice_sent_.reset();
        location_sent_.reset();
        initialize_sent_.reset();
        quest_stop_sent_.reset();
        place_sent_.reset();
        map_tiles_sent_.reset();
        item_npc_items_.clear();
        offered_interact_actions_.clear();
        narrator_sent_.reset();
        menu_state_template_.clear();
        token_.clear();
        chat_parent_.clear();
        name_.clear();
        group_.clear();
        displayed_.reset();
        chat_ = editable_ = note_ready_ = controls_ready_ = false;
        controls_ = {};
        control_request_ = send_ = note_ = profile_ = 0;
        decision_.clear();
        if (destroy) {
            page_.clear();
            last_ = 0;
        }
        return result;
    }

    [[nodiscard]] Event command(const Snapshot& now, std::string_view raw) {
        auto data = parse(raw);
        // Only a Create Character command, or a Narrator tab save in chat, may use the wider limits.
        if (!data) {
            data = parse(raw, Wide::creator);
            if (data && field(*data, "action") != "creator") data.reset();
        }
        if (!data && allowed_.narrator && chat_) {
            data = parse(raw, Wide::narrator_save);
            if (data && field(*data, "action") != "narratorSave") return {};
        }
        if (!data || !opening_.serial || field(*data, "page") != page_ || field(*data, "token") != token_ ||
            field(*data, "generation") != std::to_string(opening_.generation.value())) return {};
        const auto action = field(*data, "action");
        const auto count = data->as_object().size();
        const auto request = number(*data, "request");
        if (!request) return {};
        const auto opening = field(*data, "opening");
        const bool current = opening == std::to_string(opening_.serial);
        // Escape can overtake chat or follow it before the page receives the child opening.
        // Only this exact transition may close across openings, until the first child command.
        if (action == "close" && count == 8) {
            const auto chat_request = number(*data, "chatRequest");
            if (!chat_request || request != chat_request + 1) return {};
            if (!chat_ && current && chat_request > last_) return revoke();
            if (chat_ && !chat_parent_.empty() && opening == chat_parent_ && chat_request == last_)
                return revoke();
            return {};
        }
        if (!current) return {};
        if (action == "query") {
            if (!chat_ || count != 7 || request < send_ || !allowed_.send) return {};
            if (!(group_.empty() ? bridge_.refresh(now, opening_) : bridge_.refresh(now, opening_, 1))) return revoke();
            if (request > send_) {
                if (send_ && decision_.empty()) return {};
                // Seal the missing send before replying, even if a later panel read overtook it.
                if (request > last_) last_ = request;
                chat_parent_.clear();
                send_ = request;
                decision_ = send_result(request, "not_received");
            }
            return {{}, {decision_.empty() ? send_result(request, "pending") : decision_}};
        }
        if (request <= last_) return {};
        last_ = request;
        chat_parent_.clear();
        if (action == "close" && count == 7) return revoke();
        if (!chat_) {
            if (action == "interact" && count == 7 && bridge_.wheel(now, opening_)) {
                Event event;
                event.interact = true;
                return event;
            }
            if (action == "interactAction" && count == 8) {
                const auto id = field(*data, "id");
                if (!valid_interact_action(id) || !std::ranges::contains(offered_interact_actions_, id)) return {};
                if (!bridge_.wheel_target(now, opening_)) return revoke();
                Event event;
                event.interact_action = InteractAction{request, id};
                return event;
            }
            if (allowed_.map_tiles && count == 7 && (action == "mapTilesStart" || action == "mapTilesStop")) {
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event event;
                event.utility = action == "mapTilesStart" ? UtilityAction::map_tiles_start : UtilityAction::map_tiles_stop;
                return event;
            }
            if (allowed_.info_hud && action == "infoHud" && count == 7) {
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event event;
                event.info_hud = request;
                return event;
            }
            if (action == "exchangeConfirm" || action == "exchangeCancel") {
                if (count != 7 || !bridge_.wheel(now, opening_)) return revoke();
                Event event;
                if (action == "exchangeConfirm") event.exchange_confirm = request;
                else event.exchange_cancel = true;
                return event;
            }
            if (allowed_.hud_corners && (action == "hudCorners" || action == "contextCorner" || action == "infoHudCorner" ||
                                         action == "recentContext")) {
                HudAction edit{request, {}};
                if (action == "hudCorners") {
                    if (count != 7) return {};
                } else {
                    // Zero is a valid corner. Never coerce a missing or malformed field to zero.
                    const auto matches = [&](const char* key, unsigned expected) {
                        const auto* value = data->find(key);
                        const auto* id = value ? std::get_if<Id>(&value->storage()) : nullptr;
                        return id && *id == expected;
                    };
                    const auto* shown = data->find("recentContext");
                    const auto* flag = shown ? std::get_if<bool>(&shown->storage()) : nullptr;
                    const bool recent = action == "recentContext";
                    const auto digit = field(*data, "value");
                    if (count != 11 || hud_request_ || !hud_displayed_ ||
                        !matches("contextCorner", hud_displayed_->context) || !matches("infoHudCorner", hud_displayed_->status) ||
                        !flag || *flag != hud_displayed_->recent ||
                        digit.size() != 1 || digit[0] < '0' || digit[0] > (recent ? '1' : '3')) return {};
                    edit.panel = recent ? ui::HudPanel::recent :
                        action == "contextCorner" ? ui::HudPanel::context : ui::HudPanel::status;
                    edit.expected = *hud_displayed_;
                    edit.digit = digit[0];
                }
                if (!bridge_.wheel(now, opening_)) return revoke();
                hud_request_ = request;
                hud_displayed_.reset();
                Event event;
                event.hud = edit;
                return event;
            }
            if (allowed_.voice_ticket && count == 7 && (action == "voiceImport" || action == "voiceCancel")) {
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event event;
                event.voice = VoiceRequest{allowed_.voice_ticket, action == "voiceCancel"};
                return event;
            }
            if (action == "creatorBack" && count == 7 && allowed_.character_creator) {
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event event;
                event.creator = CreatorAction{request, "back", {}};
                return event;
            }
            if (action == "creator" && count == 9 && allowed_.character_creator) {
                static constexpr std::string_view operations[] = {"list", "state", "catalog", "generate", "generate_status",
                                                                  "create", "save", "spawn"};
                const auto operation = field(*data, "operation");
                const auto* payload = data->find("payload");
                if (!payload || !payload->is_string() || payload->as_string().size() > 30000 ||
                    std::ranges::find(operations, std::string_view{operation}) == std::end(operations)) return {};
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event event;
                event.creator = CreatorAction{request, operation, payload->as_string()};
                return event;
            }
            // Utilities cards keep the window open so live progress updates in place until the player closes it.
            if (allowed_.voice_ticket && count == 7) {
                auto utility = UtilityAction::none;
                if (allowed_.locations && action == "locationsExport") utility = UtilityAction::locations_start;
                else if (allowed_.locations && action == "locationsStop") utility = UtilityAction::locations_stop;
                else if (allowed_.initialize && action == "initializeStart") utility = UtilityAction::initialize_start;
                else if (allowed_.initialize && action == "initializeStop") utility = UtilityAction::initialize_stop;
                else if (allowed_.quest_stop && action == "questsStopAll") utility = UtilityAction::quests_stop;
                if (utility != UtilityAction::none) {
                    if (!bridge_.wheel(now, opening_)) return revoke();
                    Event event;
                    event.utility = utility;
                    return event;
                }
            }
            // The Custom Location card keeps the menu open: the host queues the request and its answer comes back as placeState.
            if (allowed_.voice_ticket && allowed_.custom_location &&
                (action == "placeLook" || action == "placeCreate" || action == "placeUpdate" || action == "placeRemove")) {
                const auto text = [&](const char* key) { const auto* value = data->find(key); return value && value->is_string(); };
                PlaceAction place{action, field(*data, "name"), field(*data, "description"), field(*data, "types"),
                                  number(*data, "placeId"), number(*data, "radius")};
                const bool writes = action == "placeCreate" || action == "placeUpdate";
                const bool keyed = action == "placeUpdate" || action == "placeRemove";
                if (count != 7 + (writes ? 4U : 0U) + (keyed ? 1U : 0U) || (keyed && !place.place) ||
                    (writes && (!text("name") || !text("description") || !text("types") || !data->find("radius")))) return {};
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event event;
                event.place = std::move(place);
                return event;
            }
            // Item NPC keeps the menu open: the host closes it once the NPC is queued, or answers with itemNpcState.
            if (action == "itemNpcCreate" && count == 12 && allowed_.item_npc) {
                const auto* item = data->find("item");
                const auto* is_private = data->find("private");
                const auto text = [&](const char* key) { const auto* value = data->find(key); return value && value->is_string(); };
                if (!item || !std::get_if<Id>(&item->storage()) || !is_private || !is_private->is_bool() ||
                    !text("name") || !text("bio") || !text("voice")) return {};
                ItemNpcAction create{request, std::get<Id>(item->storage()), field(*data, "name"), field(*data, "bio"),
                                     field(*data, "voice"), is_private->as_bool()};
                if (create.item >= item_npc_items_.size()) return {};
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event event;
                event.item_npc = std::move(create);
                return event;
            }
            if (action == "settings" && (count == 7 || count == 8) && allowed_.settings) {
                // The wheel Profile slot asks Settings to open its NPC in the editor.
                const auto npc = data->find("npc");
                if (count == 8 && (!npc || !npc->is_bool() || !npc->as_bool())) return {};
                if (!bridge_.wheel(now, opening_)) return revoke();
                auto event = revoke();
                event.settings = true;
                event.settings_npc = count == 8;
                return event;
            }
            if (allowed_.background_life && action == "bglRead") {
                const auto direction = field(*data, "direction");
                const auto slot = number(*data, "slot");
                if (direction == "back" || direction == "roster") {
                    if (count != 8) return {};
                } else if (!slot || slot > 200 ||
                           (direction != "latest" && direction != "older" && direction != "newer")) return {};
                const auto roster = field(*data, "roster");
                if (slot && count == 9) {
                    // Settle an older view's unbound selection without reading a replacement actor.
                    return {{}, {life_page({request, slot, direction, {}}, false, {}, 0, false)}};
                }
                if (slot && (count != 10 || roster.empty())) return {};
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event result;
                result.life = BglAction{request, slot, direction, roster};
                return result;
            }
            if (allowed_.background_life && action == "bglMap") {
                if (count != 7) return {};
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event result;
                result.life_map = BglMapAction{request};
                return result;
            }
            if (allowed_.background_life && action == "bglWrite") {
                const auto act = field(*data, "act");
                const auto slot = number(*data, "slot");
                const auto roster = field(*data, "roster");
                if (act == "enrol") {
                    if (count != 8) return {};
                } else if ((act != "run" && act != "remove") || count != 10 || !slot || slot > 200 || roster.empty()) return {};
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event result;
                result.life_write = BglWriteAction{request, act == "enrol" ? 0 : slot, act, act == "enrol" ? "" : roster};
                return result;
            }
            if (action == "diaryPlay" || action == "diaryStop") {
                if (!allowed_.player_diary && !allowed_.narrator_diary && !allowed_.npc_diary) return {};
                const bool stop = action == "diaryStop";
                const auto entry = stop ? Id{0} : number(*data, "entry");
                if (stop ? count != 7 : count != 8 || !entry) return {};
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event result;
                result.diary_audio = DiaryAudioAction{request, entry, stop};
                return result;
            }
            if (action == "diaryRead" || action == "diaryBack") {
                if (!allowed_.player_diary && !allowed_.narrator_diary && !allowed_.npc_diary) return {};
                const auto role = field(*data, "role");
                const auto diarist = number(*data, "diarist");
                const auto offset = number(*data, "offset");
                const auto* given = data->find("diarist");
                const auto* at = data->find("offset");
                if (action == "diaryBack") {
                    if (count != 7) return {};
                } else if (count != 11 || number(*data, "contract") != diary_contract ||
                           !given || !std::get_if<Id>(&given->storage()) || !at || !std::get_if<Id>(&at->storage()) ||
                           offset > 100000 ||
                           !(role == "player" ? allowed_.player_diary : role == "narrator" ? allowed_.narrator_diary :
                             (role == "npc" || role == "diarists") && allowed_.npc_diary) ||
                           (role == "npc" ? !diarist || diarist > 100 : diarist != 0) ||
                           (role == "diarists" && offset != 0)) return {};
                if (!bridge_.wheel(now, opening_)) return revoke();
                Event result;
                result.diary = DiaryAction{request, role, diarist, offset};
                return result;
            }
            if ((action == "npcDiary" && allowed_.write_diary) ||
                (action == "npcUpdate" && allowed_.update_npc) ||
                (action == "npcWait" && allowed_.wait_here) ||
                (action == "npcFollow" && allowed_.follow_player) ||
                (action == "npcActivate" && allowed_.activate) ||
                (action == "npcDeactivate" && allowed_.deactivate)) {
                if (count != 7) return {};
                if (!bridge_.wheel_target(now, opening_)) return revoke();
                auto event = revoke();
                if (action == "npcDiary") event.host = HostAction::write_diary;
                else if (action == "npcUpdate") event.host = HostAction::update_npc;
                else if (action == "npcWait") event.host = HostAction::wait_here;
                else if (action == "npcFollow") event.host = HostAction::follow_player;
                else if (action == "npcActivate") event.host = HostAction::activate;
                else event.host = HostAction::deactivate;
                return event;
            }
            if ((action == "npcPortrait" && allowed_.portrait) ||
                (allowed_.dashboard && (action == "browserHome" || action == "serverPlayer" ||
                    action == "serverNarrators" || action == "serverNarratorDiary" || action == "plugins" ||
                    (allowed_.background_life && (action == "serverLife" || action == "serverLifeHistory"))))) {
                if (count != 7) return {};
                if (!bridge_.wheel(now, opening_)) return revoke();
                auto event = revoke();
                if (action == "browserHome") event.host = HostAction::server_home;
                else if (action == "serverPlayer") event.host = HostAction::server_player;
                else if (action == "serverNarrators") event.host = HostAction::server_narrators;
                else if (action == "serverNarratorDiary") event.host = HostAction::server_narrator_diary;
                else if (action == "plugins") event.host = HostAction::plugins;
                else if (action == "serverLife") event.host = HostAction::server_life;
                else if (action == "serverLifeHistory") event.host = HostAction::server_life_history;
                else event.host = HostAction::portrait;
                return event;
            }
            if (action != "chat" || count != 7 || !allowed_.chat) return {};
            auto next = bridge_.chat(now, opening_);
            if (!next) return revoke();
            chat_parent_ = std::to_string(opening_.serial);
            opening_ = *next;
            for (std::uint32_t row = 1; row <= group_.size(); ++row)
                if (!bridge_.refresh(now, opening_, row)) return revoke();
            chat_ = true;
            auto target = message("chatSetTarget", {{"parent", chat_parent_}, {"name", name_}, {"capabilities", capabilities()},
                {"vision", !allowed_.place_stored ? "unknown" : *allowed_.place_stored ? "stored" : "missing"}});
            auto group = message("chatSetGroup", {{"targets", group_}});
            if (target.empty() || group.empty()) return revoke();
            Event event{{}, {target, group}};
            if (auto pickers = controls_message(); !pickers.empty()) event.receive.push_back(std::move(pickers));
            return event;
        }
        if (action == "savedSelect" || action == "savedCancel" || action == "savedOffer" ||
            action == "savedShown" || action == "savedDelete") {
            const auto selection = number(*data, "count");
            const auto previous = number(*data, "previous");
            if (action == "savedSelect") {
                if (count != 8 || (selection != 5 && selection != 10 && selection != 20 &&
                    selection != 50 && selection != 100)) return {};
            } else if (action == "savedCancel" ? count != 7 : count != 8 || !previous) return {};
            if (!bridge_.refresh(now, opening_, 1)) return revoke();
            Event event{};
            event.saved = SavedAction{action, request, previous, selection};
            return event;
        }
        // Under the same edit gate as Delete Events; the host refuses a second delete while one runs.
        if (action == "lineDelete") {
            const auto speaker = field(*data, "speaker");
            const auto text = field(*data, "text");
            const auto* occurrence = data->find("occurrence");
            // Every shown caption names its speaker; the host matches it exactly.
            if (count != 10 || !occurrence || !std::get_if<Id>(&occurrence->storage()) ||
                number(*data, "occurrence") > 100 || !MenuBridgeCodec::text(speaker, 256) || !MenuBridgeCodec::text(text, 4096))
                return {};
            if (!saved_editable()) return {{}, {line_deleted(request, "unavailable")}};
            if (!bridge_.refresh(now, opening_, 1)) return revoke();
            Event event{};
            event.line_delete = LineDelete{request, number(*data, "occurrence"), speaker, text};
            return event;
        }
        // Return from Chat back to Master Menu when the player clicks the SYNTH Chat header title.
        if (action == "masterMenu" && count == 7) {
            if (send_ && decision_.empty()) return {};
            auto next = bridge_.leave_chat(now, opening_);
            if (!next) return revoke();
            opening_ = *next;
            chat_ = false;
            chat_parent_.clear();
            displayed_.reset();
            send_ = note_ = profile_ = 0;
            decision_.clear();
            editable_ = note_ready_ = false;
            narrator_sent_.reset();
            map_tiles_sent_.reset();
            allowed_.initial_chat = false;
            Object state = menu_state_template_;
            for (auto& [k, v] : state) {
                if (k == "capabilities") v = capabilities();
            }
            state.emplace_back("openMaster", true);
            auto reply = message("masterMenuSetState", std::move(state));
            if (reply.empty()) return revoke();
            return {{}, {std::move(reply)}};
        }
        // Continue needs the recipient still present. Stop is honoured even when the scene has changed.
        if ((action == "chatContinue" && allowed_.continue_speaking) || (action == "chatHalt" && allowed_.halt)) {
            if (count != 7 || (action == "chatContinue" && send_ && decision_.empty())) return {};
            const bool present = group_.empty() ? bridge_.refresh(now, opening_) : bridge_.refresh(now, opening_, 1);
            auto event = revoke();
            if (present || action == "chatHalt")
                event.host = action == "chatContinue" ? HostAction::continue_speaking : HostAction::halt;
            return event;
        }
        // last_ seals a missing picker command before we return the current selection.
        if (action == "controlQuery" && allowed_.controls && controls_ready_ && count == 7) {
            if (!(group_.empty() ? bridge_.refresh(now, opening_) : bridge_.refresh(now, opening_, 1))) return revoke();
            control_request_ = request;
            return {{}, {controls_message()}};
        }
        // One change at a time, and only to a value the host offered in its latest publication.
        if (action == "controlSet" && allowed_.controls) {
            const auto setting = field(*data, "setting");
            if (count != 9 || !controls_ready_ || controls_.pending) return {};
            auto value = field(*data, "value");
            if (setting == "mood" || setting == "customMood") {
                // The save-bound session validates the key and Unicode draft atomically.
                if (!controls_.mood || !data->find("value") || !data->find("value")->is_string() ||
                    value.size() > (setting == "mood" ? 16U : 1280U)) return {};
            } else if (setting == "vanillaDialogue") {
                const auto* raw_value = data->find("value");
                const auto* enabled = raw_value ? std::get_if<bool>(&raw_value->storage()) : nullptr;
                if (!enabled || !controls_.vanilla_dialogue || *enabled == *controls_.vanilla_dialogue) return {};
                value = *enabled ? "on" : "off";
            } else if (setting == "audience") {
                if ((value != "normal" && value != "everyone") || value == controls_.audience) return {};
            } else {
                const auto* offered = setting == "mode" ? &controls_.modes : setting == "model" ? &controls_.models : nullptr;
                if (!offered || !std::ranges::contains(*offered, value, &Option::value) ||
                    value == (setting == "mode" ? controls_.mode : controls_.model)) return {};
            }
            if (!(group_.empty() ? bridge_.refresh(now, opening_) : bridge_.refresh(now, opening_, 1))) return revoke();
            control_request_ = request;
            controls_.pending = true;
            Event event;
            event.control = ControlChange{setting, value};
            return event;
        }
        // The Advanced drawer. Each closes the chat; the portrait and wait actions need the recipient still present.
        if (action == "chatAdvanced" && allowed_.advanced) {
            const auto kind = field(*data, "kind");
            const auto host = kind == "visionStore" ? HostAction::vision_store : kind == "visionDescribe" ? HostAction::vision_describe :
                kind == "visionPortrait" ? HostAction::portrait : kind == "waitHere" ? HostAction::wait_here :
                kind == "releaseWait" ? HostAction::release_wait : HostAction::none;
            if (count != 8 || host == HostAction::none) return {};
            const bool present = group_.empty() ? bridge_.refresh(now, opening_) : bridge_.refresh(now, opening_, 1);
            auto event = revoke();
            if (present || host == HostAction::vision_store || host == HostAction::vision_describe) event.host = host;
            return event;
        }
        if (allowed_.suggestions && action == "chatDismiss" && count == 7) {
            Event event{};
            event.dismiss_suggestions = true;
            return event;
        }
        if (allowed_.suggestions && action == "chatSuggest" && count == 8 &&
            number(*data, "rid") == 1 && saved_editable() && controls_.mode == "AUTOCHAT" &&
            bridge_.refresh(now, opening_, 1)) {
            Event event{};
            event.suggest = request;
            return event;
        }
        // The chat opened with no NPC: untargetedSend submits directly in NARRATOR / INJECTION_LOG / Everyone modes.
        if (action == "untargetedSend") {
            if (!group_.empty() || !allowed_.send || count != 8 || (send_ && decision_.empty())) return {};
            if (allowed_.controls && (!controls_ready_ || controls_.pending))
                return {{}, {send_result(request, "refused")}};
            Bridge::Command cmd{};
            cmd.opening = opening_;
            cmd.request = request;
            cmd.action = Action::untargeted_send;
            cmd.text = field(*data, "text");
            send_ = request;
            decision_.clear();
            if (!bridge_.refresh(now, opening_)) return revoke();
            if (auto ticket = bridge_.begin(now, cmd)) return {std::move(ticket), {}};
            decision_ = send_result(request, "refused");
            return {{}, {decision_}};
        }
        // The chat opened with no NPC has no row to name: its line goes to the private narrator, settled like a send.
        if (action == "narratorSend") {
            if (!group_.empty() || !allowed_.narrator || !allowed_.send || count != 8 || (send_ && decision_.empty())) return {};
            Bridge::Command cmd{};
            cmd.opening = opening_;
            cmd.request = request;
            cmd.action = Action::narrator;
            cmd.text = field(*data, "text");
            send_ = request;
            decision_.clear();
            if (!bridge_.refresh(now, opening_)) return revoke();
            if (auto ticket = bridge_.begin(now, cmd)) return {std::move(ticket), {}};
            decision_ = send_result(request, "refused");
            return {{}, {decision_}};
        }
        // The Narrator tab never addresses an NPC row; the host checks the private narrator and the menu's session.
        if (allowed_.narrator && action.starts_with("narrator")) {
            NarratorAction press{request};
            const auto text = [&](const char* key, std::size_t limit) {
                const auto* value = data->find(key);
                return value && value->is_string() && value->as_string().size() <= limit && !value->as_string().contains('\0');
            };
            const auto narrator = field(*data, "narrator");
            const bool named = text("narrator", 64) && (narrator.empty() || (narrator.size() == 35 && narrator.starts_with("nd-") &&
                narrator.find_first_not_of("0123456789abcdef", 3) == std::string::npos));
            if ((action == "narratorNpcs" || action == "narratorComment" || action == "narratorUpdateProfile") && count == 7) {
                press.act = action == "narratorNpcs" ? "npcs" : action == "narratorUpdateProfile" ? "update_profile" : "comment";
            } else if (action == "narratorChorus" && count == 7 && allowed_.narrator_chorus) {
                press.act = "chorus";
            } else if ((action == "narratorTalk" || action == "narratorLibrary") && count == 8 && named) {
                press.act = action == "narratorTalk" ? "talk" : "library";
                press.narrator = narrator;
            } else if ((action == "narratorSelect" || action == "narratorRetire") && count == 8 && named && !narrator.empty()) {
                press.act = action == "narratorSelect" ? "select" : "retire";
                press.narrator = narrator;
            } else if (action == "narratorSave" && count == 14 && named) {
                // The server's limits are characters; four bytes each is the most a character takes.
                const auto* profile = data->find("profile");
                if (!text("name", 256) || !text("personality", 16000) || !text("background", 16000) || !text("style", 8000) ||
                    !text("voice", 512) || !profile || !std::get_if<Id>(&profile->storage()) || number(*data, "profile") > 2147483647U)
                    return {};
                press.act = "save";
                press.narrator = narrator;
                press.name = field(*data, "name");
                press.personality = field(*data, "personality");
                press.background = field(*data, "background");
                press.style = field(*data, "style");
                press.voice = field(*data, "voice");
                press.profile = number(*data, "profile");
            } else return {};
            Event event{};
            event.narrator = std::move(press);
            return event;
        }
        const bool choose = action == "groupTalk" || action == "groupAuto";
        if (allowed_.manual_group && allowed_.send && (choose || action == "groupToggle" || action == "groupEnd")) {
            const bool clear = action == "groupEnd" || action == "groupAuto";
            const auto member = clear ? 0 : number(*data, "rid");
            if (clear ? count != 7 : count != 8 || !member || member > group_.size()) return {};
            if (!bridge_.refresh(now, opening_, member ? static_cast<std::uint32_t>(member) : 1)) return revoke();
            Event event{};
            event.group_request = request;
            if (choose) event.choose_listener = static_cast<std::uint32_t>(member);
            else event.toggle_member = static_cast<std::uint32_t>(member);
            return event;
        }
        // Standing Scene Note belongs to the playthrough: works both with a targeted NPC (rid=1) and untargeted (rid=0 or 1).
        if (allowed_.read_note && action.starts_with("standingNote")) {
            const auto* rid_field = data->find("rid");
            const auto rid = number(*data, "rid");
            const bool rid_ok = group_.empty()
                ? (rid_field && std::holds_alternative<Id>(rid_field->storage()) && (rid == 0 || rid == 1))
                : (rid == 1);
            if (!rid_ok) return {};
            Bridge::Command cmd{};
            cmd.opening = opening_;
            cmd.request = request;
            cmd.row = group_.empty() ? 0U : 1U;
            if (action == "standingNoteRead" && count == 8) cmd.action = Action::read_note;
            else if (action == "standingNoteSave" && count == 9 && allowed_.save_note && note_ready_) {
                cmd.action = Action::save_note;
                cmd.text = field(*data, "text");
            } else if (action == "standingNoteClear" && count == 8 && allowed_.clear_note && note_ready_)
                cmd.action = Action::clear_note;
            else return {};
            note_ = request;
            note_ready_ = false;
            if (!(group_.empty() ? bridge_.refresh(now, opening_) : bridge_.refresh(now, opening_, cmd.row)))
                return revoke();
            if (auto ticket = bridge_.begin(now, cmd)) return {std::move(ticket), {}};
            allowed_.read_note = false;
            return {{}, {failure(cmd)}};
        }
        const auto row = number(*data, "rid");
        if (!row || row > group_.size()) return {};
        Bridge::Command cmd{};
        cmd.opening = opening_;
        cmd.request = request;
        cmd.row = static_cast<std::uint32_t>(row);
        std::optional<std::uint32_t> listener;
        if (allowed_.manual_group && allowed_.send && count == 9 && (action == "sendDirect" || action == "sendAuto")) {
            if (!bridge_.refresh(now, opening_, cmd.row)) return revoke();
            listener = action == "sendDirect" ? cmd.row : 0;
            cmd.row = 1; // Keep the existing single-send receipt on the opening.
        }
        const auto pair = action == "sendSuggestion" && count == 10 && row == 1 && allowed_.suggestions
            ? number(*data, "pair") : 0;
        if (pair && (!saved_editable() || controls_.mode != "AUTOCHAT"))
            return {{}, {send_result(request, "refused")}};
        if (pair) listener = 1;
        if (allowed_.send && (pair || ((listener || (action == "send" && row == 1)) && count == 9))) {
            if (allowed_.controls && (!controls_ready_ || controls_.pending))
                return {{}, {send_result(request, "refused")}};
            if (send_ && decision_.empty()) return {};
            cmd.action = Action::send;
            cmd.text = field(*data, "text");
            send_ = request;
            decision_.clear();
        } else if (allowed_.read_profile && std::get<bool>(group_[row - 1].find("profile")->storage())) {
            if (action == "profileRefresh" && count == 8) cmd.action = Action::read_profile;
            else if (editable_) {
                cmd.revision = field(*data, "revision");
                if (action == "profileAssign" && count == 10 && allowed_.assign) {
                    cmd.action = Action::assign;
                    cmd.profile = number(*data, "profile");
                } else if (action == "profileRoleplay" && count == 13 && allowed_.roleplay) {
                    cmd.action = Action::roleplay;
                    Bridge::Roleplay fields;
                    for (std::size_t i = 0; i < fields.size(); ++i) {
                        const auto* value = data->find(roleplay_keys[i]);
                        if (!value || !value->is_string()) return {};
                        const auto& text = value->as_string();
                        if (text.size() > Bridge::roleplay_limit || text.contains('\0')) return {};
                        // Normalize before the ticket is copied so both echo checks see the stored value.
                        if (text.find_first_not_of(" \t\n\r\v") != std::string::npos) fields[i] = text;
                    }
                    cmd.roleplay = std::move(fields);
                } else if (action == "profileSetting" && count == 11) {
                    const auto setting = field(*data, "setting");
                    const auto enabled = data->find("enabled");
                    if (!enabled || !enabled->is_bool()) return {};
                    if (setting == "middleTerm" && allowed_.middle_term) cmd.action = Action::middle_term;
                    else if (setting == "random" && allowed_.random) cmd.action = Action::random;
                    else if (setting == "bgl" && allowed_.bgl) cmd.action = Action::bgl;
                    else return {};
                    cmd.enabled = enabled->as_bool();
                } else return {};
            } else return {};
            profile_ = request;
            editable_ = false;
        } else return {};

        if (!bridge_.refresh(now, opening_, cmd.row)) return revoke();
        if (auto ticket = bridge_.begin(now, cmd)) {
            Event event{std::move(ticket), {}};
            event.pair = pair;
            event.listener = listener;
            return event;
        }
        if (request == note_) allowed_.read_note = false;
        if (request == send_) decision_ = send_result(request, "refused");
        return {{}, {request == send_ ? decision_ : failure(cmd)}};
    }

    // Call only for a definitive send outcome. A query while unsettled returns pending.
    [[nodiscard]] std::string finish_send(const Snapshot& now, const Bridge::Ticket& ticket, Decision decision) {
        const auto& cmd = ticket.command;
        if ((cmd.action != Action::send && cmd.action != Action::narrator && cmd.action != Action::untargeted_send) ||
            bridge_.finish(now, ticket, decision == Decision::accepted) == Bridge::Outcome::drop ||
            cmd.request != send_) return {};
        decision_ = send_result(send_, decision == Decision::accepted ? "accepted" :
                                decision == Decision::not_received ? "not_received" : "refused");
        return decision_;
    }

    // A successful empty note is null. Refusals and invalid responses lock the editor.
    [[nodiscard]] std::string finish_note(const Snapshot& now, const Bridge::Ticket& ticket, bool acknowledged,
                                          std::optional<std::string> note = {}) {
        const auto& cmd = ticket.command;
        if (cmd.action != Action::read_note && cmd.action != Action::save_note && cmd.action != Action::clear_note)
            return {};
        constexpr auto limit = ChatPanel::NOTE_LIMIT;
        if (note && (note->size() > limit * 4 || note->contains('\0') ||
            std::ranges::count_if(*note, [](unsigned char c) { return (c & 0xc0) != 0x80; }) >
                static_cast<std::ptrdiff_t>(limit))) acknowledged = false;
        std::string reply;
        if (acknowledged && cmd.opening == opening_ && cmd.request == note_)
            reply = message("chatSetStandingNote", {{"request", cmd.request}, {"status", "ready"},
                                                    {"text", note ? Value(*note) : Value(nullptr)}});
        auto outcome = bridge_.finish(now, ticket, !reply.empty());
        if (outcome == Bridge::Outcome::drop || cmd.request != note_) return {};
        note_ready_ = outcome == Bridge::Outcome::apply;
        if (!note_ready_) allowed_.read_note = false;
        return note_ready_ ? reply : failure(cmd);
    }

    // Derive bridge authorization and the visible choices from the same acknowledged data.
    [[nodiscard]] std::string finish_profile(const Snapshot& now, const Bridge::Ticket& ticket,
                                             const Profile* data = nullptr) {
        const auto& cmd = ticket.command;
        if (cmd.action != Action::read_profile && cmd.action != Action::assign &&
            cmd.action != Action::middle_term && cmd.action != Action::random && cmd.action != Action::roleplay &&
            cmd.action != Action::bgl) return {};
        Bridge::Profile grant;
        std::string reply;
        if (data && cmd.opening == opening_ && cmd.request == profile_)
            reply = profile_result(cmd, *data, grant);
        auto outcome = bridge_.finish(now, ticket, !reply.empty(), std::move(grant));
        if (outcome == Bridge::Outcome::drop || cmd.request != profile_) return {};
        editable_ = outcome == Bridge::Outcome::apply && data && !data->locked;
        return outcome == Bridge::Outcome::apply ? reply : failure(cmd);
    }

    // While paused the only valid command is a single frozen row and quantity. No scene capture here.
    Id selectInteract(std::string_view raw, const core::CancellationToken& session) {
        const auto data = parse(raw);
        if (!data || chat_ || data->as_object().size() != 9 || (field(*data, "action") != "compare" &&
            field(*data, "action") != "give") ||
            field(*data, "page") != page_ || field(*data, "token") != token_ ||
            field(*data, "generation") != std::to_string(opening_.generation.value()) ||
            field(*data, "opening") != std::to_string(opening_.serial)) return 0;
        const auto request = number(*data, "request"), row = number(*data, "row"), amount = number(*data, "amount");
        if (request <= last_ || row > 256 || amount > 1000000 ||
            !bridge_.select_interact(opening_, session, static_cast<std::uint32_t>(row),
                                     static_cast<std::uint32_t>(amount), field(*data, "action") == "give")) return 0;
        return last_ = request;
    }

    // One described Interact action while paused: the text, an offered row (zero for none) and its amount.
    struct Describe final {
        Id request{}, row{}, amount{};
        std::string text;
    };
    [[nodiscard]] std::optional<Describe> selectDescribe(std::string_view raw) {
        const auto data = parse(raw);
        if (!data || chat_ || data->as_object().size() != 10 || field(*data, "action") != "describe" ||
            field(*data, "page") != page_ || field(*data, "token") != token_ ||
            field(*data, "generation") != std::to_string(opening_.generation.value()) ||
            field(*data, "opening") != std::to_string(opening_.serial)) return {};
        const auto* row = data->find("row");
        Describe describe{number(*data, "request"), number(*data, "row"), number(*data, "amount"), field(*data, "text")};
        // Row zero is a valid "No Item"; never coerce a missing or malformed row to it.
        if (!row || !std::holds_alternative<Id>(row->storage()) || describe.request <= last_ || describe.row > 512 ||
            !describe.amount || describe.amount > 1000000 || !text(describe.text, 1000)) return {};
        last_ = describe.request;
        return describe;
    }

    // One server-supplied action selected while the Interact chooser is open (8 envelope keys: 7 standard + "id").
    // Only an id offered in the current "choose" state is accepted; no hardcoded default actions exist (CHIM 4 parity).
    [[nodiscard]] std::optional<InteractAction> selectInteractAction(std::string_view raw) {
        const auto data = parse(raw);
        if (!data || chat_ || data->as_object().size() != 8 || field(*data, "action") != "interactAction" ||
            field(*data, "page") != page_ || field(*data, "token") != token_ ||
            field(*data, "generation") != std::to_string(opening_.generation.value()) ||
            field(*data, "opening") != std::to_string(opening_.serial)) return {};
        const auto request = number(*data, "request");
        const auto id = field(*data, "id");
        if (request <= last_ || !valid_interact_action(id) ||
            !std::ranges::contains(offered_interact_actions_, id)) return {};
        last_ = request;
        return InteractAction{request, id};
    }

    // CHIM 4 parity: no hardcoded client-invented default quick actions. Only server-supplied actions/recipes are shown.
    [[nodiscard]] static std::vector<InteractQuickAction> default_interact_actions(bool /*can_follow*/ = false,
                                                                                   bool /*can_wait*/ = false) {
        return {};
    }

    // CHIM 4 interact.js TOKEN grammar: 1..64 characters of [A-Za-z0-9_.:-] (e.g. "synth:mend").
    [[nodiscard]] static bool valid_interact_action(std::string_view id) noexcept {
        if (id.empty() || id.size() > 64) return false;
        return std::ranges::all_of(id, [](unsigned char c) {
            return (c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') ||
                   c == '_' || c == '.' || c == ':' || c == '-';
        });
    }

    // Retained for backward compatibility; no hardcoded client prompts are invented.
    [[nodiscard]] static std::string interact_action_prompt(std::string_view /*id*/) {
        return {};
    }

    Bridge& interactBridge() { return bridge_; }
    // Transfer rows come first and alone can be compared or given; extra rows are offered for a described action only.
    // actions carries only real server-supplied actions/recipes (empty omits "actions" completely, matching CHIM 4).
    std::string interactState(const char* state, const Bridge::InteractRows& rows = {}, Id count = 0,
                              const Bridge::InteractRows& extras = {},
                              std::span<const InteractQuickAction> actions = {}) const {
        const auto kind = [](std::uint16_t type) {
            return type == 0x2B ? "weapon" : type == 0x1D ? "apparel" : type == 0x30 ? "aid" : type == 0x2C ? "ammo" : "misc";
        };
        Array items;
        // At most 256 transfer rows, as before, so an extra row's ordinal is always the shown transfer count plus its index.
        for (const auto* list : {&rows, &extras}) {
            for (const auto& item : *list) {
                if (items.size() == (list == &rows ? 256U : 512U)) break;
                items.emplace_back(Object{{"name", item.display_name}, {"count", Id{item.count}}, {"kind", kind(item.form_type)},
                    {"value", Id{static_cast<std::uint32_t>(std::max(item.value, 0))}}, {"transfer", list == &rows}});
            }
        }
        offered_interact_actions_.clear();
        Object fields{{"state", state}, {"items", std::move(items)}, {"count", count}};
        if (state && std::string_view{state} == "choose" && !actions.empty()) {
            Array action_rows;
            for (const auto& act : actions) {
                if (action_rows.size() == 16U) break;
                if (!valid_interact_action(act.id) || act.label.empty() ||
                    std::ranges::contains(offered_interact_actions_, act.id)) continue;
                offered_interact_actions_.push_back(act.id);
                action_rows.emplace_back(Object{{"id", act.id}, {"label", act.label}, {"description", act.description}});
            }
            if (!action_rows.empty()) fields.emplace_back("actions", std::move(action_rows));
        }
        return message("interactState", std::move(fields), 262144, 512);
    }

    // Publish only the pair held by the native opening. Empty means unavailable.
    [[nodiscard]] std::string suggestions(Id request, const std::vector<std::string>& lines) const {
        Array replies;
        for (const auto& line : lines) replies.emplace_back(line);
        return message("chatSuggestions", {{"request", request}, {"replies", std::move(replies)}});
    }

    [[nodiscard]] std::string exchange_state(bool available) const {
        return message("exchangeState", {{"available", available}});
    }

    [[nodiscard]] bool saved_editable() const {
        return chat_ && !group_.empty() && allowed_.send && allowed_.controls && controls_ready_ &&
            !controls_.pending && !(send_ && decision_.empty());
    }

    [[nodiscard]] std::string saved_state(Id request, const char* status, Id found = 0) const {
        return message("savedState", {{"request", request}, {"status", status}, {"found", found}});
    }

    // A line delete's one answer: deleted, missing (not in the saved history), kept (earlier_load or referenced),
    // busy (another delete runs), unconfirmed (posted without an answer) or unavailable.
    [[nodiscard]] std::string line_deleted(Id request, const char* outcome, std::string_view reason = {}) const {
        return message("chatLineDeleted", {{"request", request}, {"outcome", outcome}, {"reason", std::string{reason}}});
    }

    // The focused chat mirrors this load's display buffer, including withdrawals and deletion.
    [[nodiscard]] std::string recent_context() {
        if (!chat_) return {};
        const auto recent = ChatPanel::get().recent(opening_.generation.value());
        if (displayed_ == recent) return {};
        Array lines;
        for (auto it = recent.rbegin(); it != recent.rend(); ++it) {
            if (!*it) continue;
            const auto& line = **it;
            lines.emplace_back(Object{{"speaker", line.speaker}, {"text", line.text}, {"vanilla", line.vanilla}});
        }
        auto reply = message("chatSetRecent", {{"lines", std::move(lines)}});
        // Escaped text may exceed the page limit. Clear stale rows even on encoding failure.
        if (reply.empty()) reply = message("chatSetRecent", {{"lines", Array{}}});
        displayed_ = recent;
        return reply;
    }

    [[nodiscard]] std::string line(const Snapshot& now, Bridge::Opening opening, std::string_view token,
                                    std::string speaker, std::string body, bool player) {
        if (!chat_ || token != token_ ||
            !(group_.empty() ? bridge_.refresh(now, opening) : bridge_.refresh(now, opening, 1))) return {};
        return message("chatAddLine", {{"context", token_}, {"speaker", speaker}, {"text", body},
                                       {"kind", player ? "player" : "npc"}});
    }

    // Publish only row numbers. The page never supplies an actor identity.
    [[nodiscard]] std::string membership(const std::vector<std::uint32_t>& members, bool automatic, bool accepted,
                                         std::optional<std::uint32_t> listener = {},
                                         std::optional<std::size_t> total = {}, Id request = {}) const {
        if (!chat_ || !allowed_.manual_group) return {};
        Array ids;
        for (auto row : members) ids.emplace_back(Id{row});
        Object fields{{"members", std::move(ids)}, {"automatic", automatic}, {"accepted", accepted}};
        if (request) fields.emplace_back("request", request);
        fields.emplace_back("memberCount", static_cast<int>(total.value_or(members.size())));
        if (listener && accepted) fields.emplace_back("listener", Id{*listener});
        return message("chatMembership", std::move(fields));
    }

    // Portrait messages never advance command counters or grant profile access.
    [[nodiscard]] std::string portrait(std::uint32_t row, std::string jpeg) const {
        if (!opening_.serial || !row || row > (chat_ ? group_.size() : 1)) return {};
        return message("menuPortrait", {{"rid", Id(row)}, {"request", Id(row)},
                                        {"jpeg_base64", std::move(jpeg)}});
    }

    [[nodiscard]] std::string clear_portraits() const { return message("menuPortraitClear", {}); }

    // Host, on every change of the acknowledged state. Empty until the chat is open; the opening carries the latest.
    [[nodiscard]] std::string controls(Controls state) {
        if (!opening_.serial || !allowed_.controls || state.modes.size() > 32 || state.models.size() > 32) return {};
        controls_ = std::move(state);
        controls_ready_ = true;
        return chat_ ? controls_message() : std::string{};
    }

    [[nodiscard]] Id voice_ticket() const {
        return opening_.serial && !chat_ ? allowed_.voice_ticket : 0;
    }

    // Suppress unchanged snapshots only within this opening. A different ticket cannot reauthorize it.
    [[nodiscard]] std::string voice_progress(Id ticket, voice::Progress state) {
        if (!voice_ticket()) return {};
        if (ticket != voice_ticket()) state = {};
        if (voice_sent_ == state) return {};
        voice_sent_ = state;
        return message("voiceProgress", {{"revision", ++voice_revision_}, {"phase", Id(state.phase)},
            {"bulk", state.bulk}, {"bulkPending", state.bulkPending},
            {"ready", state.ready}, {"failed", state.failed}, {"total", state.total}});
    }

    // The other Utilities cards, suppressed like voice_progress while unchanged within this opening.
    [[nodiscard]] std::string location_progress(utilities::LocationReadback state) {
        if (!voice_ticket() || !allowed_.locations || location_sent_ == state) return {};
        location_sent_ = state;
        return message("locationProgress", {{"revision", ++voice_revision_}, {"phase", Id(state.phase)},
            {"total", state.total}, {"sent", state.sent}, {"stored", state.stored}, {"refused", state.refused}});
    }

    [[nodiscard]] std::string initialize_progress(utilities::InitializeReadback state) {
        if (!voice_ticket() || !allowed_.initialize || initialize_sent_ == state) return {};
        initialize_sent_ = state;
        return message("initializeProgress", {{"revision", ++voice_revision_}, {"available", state.available},
            {"running", state.running}, {"stopping", state.stopping}, {"current", Id(state.current)},
            {"step", state.step}, {"steps", state.steps}, {"outcome", Id(state.outcome)}, {"seconds", state.seconds}});
    }

    [[nodiscard]] std::string quest_stop_state(utilities::QuestStopReadback state) {
        if (!voice_ticket() || !allowed_.quest_stop || quest_stop_sent_ == state) return {};
        quest_stop_sent_ = state;
        return message("questStopState", {{"revision", ++voice_revision_}, {"phase", Id(state.phase)},
            {"stopped", state.stopped}});
    }

    // The Custom Location card: the place at the player's spot and the last answer, suppressed like the cards above.
    // The place's name, types and description are the player's own text, shown by the page as plain text.
    [[nodiscard]] std::string place_state(utilities::PlaceReadback state) {
        if (!voice_ticket() || !allowed_.custom_location || place_sent_ == state) return {};
        place_sent_ = state;
        Array tags;
        for (const auto& tag : state.tags) tags.emplace_back(tag);
        return message("placeState", {{"revision", ++voice_revision_}, {"phase", Id(state.phase)}, {"refusal", Id(state.refusal)},
            {"busy", state.busy}, {"hasPlace", state.has_place}, {"placeId", state.place_id}, {"name", state.name},
            {"description", state.description}, {"tags", std::move(tags)}, {"radius", state.radius},
            {"count", state.count}, {"limit", state.limit}});
    }

    // The Narrator tab's list and talk state, sent once per change while the chat is open.
    [[nodiscard]] std::string narrator_state(const NarratorView& state) {
        if (!chat_ || !allowed_.narrator || narrator_sent_ == state) return {};
        Array roster, history;
        for (const auto& entry : state.roster)
            roster.emplace_back(Object{{"id", entry.id}, {"name", entry.name}, {"revision", entry.revision}, {"latest", entry.latest}});
        for (const auto& [speaker, line] : state.history) history.emplace_back(Object{{"speaker", speaker}, {"text", line}});
        Object fields{{"available", state.available}, {"loaded", state.loaded}, {"talking", state.talking},
            {"busy", state.busy}, {"chorus", state.chorus}, {"object", state.object}, {"retire", state.retire},
            {"selected", state.selected}, {"addressed", state.addressed}, {"roster", std::move(roster)},
            {"history", std::move(history)}};
        if (state.dynamic_profile) {
            Object dyn;
            if (!state.dynamic_profile->personality.empty()) dyn.emplace_back("personality", state.dynamic_profile->personality);
            if (!state.dynamic_profile->style.empty()) dyn.emplace_back("style", state.dynamic_profile->style);
            if (!state.dynamic_profile->goals.empty()) dyn.emplace_back("goals", state.dynamic_profile->goals);
            fields.emplace_back("dynamicProfile", std::move(dyn));
        }
        auto result = message("narratorState", std::move(fields));
        if (!result.empty()) narrator_sent_ = state;
        return result;
    }

    // The next narrator_state is sent even when unchanged, so a refused press still settles the page.
    void narrator_resend() noexcept { narrator_sent_.reset(); }

    // The editor's answer: read, saved, created, conflict, refused, failed (nothing was read) or unknown (a save whose
    // answer was lost; the page rereads before it retries). shown is the asked or saved narrator's text, or null.
    [[nodiscard]] std::string narrator_library(const NarratorAction& press, std::string_view outcome, std::string_view problem,
                                               Array rows, Array profiles, Value shown, Id max) const {
        if (!chat_ || !allowed_.narrator) return {};
        return message("narratorLibrary", {{"request", press.request}, {"act", press.act}, {"outcome", std::string{outcome}},
            {"message", std::string{problem}}, {"narrators", std::move(rows)}, {"profiles", std::move(profiles)},
            {"shown", std::move(shown)}, {"max", max}});
    }

    // The next Utilities card snapshot is sent even when unchanged, so a press always settles the card.
    void voice_resend() noexcept { voice_sent_.reset(); }
    void location_resend() noexcept { location_sent_.reset(); }
    void initialize_resend() noexcept { initialize_sent_.reset(); }
    void quest_stop_resend() noexcept { quest_stop_sent_.reset(); }

    // The next place_state is sent even when unchanged, so a refused press still settles the page.
    void place_resend() noexcept { place_sent_.reset(); }

    // Live terrain tile build progress pushed to Utilities and BGL Map while the menu stays open.
    [[nodiscard]] std::string map_tiles_state(const MapTilesState& state) {
        if (!opening_.serial || chat_ || !allowed_.map_tiles || map_tiles_sent_ == state) return {};
        map_tiles_sent_ = state;
        return message("mapTilesState", {{"running", state.running}, {"done", state.done},
            {"total", state.total}, {"ready", state.ready}, {"uploaded", state.uploaded},
            {"message", state.message}});
    }

    // Force the next map_tiles_state call to emit even if fields match the last snapshot.
    void map_tiles_resend() noexcept { map_tiles_sent_.reset(); }

    // The Item NPC panel's list for the next open(): the names the page shows, in the order the host keeps its choices.
    void item_npc_items(std::vector<std::string> items) { item_npc_items_ = std::move(items); }

    // Why the Item NPC panel's Create NPC was refused; the menu stays open.
    [[nodiscard]] std::string item_npc_state(Id request, std::string refusal) const {
        return message("itemNpcState", {{"request", request}, {"message", std::move(refusal)}});
    }

    [[nodiscard]] std::string menu_scale(std::uint32_t percent) const {
        return message("menuScale", {{"percent", Id(percent)}});
    }

    [[nodiscard]] Bridge::Opening opening() const { return opening_; }
    [[nodiscard]] bool in_chat() const noexcept { return chat_; }

    void set_info_hud_visible(bool visible) {
        const bool shown = allowed_.info_hud && visible;
        for (auto& [k, v] : menu_state_template_) {
            if (k == "infoHudVisible") {
                v = shown;
                return;
            }
        }
    }

    // Echo the opening and request while keeping native actor handles out of the browser.
    std::string life_page(const BglAction& action, bool ok, Array rows, Id page, bool more, Id wheelSlot = 0) const {
        const auto count = rows.size();
        Object fields{{"request", action.request}, {"slot", action.slot}, {"ok", ok},
            {"rows", std::move(rows)}, {"pageIndex", page}, {"more", more}};
        if (ok && !action.slot) {
            fields.emplace_back("roster", action.roster);
            if (!action.roster.empty() && wheelSlot && wheelSlot <= count)
                fields.emplace_back("wheelSlot", wheelSlot);
        }
        // A roster with CHIM 4's columns may reach the server's 256 KiB ceiling.
        return message("bglPage", std::move(fields), 262144 + 1024);
    }

    // One map answer for the Map tab, or ok false with nothing to draw. Its places reach the decoder's 1500 limit.
    std::string life_map(const BglMapAction& action, bool ok, Array maps, Array places, Array npcs) const {
        return message("bglMap", {{"request", action.request}, {"ok", ok}, {"maps", std::move(maps)},
            {"places", std::move(places)}, {"npcs", std::move(npcs)}}, 262144 + 65536, 1600);
    }

    // The outcome token of one row action; empty when the answer is unknown or nothing was sent.
    std::string life_write(const BglWriteAction& action, std::string outcome) const {
        return message("bglWrite", {{"request", action.request}, {"act", action.act}, {"outcome", std::move(outcome)}});
    }

    // The Info HUD switch's answer: the state after the host flipped it. The menu stays open.
    [[nodiscard]] std::string info_hud_reply(const Snapshot& now, Bridge::Opening page, Id request, bool visible) {
        if (!request || page != opening_ || !allowed_.info_hud || chat_ || !bridge_.wheel(now, page)) return {};
        set_info_hud_visible(visible);
        return message("infoHud", {{"request", request}, {"visible", visible}});
    }

    [[nodiscard]] std::string hud_reply(const Snapshot& now, Bridge::Opening page, Id request,
                                        const char* status, std::optional<config::HudCorners> pair) {
        if (!request || hud_request_ != request || page != opening_ || !allowed_.hud_corners ||
            chat_ || !bridge_.wheel(now, page)) return {};
        Object fields{{"request", request}, {"status", status}};
        if (pair) {
            fields.emplace_back("contextCorner", Id{pair->context});
            fields.emplace_back("infoHudCorner", Id{pair->status});
            fields.emplace_back("recentContext", pair->recent);
        }
        hud_request_ = 0;
        hud_displayed_ = pair;
        return message("hudCorners", std::move(fields));
    }

    // The server's answer to one Create Character request: its HTTP status and its JSON body (an object, or none).
    [[nodiscard]] std::string creator_reply(const CreatorAction& action, int status, Value body) const {
        Object fields{{"request", action.request}, {"status", Id(status > 0 ? status : 0)}, {"body", std::move(body)},
                      {"version", 1}, {"type", "creatorReply"}, {"page", page_}, {"token", token_},
                      {"generation", std::to_string(opening_.generation.value())}, {"opening", std::to_string(opening_.serial)}};
        try {
            // The catalog has more members than other replies; the page takes at most 128 KiB.
            return json::write(std::move(fields), {131072, 10, 32768, 2048, 2048});
        } catch (const json::Error&) {
            return creator_reply(action, 0, Value{nullptr});
        }
    }

    // Expose list rows and page offsets only. Receipt, save identifiers, actors and entry IDs stay native.
    // keep is the new row of the NPC read last, or 0.
    [[nodiscard]] std::string diary_page(const DiaryAction& action, const DiaryBook* book, Id keep = 0) const {
        const bool list = action.role == "diarists";
        Object fields{{"contract", diary_contract}, {"role", action.role}, {"request", action.request},
                      {"diarist", action.diarist}, {"offset", action.offset},
                      {"status", !book ? "error" : (list ? book->diarists.empty() : book->entries.empty()) ? "empty" : "ready"}};
        if (book && list) {
            Array rows;
            for (std::size_t i = 0; i < book->diarists.size(); ++i) {
                const auto& row = book->diarists[i];
                rows.emplace_back(Object{{"row", Id{i + 1}}, {"name", row.name}, {"entries", Id{row.entries}},
                                         {"latest", row.latest}});
            }
            fields.emplace_back("diarists", std::move(rows));
            fields.emplace_back("keep", keep);
        } else if (book) {
            Array rows;
            for (const auto& entry : book->entries)
                rows.emplace_back(Object{{"id", Id{entry.id}}, {"date", entry.date}, {"time", entry.time}, {"reason", entry.reason},
                                         {"topic", entry.topic}, {"content", entry.content}});
            fields.emplace_back("entries", std::move(rows));
            fields.emplace_back("more", book->more);
        }
        return message("diaryPage", std::move(fields), 1024U * 1024U);
    }

    // Diary audio playback state pushed back to diaries.js (#712).
    [[nodiscard]] std::string diary_audio_state(Id request, Id entry, std::string_view state,
                                                std::string_view detail = {}) const {
        if (!opening_.serial || chat_) return {};
        return message("diaryAudioState", {{"contract", diary_contract}, {"request", request}, {"entry", entry},
                                           {"status", std::string{state}}, {"message", std::string{detail}}});
    }

    // A listed diarist's portrait, tied to the list read that numbered its row.
    [[nodiscard]] std::string diary_portrait(Id list, Id row, std::string jpeg) const {
        return message("diaryPortrait", {{"contract", diary_contract}, {"request", list}, {"row", row},
                                         {"jpeg_base64", std::move(jpeg)}});
    }

private:
    static bool text(const std::string& value, std::size_t limit) {
        return value.size() <= limit && !value.contains('\0') &&
               value.find_first_not_of(" \t\r\n\v\f") != std::string::npos;
    }

    static std::string field(const Value& data, std::string_view key) {
        const auto* value = data.find(key);
        return value && value->is_string() ? value->as_string() : std::string{};
    }

    static Id number(const Value& data, std::string_view key) {
        const auto* value = data.find(key);
        const auto* id = value ? std::get_if<Id>(&value->storage()) : nullptr;
        return id && *id <= core::RuntimeGeneration::maximum_wire_value ? *id : 0;
    }

    // A Create Character command carries its payload as one long string; a Narrator tab save carries 14 members and longer
    // text. Only those commands may use the wider limits.
    enum class Wide { none, creator, narrator_save };
    static std::optional<Value> parse(std::string_view raw, Wide wide = Wide::none) {
        try {
            auto data = wide == Wide::narrator_save ? json::parse(raw, {32768, 2, 16384, 1, 14})
                      : wide == Wide::creator      ? json::parse(raw, {32768, 2, 32768, 1, 13})
                                                   : json::parse(raw, {32768, 2, 4096, 1, 13});
            if (number(data, "version") == 1) return data;
        } catch (const json::Error&) {}
        return {};
    }

    Array capabilities() const {
        Array result;
        if (!chat_ && allowed_.background_life) result.emplace_back("backgroundLife");
        if (!chat_ && allowed_.character_creator) result.emplace_back("characterCreator");
        if (!chat_ && allowed_.player_diary) result.emplace_back("diary.player");
        if (!chat_ && allowed_.narrator_diary) result.emplace_back("diary.narrator");
        if (!chat_ && allowed_.npc_diary) result.emplace_back("diary.npc");
        if (!chat_ && allowed_.voice_ticket) {
            result.emplace_back("voiceUtilities");
            if (allowed_.initial_utilities) result.emplace_back("initialUtilities");
            if (allowed_.initialize) result.emplace_back("initializeUtilities");
            if (allowed_.locations) result.emplace_back("locationUtilities");
            if (allowed_.quest_stop) result.emplace_back("questStopUtilities");
            if (allowed_.custom_location) result.emplace_back("placeUtilities");
        }
        if (!chat_ && allowed_.map_tiles) result.emplace_back("mapTiles");
        if (!chat_ && allowed_.item_npc) {
            result.emplace_back("itemNpc");
            if (allowed_.initial_item_npc) result.emplace_back("initialItemNpc");
        }
        if (!chat_ && allowed_.info_hud) result.emplace_back("infoHud");
        if (!chat_ && allowed_.hud_corners) {
            result.emplace_back("contextCorner");
            result.emplace_back("infoHudCorner");
        }
        if (!chat_ && allowed_.settings) result.emplace_back("settings");
        if (!chat_ && allowed_.write_diary) result.emplace_back("npcDiary");
        if (!chat_ && allowed_.update_npc) result.emplace_back("npcUpdate");
        if (!chat_ && allowed_.wait_here) result.emplace_back("npcWait");
        if (!chat_ && allowed_.follow_player) result.emplace_back("npcFollow");
        if (allowed_.chat) result.emplace_back("chat");
        if (!chat_ && allowed_.initial_chat) result.emplace_back("initialChat");
        // Keep the launcher within the capability limit. Chat publishes its own complete grants.
        if (!chat_ && allowed_.dashboard) {
            if (allowed_.activate) result.emplace_back("npcActivate");
            if (allowed_.deactivate) result.emplace_back("npcDeactivate");
            if (allowed_.portrait) result.emplace_back("npcPortrait");
            if (allowed_.read_profile) result.emplace_back("profileRefresh");
            result.emplace_back("browserHome");
            result.emplace_back("plugins");
            result.emplace_back("serverNarrators");
            result.emplace_back("serverPlayer");
            if (allowed_.background_life) result.emplace_back("lifeDashboard");
            return result;
        }
        if (allowed_.send && allowed_.manual_group) result.emplace_back("manualGroup");
        if (allowed_.narrator) result.emplace_back("narrator");
        if (allowed_.narrator && allowed_.narrator_address) result.emplace_back("narratorAddress");
        if (allowed_.narrator && allowed_.narrator_chorus) result.emplace_back("narratorChorus");
        if (allowed_.suggestions) result.emplace_back("chatSuggest");
        if (allowed_.send) result.emplace_back("send");
        if (allowed_.activate) result.emplace_back("npcActivate");
        if (allowed_.deactivate) result.emplace_back("npcDeactivate");
        if (allowed_.portrait) result.emplace_back("npcPortrait");
        if (allowed_.continue_speaking) result.emplace_back("chatContinue");
        if (allowed_.halt) result.emplace_back("chatHalt");
        if (allowed_.controls) result.emplace_back("controlSet");
        // A shown caption's delete uses the same edit gate as Delete Events (saved_editable).
        if (allowed_.send && allowed_.controls) result.emplace_back("lineDelete");
        if (allowed_.advanced) result.emplace_back("chatAdvanced");
        if (allowed_.read_note) {
            result.emplace_back("standingNoteRead");
            if (allowed_.save_note) result.emplace_back("standingNoteSave");
            if (allowed_.clear_note) result.emplace_back("standingNoteClear");
        }
        if (allowed_.read_profile) {
            result.emplace_back("profileRefresh");
            if (allowed_.assign) result.emplace_back("profileAssign");
            if (allowed_.middle_term) result.emplace_back("middleTerm");
            if (allowed_.roleplay) result.emplace_back("profileRoleplay");
            if (allowed_.bgl) result.emplace_back("bgl");
            if (allowed_.random) result.emplace_back("random");
        }
        return result;
    }

    std::string message(const char* type, Object fields, std::size_t limit = 131072, std::size_t items = 256) const {
        fields.insert(fields.end(), {{"version", 1}, {"type", type}, {"page", page_}, {"token", token_},
            {"generation", std::to_string(opening_.generation.value())}, {"opening", std::to_string(opening_.serial)}});
        try {
            return json::write(std::move(fields), {limit, 8, 131072, items, 32});
        } catch (const json::Error&) { return {}; }
    }

    Event revoke() { return {{}, {close()}, true}; }

    std::string controls_message() const {
        if (!controls_ready_) return {};
        const auto list = [](const std::vector<Option>& options) {
            Array rows;
            for (const auto& option : options)
                rows.emplace_back(Object{{"value", option.value}, {"label", option.label}, {"group", option.group}});
            return rows;
        };
        return message("chatSetControls", {{"mode", controls_.mode}, {"model", controls_.model},
            {"audience", controls_.audience.empty() ? std::string{"normal"} : controls_.audience},
            {"vanillaDialogue", controls_.vanilla_dialogue ? Value{*controls_.vanilla_dialogue} : Value{}},
            {"mood", controls_.mood ? Value{*controls_.mood} : Value{}}, {"customMood", controls_.custom_mood},
            {"hypnosis", controls_.hypnosis ? Value{Object{{"offered", controls_.hypnosis->offered},
                {"reason", controls_.hypnosis->reason}, {"undo", controls_.hypnosis->undo},
                {"undoName", controls_.hypnosis->undo_name}, {"busy", controls_.hypnosis->busy}}} : Value{}},
            {"controlRequest", control_request_}, {"status", controls_.status}, {"pending", controls_.pending},
            {"modes", list(controls_.modes)}, {"models", list(controls_.models)}});
    }

    std::string send_result(Id request, const char* outcome) const {
        return message("chatSendResult", {{"request", request}, {"outcome", outcome}});
    }

    std::string failure(const Bridge::Command& cmd) const {
        if (cmd.request == note_)
            return message("chatSetStandingNote", {{"request", cmd.request}, {"status", "error"}});
        return message("chatSetProfile", {{"request", cmd.request}, {"rid", Id(cmd.row)},
                                          {"state", "error"}, {"writing", false}});
    }

    std::string profile_result(const Bridge::Command& cmd, const Profile& data, Bridge::Profile& grant) const {
        constexpr auto max_id = core::RuntimeGeneration::maximum_wire_value;
        if (!text(data.revision, 256) || data.slots.size() > 256 || data.connectors.size() > 256 ||
            !data.profile.id || data.profile.id > max_id || !text(data.profile.label, 4096)) return {};
        if ((cmd.action == Action::assign && data.profile.id != cmd.profile) ||
            (cmd.action == Action::middle_term && data.middle_term != cmd.enabled) ||
            (cmd.action == Action::random && data.random != cmd.enabled) ||
            (cmd.action == Action::roleplay && (!data.roleplay || *data.roleplay != cmd.roleplay)) ||
            (cmd.action == Action::bgl && data.bgl != cmd.enabled)) return {};
        Array slots, connectors;
        grant.revision = data.revision;
        for (const auto& slot : data.slots) {
            if (!slot.id || slot.id > max_id || !text(slot.label, 4096) ||
                std::ranges::contains(grant.slots, slot.id)) return {};
            grant.slots.push_back(slot.id);
            slots.emplace_back(Object{{"id", slot.id}, {"label", slot.label}});
        }
        for (const auto& item : data.connectors) {
            if (!text(item.role, 4096) || !text(item.label, 4096)) return {};
            connectors.emplace_back(Object{{"role", item.role}, {"label", item.label}});
        }
        Object payload{{"revision", data.revision}, {"locked", data.locked},
            {"profile", Object{{"id", data.profile.id}, {"label", data.profile.label}}},
            {"slots", std::move(slots)}, {"connectors", std::move(connectors)},
            {"middleTerm", Object{{"on", data.middle_term}}}, {"random", Object{{"on", data.random}}}};
        if (data.roleplay) {
            Value roleplay{nullptr};
            if (*data.roleplay) {
                Object fields;
                for (std::size_t i = 0; i < roleplay_keys.size(); ++i) fields.emplace_back(roleplay_keys[i], (**data.roleplay)[i]);
                roleplay = std::move(fields);
            }
            payload.emplace_back("roleplay", std::move(roleplay));
        }
        if (data.bgl) payload.emplace_back("bgl", Object{{"on", *data.bgl}});
        return message("chatSetProfile", {{"request", cmd.request}, {"rid", Id(cmd.row)},
            {"state", "ready"}, {"writing", false}, {"data", std::move(payload)}});
    }

    static constexpr std::array<const char*, 4> roleplay_keys{"personality", "background", "speech", "goals"};

    Bridge bridge_;
    Bridge::Opening opening_{};
    Permissions allowed_{};
    std::optional<voice::Progress> voice_sent_;
    std::optional<utilities::LocationReadback> location_sent_;
    std::optional<utilities::InitializeReadback> initialize_sent_;
    std::optional<utilities::QuestStopReadback> quest_stop_sent_;
    std::optional<utilities::PlaceReadback> place_sent_;
    std::optional<MapTilesState> map_tiles_sent_;
    std::vector<std::string> item_npc_items_;
    mutable std::vector<std::string> offered_interact_actions_;
    std::optional<NarratorView> narrator_sent_;
    Object menu_state_template_;
    Id voice_revision_{}, hud_request_{};
    std::optional<config::HudCorners> hud_displayed_;
    Array group_;
    std::string page_, token_, name_, decision_;
    std::string chat_parent_;
    std::optional<ChatPanel::Recent> displayed_;
    Id last_{}, control_request_{}, send_{}, note_{}, profile_{};
    bool chat_{}, editable_{}, note_ready_{}, controls_ready_{};
    Controls controls_;
};

}  // namespace synth::client
