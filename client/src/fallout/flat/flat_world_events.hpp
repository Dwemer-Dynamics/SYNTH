#pragma once

#include "fallout/commonlib_capture.hpp"
#include "core/world_event.hpp"
#include "fallout/flat/flat_room_rental.hpp"

#include <F4SE/F4SE.h>
#include <RE/B/BarterMenu.h>
#include <RE/B/BSTEvent.h>
#include <RE/T/TESContainerChangedEvent.h>
#include <RE/T/TESFurnitureEvent.h>

#include <array>
#include <atomic>
#include <chrono>
#include <cmath>
#include <cstdint>
#include <map>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::adapters {

using namespace std::literals;

// Flat-only observers for context.world_events. Sinks and hooks copy form IDs or set a flag and return; every engine
// read (names, teammates, detection) happens later in poll() on the game pump. See docs/design/WORLD-EVENTS.md.
//
// - furniture_used: the pinned TESFurnitureEvent source; the player or a teammate sits down or starts using furniture.
// - item_picked_up, container_exchange: the pinned TESContainerChangedEvent source. A pickup is a move from no container
//   into the player ([RpgEvents] PickupMinValue skips low-value stacks, actor omitted) or a confirmed teammate world
//   pickup (optional actor set after teammate() and live inventory confirmation on the game pump, deduped through a
//   64-entry claim ring and excluded during ContainerMenu exchanges); an exchange is a move between the player and a
//   teammate while the container menu is open.
// - downed: the exact 1.11.240 GameScript::BasicEventHandler TESEnterBleedoutEvent slot is a trigger only (its payload
//   layout is not pinned, so it is never read); poll() then looks for the player or a teammate in bleedout.
// - crime_witnessed (off unless [RpgEvents] CrimeEvents=true): the exact 1.11.240 misc-stat crime handlers are triggers only;
//   poll() keeps a crime only when a nearby non-teammate detects the player with line of sight.
// - fast_travel: no engine event exists (docs/design/WORLD-EVENTS.md), so poll() compares two of its own samples. Game
//   time jumped further than the clock explains, outside the sleep/wait menu, and the player now stands outdoors in
//   another cell or worldspace far from the last sample. Sleep and waiting move time, not the player; a load door moves
//   the player, not time.
class FlatWorldEvents final {
public:
    struct DroppedItem final {
        std::uint32_t base_form_id{};
        std::uint32_t reference_form_id{};  // 0 when the drop event named no reference
    };
    struct ContainerChange final {
        std::uint32_t reference_form_id{};
        std::uint32_t base_form_id{};
    };
    struct ObjectContainerEvents final {
        std::vector<DroppedItem> dropped_items;
        std::vector<ContainerChange> container_changes;
    };
    struct Polled final {
        std::vector<core::WorldEvent> events;  // serial left for the session to stamp
        std::vector<DroppedItem> dropped_items;
        std::vector<ContainerChange> container_changes;
    };

    // Idempotent. The event sinks need only the pinned sources; the slot hooks need the exact executable.
    [[nodiscard]] static bool install() {
        if (installed_) return true;
        auto* furniture = RE::TESFurnitureEvent::GetEventSource();
        auto* containers = RE::TESContainerChangedEvent::GetEventSource();
        if (!furniture || !containers) return false;
        furniture->RegisterSink(&furniture_sink_);
        containers->RegisterSink(&container_sink_);
        installed_ = true;
        const auto module = REX::FModule::GetExecutingModule();
        if (module.GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack()) {
            REX::WARN("SYNTH world events: downed and crime observers need Fallout 4 1.11.240");
            return true;
        }
        bleedout_hooked_ = hook(RE::VTABLE::GameScript__BasicEventHandler[28], 0x11937F0, bleedout_original_, bleedout_event);
        if (!bleedout_hooked_) REX::WARN("SYNTH world events: bleedout slot differs; downed events are off");
        REX::INFO("SYNTH world events: furniture and container sinks installed, downed {}", bleedout_hooked_);
        return true;
    }

    // Game thread, only once [RpgEvents] CrimeEvents is on. Each slot is checked before any is written; a mismatch
    // leaves every crime handler untouched.
    static void install_crimes() {
        if (crimes_tried_ || !installed_) return;
        crimes_tried_ = true;
        const auto module = REX::FModule::GetExecutingModule();
        if (module.GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack()) return;
        const std::array<std::pair<REL::ID, std::uintptr_t>, 4> slots{{
            {RE::VTABLE::__MiscStatIncrementer_MurderCrime__Event_[0], 0xC52900},
            {RE::VTABLE::__MiscStatIncrementer_AssaultCrime__Event_[0], 0xC52880},
            {RE::VTABLE::__ItemsStolenToMiscStatHandler[0], 0xC521D0},
            {RE::VTABLE::__ItemsPickpocketedToMiscStatHandler[0], 0xC520A0}}};
        for (const auto& [id, rva] : slots) {
            REL::Relocation<std::uintptr_t> table{id};
            if (reinterpret_cast<std::uintptr_t*>(table.address())[1] != module.GetBaseAddress() + rva) {
                REX::WARN("SYNTH world events: a crime handler slot differs; crime events are off");
                return;
            }
        }
        const std::array<Handler, 4> replacements{murder_event, assault_event, theft_event, pickpocket_event};
        for (std::size_t i = 0; i < slots.size(); ++i)
            (void)hook(slots[i].first, slots[i].second, crime_originals_[i], replacements[i]);
        crimes_hooked_ = true;
        REX::INFO("SYNTH world events: crime handlers installed");
    }
    [[nodiscard]] static bool available() noexcept { return installed_; }

    // Any thread. Returns true on the first claim for this world pickup in the current session epoch.
    // Scripted pickup or handoff actions claim the move before invoking the engine so the resulting
    // TESContainerChangedEvent is not re-reported as an autonomous teammate world pickup.
    [[nodiscard]] static bool claim_pickup(std::uint32_t receiver, std::uint32_t base, std::uint32_t reference,
                                           core::SnapshotClock::time_point now = core::SnapshotClock::now()) noexcept {
        return pickup_claims_.claim(receiver, base, reference, pickup_epoch_.load(std::memory_order_acquire), now);
    }

    // Session retirement or a new save: forget everything observed so nothing crosses a load.
    static void reset() noexcept {
        pickup_epoch_.fetch_add(1, std::memory_order_acq_rel);
        pickup_claims_.reset();
        {
            std::scoped_lock lock{mutex_};
            raw_count_ = 0;
        }
        last_dropped_ = dropped_.load(std::memory_order_relaxed);
        bleedout_pending_.store(false, std::memory_order_release);
        for (auto& crime : crime_pending_) crime.store(false, std::memory_order_release);
        exchange_ = {};
        barter_ = {};
        recent_.clear();
        menu_open_ = false;
        barter_menu_open_ = false;
        travel_.reset();
    }

    // Game pump only: drain player container-change & drop events without emitting world events (when world_events is off).
    [[nodiscard]] static ObjectContainerEvents take_object_container_events() {
        ObjectContainerEvents out;
        if (!installed_) return out;
        std::array<Raw, raw_capacity> raw{};
        std::size_t count = 0;
        std::uint64_t current_epoch = 0;
        {
            std::unique_lock lock{mutex_, std::try_to_lock};
            if (lock.owns_lock()) {
                current_epoch = pickup_epoch_.load(std::memory_order_acquire);
                count = raw_count_;
                std::copy_n(raw_.begin(), count, raw.begin());
                raw_count_ = 0;
            }
        }
        for (std::size_t i = 0; i < count; ++i) {
            const auto& entry = raw[i];
            if (entry.epoch != current_epoch || entry.kind != RawKind::container) continue;
            if (entry.from == 0x14 || entry.to == 0x14 || entry.reference != 0)
                out.container_changes.push_back({entry.reference, entry.base});
            if (entry.from == 0x14 && entry.to == 0) out.dropped_items.push_back({entry.base, entry.reference});
        }
        return out;
    }

    // Backward-compatible wrapper draining player drop events only.
    [[nodiscard]] static std::vector<DroppedItem> take_dropped_items() {
        return take_object_container_events().dropped_items;
    }

    // Game pump only. Every engine lookup happens here; the result is copied and bounded.
    [[nodiscard]] static Polled poll(core::SnapshotClock::time_point now, bool crimes, std::uint32_t min_value) {
        Polled result;
        if (!installed_) return result;
        auto* ui = RE::UI::GetSingleton();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!ui || !player) return result;
        std::array<Raw, raw_capacity> raw{};
        std::size_t count = 0;
        std::uint64_t current_epoch = 0;
        {
            std::unique_lock lock{mutex_, std::try_to_lock};
            if (lock.owns_lock()) {
                current_epoch = pickup_epoch_.load(std::memory_order_acquire);
                count = raw_count_;
                std::copy_n(raw_.begin(), count, raw.begin());
                raw_count_ = 0;
            }
        }
        const bool container_menu = ui->GetMenuOpen("ContainerMenu"sv);
        const bool barter_menu = ui->GetMenuOpen("BarterMenu"sv);
        if (barter_menu) {
            if (!barter_menu_open_) barter_ = {};
            if (const auto menu = ui->GetMenu<RE::BarterMenu>()) {
                if (const auto vendor = menu->vendorActor.get()) barter_.merchant = vendor->GetFormID();
                if (const auto chest = menu->vendorChestRef.get()) barter_.vendor_chest = chest->GetFormID();
            }
        }
        // A move between the player and a teammate counts only while the container menu is (or just was) open,
        // so items handed over by scripts or by SYNTH's own actions are not reported as the player's exchange.
        const bool exchange_window = container_menu || menu_open_;
        const bool barter_window = barter_menu || barter_menu_open_;
        const auto current_dropped = dropped_.load(std::memory_order_relaxed);
        if (current_dropped != last_dropped_) {
            last_dropped_ = current_dropped;
            if (barter_window) barter_.truncated = true;
        }
        std::map<std::uint32_t, std::uint64_t> pickups;
        std::map<std::pair<std::uint32_t, std::uint32_t>, std::uint64_t> teammate_pickups;
        for (std::size_t i = 0; i < count; ++i) {
            const auto& entry = raw[i];
            if (entry.epoch != current_epoch) continue;
            if (entry.kind == RawKind::container &&
                (entry.from == 0x14 || entry.to == 0x14 || entry.reference != 0) &&
                result.container_changes.size() < raw_capacity) {
                result.container_changes.push_back({entry.reference, entry.base});
            }
            if (entry.kind == RawKind::furniture) {
                furniture_used(entry, now, result.events);
            } else if (barter_window && (entry.from == 0x14 || entry.to == 0x14)) {
                note_barter(entry);
            } else if (entry.from == 0 && entry.to == 0x14 && entry.reference != 0) {
                pickups[entry.base] += entry.count;
            } else if (entry.from == 0x14 && entry.to == 0) {
                if (result.dropped_items.size() < raw_capacity)
                    result.dropped_items.push_back({entry.base, entry.reference});
            } else if (exchange_window && (entry.from == 0x14 || entry.to == 0x14)) {
                note_exchange(entry);
            } else if (!exchange_window && entry.from == 0 && entry.to != 0 && entry.to != 0x14 && entry.reference != 0) {
                teammate_pickups[{entry.to, entry.base}] += entry.count;
            }
        }
        for (const auto& [base, picked] : pickups) item_picked_up(base, picked, min_value, now, result.events);
        for (const auto& [who_what, picked] : teammate_pickups)
            teammate_item_picked_up(who_what.first, who_what.second, picked, now, result.events);
        if (!container_menu && exchange_.partner != 0) finish_exchange(now, result.events);
        if (!barter_menu && barter_.merchant != 0) finish_barter(now, result.events);
        menu_open_ = container_menu;
        barter_menu_open_ = barter_menu;
        if (bleedout_pending_.exchange(false, std::memory_order_acq_rel)) downed(*player, now, result.events);
        for (std::size_t kind = 0; kind < crime_pending_.size(); ++kind)
            if (crime_pending_[kind].exchange(false, std::memory_order_acq_rel) && crimes)
                crime_witnessed(*player, static_cast<core::WorldCrimeKind>(kind), now, result.events);
        fast_travel(*ui, *player, now, result.events);
        if (result.events.size() > core::world_event_capacity) result.events.resize(core::world_event_capacity);
        return result;
    }

private:
    using Handler = RE::BSEventNotifyControl (*)(void*, const void*, void*);
    enum class RawKind : std::uint8_t { furniture, container };
    struct Raw final {
        RawKind kind{};
        std::uint32_t from{}, to{}, base{}, reference{};  // furniture: from = actor, base = furniture reference
        std::uint32_t count{};
        std::uint64_t epoch{};
    };
    struct Exchange final {
        std::uint32_t partner{};
        std::map<std::uint32_t, std::uint32_t> given, taken;
    };
    struct BarterMove final {
        std::uint32_t other{};
        std::uint32_t base{};
        std::uint32_t count{};
        bool give{};
    };
    struct BarterExchange final {
        std::uint32_t merchant{};
        std::uint32_t vendor_chest{};
        std::vector<BarterMove> moves;
        bool truncated{};
    };
    static constexpr std::size_t max_barter_moves = 512;
    static constexpr std::uint32_t caps_form_id = 0x0000000FU;
    static constexpr std::size_t raw_capacity = 512;
    static constexpr auto repeat_window = 60s;
    static constexpr auto pickup_window = 30s;
    static constexpr double witness_distance = 2048.0;
    static constexpr double travel_min_hours = 0.1;
    static constexpr double travel_min_distance = 8192.0;
    struct TravelSample final {
        double hours{};
        std::uint32_t cell{}, worldspace{};
        RE::NiPoint3 position{};
        core::SnapshotClock::time_point at{};
    };

    // Writes our observer into one exact slot, only when that slot still holds the expected original handler.
    static bool hook(REL::ID id, std::uintptr_t original_rva, Handler& original, Handler replacement) {
        const auto module = REX::FModule::GetExecutingModule();
        REL::Relocation<std::uintptr_t> table{id};
        const auto entry = reinterpret_cast<std::uintptr_t*>(table.address())[1];
        if (entry != module.GetBaseAddress() + original_rva) return false;
        original = reinterpret_cast<Handler>(entry);
        table.write_vfunc(1, replacement);
        return true;
    }

    static void record(const Raw& entry) noexcept {
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock() || raw_count_ == raw_capacity) {
            dropped_.fetch_add(1, std::memory_order_relaxed);
            return;
        }
        raw_[raw_count_++] = entry;
    }

    class FurnitureSink final : public RE::BSTEventSink<RE::TESFurnitureEvent> {
    public:
        RE::BSEventNotifyControl ProcessEvent(const RE::TESFurnitureEvent& event, RE::BSTEventSource<RE::TESFurnitureEvent>*) override {
            // kEnter is zero, so the enum-set test cannot tell it apart; compare the value.
            if (event.type.underlying() == 0 && event.actor && event.targetFurniture)
                record({RawKind::furniture, event.actor->GetFormID(), 0, event.targetFurniture->GetFormID(), 0, 0,
                    pickup_epoch_.load(std::memory_order_acquire)});
            return RE::BSEventNotifyControl::kContinue;
        }
    };
    class ContainerSink final : public RE::BSTEventSink<RE::TESContainerChangedEvent> {
    public:
        RE::BSEventNotifyControl ProcessEvent(const RE::TESContainerChangedEvent& event, RE::BSTEventSource<RE::TESContainerChangedEvent>*) override {
            if (event.baseObjectFormID == 0xF && (event.newContainerFormID == 0x14 || event.oldContainerFormID == 0x14))
                FlatRoomRental::caps(event.oldContainerFormID, event.newContainerFormID, static_cast<std::int32_t>(event.itemCount));
            if (event.itemCount > 0 && event.baseObjectFormID != 0) {
                const bool player_move = event.newContainerFormID == 0x14 || event.oldContainerFormID == 0x14;
                const bool npc_world_pickup = event.oldContainerFormID == 0 && event.newContainerFormID != 0 &&
                    event.newContainerFormID != 0x14 && event.referenceFormID != 0;
                const auto epoch = pickup_epoch_.load(std::memory_order_acquire);
                if (player_move ||
                    (npc_world_pickup && pickup_claims_.claim(event.newContainerFormID, event.baseObjectFormID, event.referenceFormID, epoch)))
                    record({RawKind::container, event.oldContainerFormID, event.newContainerFormID, event.baseObjectFormID,
                        event.referenceFormID, static_cast<std::uint32_t>(event.itemCount), epoch});
            }
            return RE::BSEventNotifyControl::kContinue;
        }
    };

    // Trigger-only hooks: forward unchanged, then set a flag. No payload, allocation or lock.
    static RE::BSEventNotifyControl bleedout_event(void* self, const void* event, void* source) {
        const auto result = bleedout_original_(self, event, source);
        bleedout_pending_.store(true, std::memory_order_release);
        return result;
    }
    template <std::size_t Kind>
    static RE::BSEventNotifyControl crime_event(void* self, const void* event, void* source) {
        const auto result = crime_originals_[Kind](self, event, source);
        crime_pending_[Kind].store(true, std::memory_order_release);
        return result;
    }
    static RE::BSEventNotifyControl murder_event(void* s, const void* e, void* o) { return crime_event<0>(s, e, o); }
    static RE::BSEventNotifyControl assault_event(void* s, const void* e, void* o) { return crime_event<1>(s, e, o); }
    static RE::BSEventNotifyControl theft_event(void* s, const void* e, void* o) { return crime_event<2>(s, e, o); }
    static RE::BSEventNotifyControl pickpocket_event(void* s, const void* e, void* o) { return crime_event<3>(s, e, o); }

    // A name the wire accepts, or nothing.
    static std::optional<core::WorldForm> named(const RE::TESForm& form, std::string_view name) {
        core::WorldForm value{form.GetFormID(), commonlib::origin_plugin(form), core::bound_reading_title(name)};
        if (value.origin_plugin.empty() && value.form_id == 0x14) value.origin_plugin = "Fallout4.esm";
        if (!value.valid()) return std::nullopt;
        return value;
    }
    static std::optional<core::WorldForm> actor_form(RE::Actor& actor) {
        return named(actor, commonlib::bounded_label(actor.GetDisplayFullName()));
    }
    static std::optional<core::WorldForm> item_form(std::uint32_t base_id) {
        auto* base = RE::TESForm::GetFormByID(base_id);
        if (!base) return std::nullopt;
        return named(*base, RE::TESFullName::GetFullName(*base));
    }
    static bool teammate(const RE::Actor& actor) noexcept {
        return (actor.niFlags.flags & (1u << 26)) != 0;  // the pinned IsPlayerTeammate bit the capture also reads
    }
    // True when the same key was not reported inside the window; then remembers it.
    static bool fresh(const std::string& key, core::SnapshotClock::time_point now, core::SnapshotClock::duration window) {
        if (recent_.size() > 128) recent_.clear();
        auto& at = recent_[key];
        if (at != core::SnapshotClock::time_point{} && now >= at && now - at < window) return false;
        at = now;
        return true;
    }
    static core::WorldEvent base_event(core::WorldEventKind kind, core::SnapshotClock::time_point now) {
        core::WorldEvent event;
        event.kind = kind;
        event.observed_at = now;
        return event;
    }
    // Keeps an event only when it passes the wire contract with a placeholder serial.
    static void keep(core::WorldEvent event, std::vector<core::WorldEvent>& out) {
        event.serial = 1;
        if (!event.valid()) return;
        event.serial = 0;
        out.push_back(std::move(event));
    }

    static void furniture_used(const Raw& entry, core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(entry.from);
        auto* furniture = RE::TESForm::GetFormByID<RE::TESObjectREFR>(entry.base);
        if (!actor || !furniture || (actor->GetFormID() != 0x14 && !teammate(*actor))) return;
        const auto* base = furniture->GetObjectReference();
        if (!base) return;
        auto who = actor_form(*actor);
        auto what = named(*base, RE::TESFullName::GetFullName(*base));
        if (!who || !what || !fresh("furniture:" + std::to_string(entry.from) + ":" + std::to_string(base->GetFormID()), now, repeat_window))
            return;
        auto event = base_event(core::WorldEventKind::furniture_used, now);
        event.actor = std::move(who);
        event.object = std::move(what);
        keep(std::move(event), out);
    }

    // A priced stack worth less than min_value is junk and stays unreported. Keys, notes, zero-value items (quest
    // items, and forms whose no-value sentinel reads back as 0) and stacks whose value cannot be read are always kept.
    static void item_picked_up(std::uint32_t base, std::uint64_t count, std::uint32_t min_value,
                               core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        if (count == 0) return;
        if (min_value > 0) {
            auto* object = RE::TESForm::GetFormByID<RE::TESBoundObject>(base);
            if (object && !object->Is(RE::ENUM_FORM_ID::kKEYM) && !object->Is(RE::ENUM_FORM_ID::kNOTE)) {
                const auto statistics = commonlib::inventory_statistics(*object, nullptr);
                if (statistics && statistics->value > 0 &&
                    static_cast<std::uint64_t>(statistics->value) * count < min_value)
                    return;
            }
        }
        auto item = item_form(base);
        if (!item || !fresh("pickup:" + std::to_string(base), now, pickup_window)) return;
        auto event = base_event(core::WorldEventKind::item_picked_up, now);
        event.object = std::move(item);
        event.count = static_cast<std::uint32_t>(std::min<std::uint64_t>(count, core::world_count_limit));
        keep(std::move(event), out);
    }

    // Nonblocking read of the teammate's live inventory list without initializing inventory or resolving a consumed
    // reference. Returns nullopt when the list is absent, contended or malformed.
    static std::optional<std::uint64_t> inventory_count(RE::Actor& actor, const RE::TESBoundObject& object,
                                                        std::uint64_t required) noexcept {
        if (!actor.inventoryList) return std::nullopt;
        const commonlib::TryReadLock lock{actor.inventoryList->rwLock};
        if (!lock.owns_lock()) return std::nullopt;
        std::uint64_t total{};
        std::size_t inspected{};
        for (const auto& entry : actor.inventoryList->data) {
            if (inspected++ == commonlib::maximum_inventory_entries) break;
            if (entry.object != &object || !entry.stackData) continue;
            std::size_t stacks{};
            auto stack = entry.stackData;
            for (; stack != nullptr && stacks < 64; stack = stack->nextStack, ++stacks) {
                const auto count = stack->GetCount();
                if (count == 0 || count > 2147483647U) continue;
                total += count;
                if (total >= required) return total;
            }
            if (stack != nullptr) return std::nullopt;
        }
        return total;
    }

    static void teammate_item_picked_up(std::uint32_t receiver, std::uint32_t base, std::uint64_t count,
                                        core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        if (receiver == 0 || receiver == 0x14 || base == 0 || count == 0) return;
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(receiver);
        if (!actor || actor->GetFormID() == 0x14 || actor->IsDeleted() || actor->IsDisabled() || actor->IsDead(false) ||
            !teammate(*actor))
            return;
        auto* object = RE::TESForm::GetFormByID<RE::TESBoundObject>(base);
        if (!object) return;
        const auto held = inventory_count(*actor, *object, count);
        if (!held || *held < count) return;
        auto who = actor_form(*actor);
        auto item = named(*object, RE::TESFullName::GetFullName(*object));
        if (!who || !item || !fresh("pickup:" + std::to_string(receiver) + ":" + std::to_string(base), now, pickup_window))
            return;
        auto event = base_event(core::WorldEventKind::item_picked_up, now);
        event.actor = std::move(who);
        event.object = std::move(item);
        event.count = static_cast<std::uint32_t>(std::min<std::uint64_t>(count, core::world_count_limit));
        keep(std::move(event), out);
    }

    static void note_exchange(const Raw& entry) {
        const bool give = entry.from == 0x14;
        const auto partner = give ? entry.to : entry.from;
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(partner);
        if (!actor || !teammate(*actor)) return;
        if (exchange_.partner != 0 && exchange_.partner != partner) exchange_ = {};
        exchange_.partner = partner;
        auto& side = give ? exchange_.given : exchange_.taken;
        side[entry.base] += entry.count;
    }

    static void finish_exchange(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto done = std::exchange(exchange_, {});
        auto* actor = RE::TESForm::GetFormByID<RE::Actor>(done.partner);
        if (!actor) return;
        auto event = base_event(core::WorldEventKind::container_exchange, now);
        event.actor = actor_form(*actor);
        const auto stacks = [&](const std::map<std::uint32_t, std::uint32_t>& moves, std::vector<core::WorldStack>& list) {
            for (const auto& [base, moved] : moves) {
                auto item = item_form(base);
                if (!item) continue;
                if (list.size() == core::world_stack_capacity) { event.truncated = true; continue; }
                list.push_back({std::move(*item), std::min(moved, core::world_count_limit)});
            }
        };
        stacks(done.given, event.given);
        stacks(done.taken, event.taken);
        keep(std::move(event), out);
    }

    static void note_barter(const Raw& entry) {
        const bool give = entry.from == 0x14;
        const auto other = give ? entry.to : entry.from;
        if (other == 0 || entry.base == 0 || entry.count == 0) return;
        if (barter_.moves.size() >= max_barter_moves) {
            barter_.truncated = true;
            return;
        }
        barter_.moves.push_back(BarterMove{other, entry.base, entry.count, give});
    }

    static void finish_barter(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto done = std::exchange(barter_, {});
        if (done.moves.empty()) return;
        auto* merchant = RE::TESForm::GetFormByID<RE::Actor>(done.merchant);
        if (!merchant || merchant->IsDeleted() || merchant->IsDisabled() || merchant->IsDead(false)) return;
        std::uint32_t faction_chest = done.vendor_chest;
        if (faction_chest == 0 && merchant->vendorFaction && merchant->vendorFaction->vendorData.merchantContainer) {
            faction_chest = merchant->vendorFaction->vendorData.merchantContainer->GetFormID();
        }
        std::map<std::uint32_t, std::uint32_t> sold, bought;
        std::int64_t net_caps_paid{};
        for (const auto& move : done.moves) {
            if (move.other != done.merchant && (faction_chest == 0 || move.other != faction_chest)) continue;
            if (move.base == caps_form_id) {
                net_caps_paid += move.give ? static_cast<std::int64_t>(move.count)
                                           : -static_cast<std::int64_t>(move.count);
            } else {
                auto& bucket = move.give ? sold : bought;
                bucket[move.base] += move.count;
            }
        }
        if (sold.empty() && bought.empty() && net_caps_paid == 0) return;
        auto event = base_event(core::WorldEventKind::items_transferred, now);
        event.actor = actor_form(*merchant);
        event.trade = true;
        event.truncated = done.truncated;
        const auto append_stacks = [&](const std::map<std::uint32_t, std::uint32_t>& moves, std::vector<core::WorldStack>& list) {
            for (const auto& [base, moved] : moves) {
                auto item = item_form(base);
                if (!item) continue;
                if (list.size() == core::world_stack_capacity) { event.truncated = true; continue; }
                list.push_back({std::move(*item), std::min(moved, core::world_count_limit)});
            }
        };
        append_stacks(sold, event.given);
        append_stacks(bought, event.taken);
        if (net_caps_paid != 0) {
            if (auto caps = item_form(caps_form_id)) {
                auto& side = net_caps_paid > 0 ? event.given : event.taken;
                const auto magnitude = static_cast<std::uint32_t>(std::min<std::int64_t>(
                    net_caps_paid > 0 ? net_caps_paid : -net_caps_paid, core::world_count_limit));
                if (side.size() < core::world_stack_capacity) {
                    side.push_back({std::move(*caps), magnitude});
                } else {
                    event.truncated = true;
                }
            }
        }
        keep(std::move(event), out);
    }

    // The player or a teammate who is now down. The hook says only that someone entered bleedout.
    static void downed(RE::PlayerCharacter& player, core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        const auto down = [](const RE::Actor& actor) {
            const auto state = commonlib::life_state(actor);
            return state == "bleedout" || state == "essential_down";
        };
        const auto report = [&](RE::Actor& actor) {
            if (!down(actor) || !fresh("downed:" + std::to_string(actor.GetFormID()), now, repeat_window)) return;
            auto event = base_event(core::WorldEventKind::downed, now);
            event.actor = actor_form(actor);
            keep(std::move(event), out);
        };
        report(player);
        auto* lists = RE::ProcessLists::GetSingleton();
        if (!lists) return;
        std::size_t inspected = 0;
        for (const auto& handle : lists->highActorHandles) {
            if (++inspected > 64) break;
            const auto actor = handle.get();
            if (actor && actor.get() != &player && teammate(*actor) && !actor->IsDeleted() && !actor->IsDisabled()) report(*actor);
        }
    }

    // A crime the game just counted, kept only when a nearby non-teammate sees the player.
    static void crime_witnessed(RE::PlayerCharacter& player, core::WorldCrimeKind kind, core::SnapshotClock::time_point now,
                                std::vector<core::WorldEvent>& out) {
        auto* lists = RE::ProcessLists::GetSingleton();
        if (!lists || !fresh("crime:" + std::string{core::world_crime_name(kind)}, now, pickup_window)) return;
        auto event = base_event(core::WorldEventKind::crime_witnessed, now);
        event.crime = kind;
        const auto origin = player.GetPosition();
        std::size_t inspected = 0;
        for (const auto& handle : lists->highActorHandles) {
            if (++inspected > 64 || event.witnesses.size() == core::world_witness_capacity) break;
            const auto actor = handle.get();
            if (!actor || actor.get() == &player || teammate(*actor) || actor->IsDead(false) || actor->IsDisabled() ||
                actor->IsDeleted() || !actor->Get3D()) continue;
            const auto position = actor->GetPosition();
            const auto dx = position.x - origin.x, dy = position.y - origin.y, dz = position.z - origin.z;
            const auto distance = std::sqrt(dx * dx + dy * dy + dz * dz);
            if (!std::isfinite(distance) || distance > witness_distance) continue;
            RE::DetectionData detection{};
            actor->CalculateDetectionFormula(&player, &detection);
            if (!detection.LOS || detection.detectionLevel.visualLevel <= 0) continue;
            if (auto witness = actor_form(*actor)) event.witnesses.push_back(std::move(*witness));
        }
        keep(std::move(event), out);
    }

    // See the class comment. Each poll replaces the sample; only a jump between two samples can report a trip.
    static void fast_travel(const RE::UI& ui, RE::PlayerCharacter& player, core::SnapshotClock::time_point now,
                            std::vector<core::WorldEvent>& out) {
        const auto* calendar = RE::Calendar::GetSingleton();
        auto* cell = player.GetParentCell();
        if (!calendar || !cell || ui.GetMenuOpen("LoadingMenu"sv)) return;
        const auto hours = static_cast<double>(calendar->GetHoursPassed());
        if (!std::isfinite(hours)) return;
        const auto* space = cell->IsInterior() ? nullptr : cell->worldSpace;
        const auto position = player.GetPosition();
        const auto last = std::exchange(travel_, TravelSample{hours, cell->GetFormID(), space ? space->GetFormID() : 0u, position, now});
        if (!last || !space || ui.GetMenuOpen("SleepWaitMenu"sv) || now < last->at) return;
        const auto scale = calendar->timeScale ? static_cast<double>(calendar->timeScale->GetValue()) : 20.0;
        const auto clock = std::chrono::duration<double>(now - last->at).count() * (std::isfinite(scale) ? std::max(scale, 0.0) : 20.0) / 3600.0;
        const auto jumped = hours - last->hours - clock;
        if (!std::isfinite(jumped) || jumped < travel_min_hours || jumped > 8760.0 || last->cell == cell->GetFormID()) return;
        const auto dx = position.x - last->position.x, dy = position.y - last->position.y;
        if (last->worldspace == space->GetFormID() && std::sqrt(dx * dx + dy * dy) < travel_min_distance) return;
        auto event = base_event(core::WorldEventKind::fast_travel, now);
        event.game_hours = std::round(jumped * 10.0) / 10.0;
        if (event.game_hours < travel_min_hours) event.game_hours = travel_min_hours;
        if (const auto* location = player.GetCurrentLocation())
            event.destination = core::bound_reading_title(commonlib::bounded_label(location->GetFullName()));
        keep(std::move(event), out);
    }

    static inline FurnitureSink furniture_sink_;
    static inline ContainerSink container_sink_;
    static inline std::atomic_bool installed_{};
    static inline bool bleedout_hooked_{}, crimes_hooked_{}, crimes_tried_{};
    static inline Handler bleedout_original_{};
    static inline std::array<Handler, 4> crime_originals_{};
    static inline std::atomic_bool bleedout_pending_{};
    static inline std::array<std::atomic_bool, 4> crime_pending_{};
    static inline std::atomic_uint64_t pickup_epoch_{1};
    static inline core::WorldPickupClaimRing pickup_claims_{};
    static inline std::mutex mutex_;
    static inline std::array<Raw, raw_capacity> raw_{};
    static inline std::size_t raw_count_{};
    static inline std::atomic_uint64_t dropped_{};
    static inline std::uint64_t last_dropped_{};
    static inline Exchange exchange_{};
    static inline BarterExchange barter_{};
    static inline std::map<std::string, core::SnapshotClock::time_point> recent_;
    static inline bool menu_open_{};
    static inline bool barter_menu_open_{};
    static inline std::optional<TravelSample> travel_{};
};

}  // namespace synth::adapters
