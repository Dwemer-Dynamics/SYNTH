#pragma once

#include "core/reading_event.hpp"
#include "core/snapshot.hpp"

#include <array>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace synth::core {

// One thing that happened around the player, from the closed context.world_events list. Copied scalars and names only.
enum class WorldEventKind : std::uint8_t {
    crime_witnessed, fast_travel, furniture_used, item_picked_up, container_exchange, downed, mod_event,
    // Small deeds (context.world_events.detail.v1): sent only once the server granted detail_events.
    lock_picked, terminal_hacked, items_crafted, location_cleared,
    // Settlement work and gathering (context.world_events.detail.v2): sent only once the server granted detail_events_v2.
    settlement_built, items_harvested,
    // The player got hooked on a chem or drink (context.world_events.detail.v3): sent only once the server granted
    // detail_events_v3.
    player_addicted,
    // A switch, button or lever the player used (context.world_events.activation.v1): sent only once the server granted
    // activation_events.
    object_activated,
    // A perk the player took, with its rank (context.world_events.perk.v1): sent only once the server granted perk_events.
    player_perk_gained,
    // A survival illness the player came down with (context.world_events.illness.v1): sent only once the server granted
    // illness_events.
    player_illness,
    // A perk magazine the player read for the first time (context.world_events.magazine.v1): sent only once the server
    // granted magazine_events.
    player_magazine_read,
    // A Charisma speech challenge the player passed or failed, with the NPC (context.world_events.speech.v1): sent only
    // once the server granted speech_events.
    player_speech_challenge,
    // A place whose map marker the player discovered (context.world_events.discovery.v1): sent only once the server
    // granted discovery_events.
    location_discovered,
    // A radstorm began or ended where the player stands outdoors (context.world_events.radstorm.v1): sent only once the
    // server granted radstorm_events. Flat only.
    weather_radstorm_started, weather_radstorm_ended,
    // Direct item/caps transfer with an NPC or vendor (barter or confirmed purchase, optional trade: true).
    items_transferred
};
enum class WorldCrimeKind : std::uint8_t { murder, assault, theft, pickpocket };
// How a speech challenge went, as the NPC's reply line was conditioned.
enum class WorldSpeechOutcome : std::uint8_t { succeeded, failed };

[[nodiscard]] constexpr std::string_view world_event_kind_name(WorldEventKind kind) noexcept {
    switch (kind) {
        case WorldEventKind::crime_witnessed: return "crime_witnessed";
        case WorldEventKind::fast_travel: return "fast_travel";
        case WorldEventKind::furniture_used: return "furniture_used";
        case WorldEventKind::item_picked_up: return "item_picked_up";
        case WorldEventKind::container_exchange: return "container_exchange";
        case WorldEventKind::downed: return "downed";
        case WorldEventKind::mod_event: return "mod_event";
        case WorldEventKind::lock_picked: return "lock_picked";
        case WorldEventKind::terminal_hacked: return "terminal_hacked";
        case WorldEventKind::items_crafted: return "items_crafted";
        case WorldEventKind::location_cleared: return "location_cleared";
        case WorldEventKind::settlement_built: return "settlement_built";
        case WorldEventKind::items_harvested: return "items_harvested";
        case WorldEventKind::player_addicted: return "player_addicted";
        case WorldEventKind::object_activated: return "object_activated";
        case WorldEventKind::player_perk_gained: return "player_perk_gained";
        case WorldEventKind::player_illness: return "player_illness";
        case WorldEventKind::player_magazine_read: return "player_magazine_read";
        case WorldEventKind::player_speech_challenge: return "player_speech_challenge";
        case WorldEventKind::location_discovered: return "location_discovered";
        case WorldEventKind::weather_radstorm_started: return "weather_radstorm_started";
        case WorldEventKind::weather_radstorm_ended: return "weather_radstorm_ended";
        case WorldEventKind::items_transferred: return "items_transferred";
    }
    return {};
}

[[nodiscard]] constexpr std::string_view world_speech_outcome_name(WorldSpeechOutcome outcome) noexcept {
    return outcome == WorldSpeechOutcome::succeeded ? "succeeded" : "failed";
}

// The kinds an older server refuses: listed only under context.world_events.detail.v1 and its detail_events grant.
[[nodiscard]] constexpr bool world_event_detail_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::lock_picked || kind == WorldEventKind::terminal_hacked ||
        kind == WorldEventKind::items_crafted || kind == WorldEventKind::location_cleared;
}

// The kinds listed only under context.world_events.detail.v2 and its detail_events_v2 grant.
[[nodiscard]] constexpr bool world_event_detail_v2_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::settlement_built || kind == WorldEventKind::items_harvested;
}

// The kinds listed only under context.world_events.detail.v3 and its detail_events_v3 grant.
[[nodiscard]] constexpr bool world_event_detail_v3_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::player_addicted;
}

// The kinds listed only under context.world_events.activation.v1 and its activation_events grant.
[[nodiscard]] constexpr bool world_event_activation_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::object_activated;
}

// The kinds listed only under context.world_events.perk.v1 and its perk_events grant.
[[nodiscard]] constexpr bool world_event_perk_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::player_perk_gained;
}

// The kinds listed only under context.world_events.illness.v1 and its illness_events grant.
[[nodiscard]] constexpr bool world_event_illness_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::player_illness;
}

// The kinds listed only under context.world_events.magazine.v1 and its magazine_events grant.
[[nodiscard]] constexpr bool world_event_magazine_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::player_magazine_read;
}

// The kinds listed only under context.world_events.speech.v1 and its speech_events grant.
[[nodiscard]] constexpr bool world_event_speech_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::player_speech_challenge;
}

// The kinds listed only under context.world_events.discovery.v1 and its discovery_events grant.
[[nodiscard]] constexpr bool world_event_discovery_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::location_discovered;
}

// The kinds listed only under context.world_events.radstorm.v1 and its radstorm_events grant.
[[nodiscard]] constexpr bool world_event_radstorm_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::weather_radstorm_started || kind == WorldEventKind::weather_radstorm_ended;
}

// The VR detail kinds listed under context.world_events.vr_detail.v1 and its vr_detail_events grant.
[[nodiscard]] constexpr bool world_event_vr_detail_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::lock_picked || kind == WorldEventKind::terminal_hacked ||
        kind == WorldEventKind::items_crafted || kind == WorldEventKind::settlement_built ||
        kind == WorldEventKind::player_perk_gained || kind == WorldEventKind::player_illness ||
        kind == WorldEventKind::player_addicted || kind == WorldEventKind::item_picked_up ||
        kind == WorldEventKind::location_cleared;
}

// The kinds that carry an items list: what one station visit made, one workshop visit built or one gathering picked.
[[nodiscard]] constexpr bool world_event_items_kind(WorldEventKind kind) noexcept {
    return kind == WorldEventKind::items_crafted || kind == WorldEventKind::settlement_built ||
        kind == WorldEventKind::items_harvested;
}

[[nodiscard]] constexpr std::string_view world_crime_name(WorldCrimeKind kind) noexcept {
    switch (kind) {
        case WorldCrimeKind::murder: return "murder";
        case WorldCrimeKind::assault: return "assault";
        case WorldCrimeKind::theft: return "theft";
        case WorldCrimeKind::pickpocket: return "pickpocket";
    }
    return {};
}

inline constexpr std::size_t world_event_capacity = 8;     // events per context
inline constexpr std::size_t world_stack_capacity = 8;     // given or taken stacks per exchange
inline constexpr std::size_t world_witness_capacity = 4;
inline constexpr std::size_t world_pickup_claim_capacity = 64;
inline constexpr SnapshotClock::duration world_pickup_claim_window = std::chrono::seconds{2};
inline constexpr std::uint32_t world_count_limit = 65535;
inline constexpr std::uint32_t world_rank_limit = 255;     // player_perk_gained rank
inline constexpr std::size_t mod_event_id_limit = 32;      // bytes of a mod_event source or name
inline constexpr std::size_t mod_event_text_limit = 400;   // bytes of a mod_event text

// A mod_event source or name: a lowercase ASCII letter, then lowercase letters, digits or underscores.
[[nodiscard]] constexpr bool valid_mod_event_id(std::string_view id) noexcept {
    if (id.empty() || id.size() > mod_event_id_limit || id.front() < 'a' || id.front() > 'z') return false;
    for (const char c : id)
        if (!((c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || c == '_')) return false;
    return true;
}

// The prompt line another mod supplies: bounded UTF-8 with no control characters and not only spaces. The caller
// checks UTF-8 validity; this checks the rest so core stays free of the JSON library.
[[nodiscard]] constexpr bool valid_mod_event_text_bytes(std::string_view text) noexcept {
    if (text.empty() || text.size() > mod_event_text_limit) return false;
    bool visible = false;
    for (const char c : text) {
        const auto byte = static_cast<unsigned char>(c);
        if (byte < 0x20 || byte == 0x7F) return false;
        if (byte != ' ') visible = true;
    }
    return visible;
}

// A named game form as the wire carries it: never 0 or 0xFFFFFFFF, a plain plugin file name, a bounded clean name.
struct WorldForm final {
    std::uint32_t form_id{};
    std::string origin_plugin;
    std::string display_name;

    [[nodiscard]] bool valid() const {
        if (form_id == 0 || form_id == UINT32_MAX) return false;
        if (origin_plugin.empty() || origin_plugin.size() > 255 || origin_plugin.find_first_of("/\\") != std::string::npos) return false;
        if (!origin_plugin.ends_with(".esm") && !origin_plugin.ends_with(".esp") && !origin_plugin.ends_with(".esl")) return false;
        return !display_name.empty() && display_name == bound_reading_title(display_name);
    }
};

struct WorldStack final {
    WorldForm item;
    std::uint32_t count{};
    [[nodiscard]] bool valid() const { return item.valid() && count >= 1 && count <= world_count_limit; }
};

struct WorldEvent final {
    std::uint64_t serial{};
    WorldEventKind kind{};
    std::optional<WorldForm> actor;   // furniture_used, item_picked_up (optional, teammate), container_exchange (the partner), downed, player_speech_challenge
    // furniture_used (the furniture), item_picked_up (the item), lock_picked (the locked thing, optional), terminal_hacked
    // (the terminal, optional), items_crafted (the station, optional), location_cleared (the location), settlement_built
    // (the settlement, optional), player_addicted (the addiction), object_activated (the activator), player_perk_gained
    // (the perk), player_illness (the illness item), player_magazine_read (the magazine's BOOK), location_discovered (the location)
    std::optional<WorldForm> object;
    std::uint32_t count{};            // item_picked_up
    std::uint32_t rank{};             // player_perk_gained: ranks now held in the perk's chain
    std::vector<WorldStack> given, taken;
    std::vector<WorldStack> items;    // items_crafted, settlement_built, items_harvested
    bool truncated{};                 // container_exchange, items_transferred and the items kinds
    std::optional<bool> trade;        // container_exchange and items_transferred only: barter or confirmed purchase
    std::optional<WorldCrimeKind> crime;
    std::optional<WorldSpeechOutcome> outcome;  // player_speech_challenge
    std::vector<WorldForm> witnesses;
    double game_hours{};              // fast_travel
    std::string destination;          // fast_travel, optional
    std::string source, name, text;   // mod_event: the reporting mod, its event name and the prompt line
    SnapshotClock::time_point observed_at{};

    [[nodiscard]] bool valid() const {
        if (serial == 0 || serial > RuntimeGeneration::maximum_wire_value) return false;
        if (actor && !actor->valid()) return false;
        if (object && !object->valid()) return false;
        const auto stacks_valid = [](const std::vector<WorldStack>& stacks) {
            if (stacks.size() > world_stack_capacity) return false;
            for (const auto& stack : stacks) if (!stack.valid()) return false;
            return true;
        };
        if (!stacks_valid(given) || !stacks_valid(taken) || !stacks_valid(items) || witnesses.size() > world_witness_capacity)
            return false;
        for (const auto& witness : witnesses) if (!witness.valid()) return false;
        if (!world_event_items_kind(kind) && !items.empty()) return false;
        const bool no_items = given.empty() && taken.empty() && !truncated;
        const bool no_travel = game_hours == 0 && destination.empty();
        const bool no_mod = source.empty() && name.empty() && text.empty();
        if (kind != WorldEventKind::mod_event && !no_mod) return false;
        if (kind != WorldEventKind::player_perk_gained && rank != 0) return false;
        if ((kind == WorldEventKind::player_speech_challenge) != outcome.has_value()) return false;
        if (trade.has_value() && kind != WorldEventKind::container_exchange && kind != WorldEventKind::items_transferred)
            return false;
        switch (kind) {
            case WorldEventKind::crime_witnessed:
                return crime && !witnesses.empty() && !actor && !object && count == 0 && no_items && no_travel;
            case WorldEventKind::fast_travel:
                return game_hours > 0 && game_hours <= 8760 && destination == bound_reading_title(destination) && !actor && !object &&
                    count == 0 && no_items && !crime && witnesses.empty();
            case WorldEventKind::furniture_used:
                return actor && object && count == 0 && no_items && !crime && witnesses.empty() && no_travel;
            case WorldEventKind::item_picked_up:
                return object && count >= 1 && count <= world_count_limit && no_items && !crime && witnesses.empty() && no_travel;
            case WorldEventKind::container_exchange:
            case WorldEventKind::items_transferred:
                return actor && !object && count == 0 && (!given.empty() || !taken.empty()) && !crime && witnesses.empty() && no_travel;
            case WorldEventKind::downed:
                return actor && !object && count == 0 && no_items && !crime && witnesses.empty() && no_travel;
            case WorldEventKind::mod_event:
                return valid_mod_event_id(source) && valid_mod_event_id(name) && valid_mod_event_text_bytes(text) && !actor &&
                    !object && count == 0 && no_items && !crime && witnesses.empty() && no_travel;
            case WorldEventKind::lock_picked:
            case WorldEventKind::terminal_hacked:
                return !actor && count == 0 && no_items && !crime && witnesses.empty() && no_travel;
            case WorldEventKind::items_crafted:
            case WorldEventKind::settlement_built:
                return !actor && count == 0 && given.empty() && taken.empty() && !items.empty() && !crime && witnesses.empty() &&
                    no_travel;
            case WorldEventKind::items_harvested:
                return !actor && !object && count == 0 && given.empty() && taken.empty() && !items.empty() && !crime &&
                    witnesses.empty() && no_travel;
            case WorldEventKind::location_cleared:
            case WorldEventKind::location_discovered:
            case WorldEventKind::player_addicted:
            case WorldEventKind::object_activated:
            case WorldEventKind::player_illness:
            case WorldEventKind::player_magazine_read:
                return object && !actor && count == 0 && no_items && !crime && witnesses.empty() && no_travel;
            case WorldEventKind::player_perk_gained:
                return object && rank >= 1 && rank <= world_rank_limit && !actor && count == 0 && no_items && !crime &&
                    witnesses.empty() && no_travel;
            case WorldEventKind::player_speech_challenge:
                return actor && !object && count == 0 && no_items && !crime && witnesses.empty() && no_travel;
            case WorldEventKind::weather_radstorm_started:
            case WorldEventKind::weather_radstorm_ended:
                return !actor && !object && count == 0 && no_items && !crime && witnesses.empty() && no_travel;
        }
        return false;
    }
};

// Bounded, thread-safe claim/dedup ring for non-player world pickups. Scripted pickup or handoff actions claim the move
// before invoking the engine so the resulting TESContainerChangedEvent is not re-reported as an autonomous world pickup.
// Different placed references of the same base form still claim separately, even in the same frame.
class WorldPickupClaimRing final {
public:
    explicit WorldPickupClaimRing(SnapshotClock::duration window = world_pickup_claim_window) noexcept
        : window_{window} {}

    // Any thread. Returns true on the first claim for (receiver, base, reference, epoch) inside window.
    [[nodiscard]] bool claim(std::uint32_t receiver, std::uint32_t base, std::uint32_t reference,
                             std::uint64_t epoch, SnapshotClock::time_point now = SnapshotClock::now()) noexcept {
        if (receiver == 0 || base == 0 || reference == 0) return false;
        std::scoped_lock lock{mutex_};
        for (const auto& entry : entries_) {
            if (entry.occupied && entry.receiver == receiver && entry.base == base &&
                entry.reference == reference && entry.epoch == epoch &&
                now >= entry.at && now - entry.at < window_)
                return false;
        }
        entries_[next_] = Entry{receiver, base, reference, epoch, now, true};
        next_ = (next_ + 1) % entries_.size();
        return true;
    }

    void reset() noexcept {
        std::scoped_lock lock{mutex_};
        entries_.fill({});
        next_ = 0;
    }

private:
    struct Entry final {
        std::uint32_t receiver{};
        std::uint32_t base{};
        std::uint32_t reference{};
        std::uint64_t epoch{};
        SnapshotClock::time_point at{};
        bool occupied{};
    };

    SnapshotClock::duration window_;
    std::mutex mutex_;
    std::array<Entry, world_pickup_claim_capacity> entries_{};
    std::size_t next_{};
};

// Closed VR subset of mod_event. No caller-supplied prose is admitted.
struct VrRestOutcome { int signal; std::string_view name, text; };
inline constexpr VrRestOutcome vr_rest_outcomes[]{
    {2, "sleep_completed", "The player finished sleeping."},
    {-1, "sleep_interrupted", "The player's sleep was interrupted."},
    {4, "wait_completed", "The player finished waiting."},
    {-3, "wait_interrupted", "The player's wait was interrupted."}
};

inline bool vr_rest_event(const WorldEvent& event) {
    if (event.kind != WorldEventKind::mod_event || event.source != "synthvr") return false;
    for (const auto& outcome : vr_rest_outcomes)
        if (outcome.name == event.name && outcome.text == event.text) return true;
    return false;
}

// Only the player can be the subject of the two VR subscriptions.
[[nodiscard]] inline bool vr_world_event(const WorldEvent& event) {
    if (!event.object || (event.object->form_id >> 24) == 0xff) return false;
    return event.kind == WorldEventKind::object_activated ||
        (event.kind == WorldEventKind::furniture_used && event.actor && event.actor->form_id == 0x14 &&
            event.actor->origin_plugin == "Fallout4.esm");
}

}  // namespace synth::core
