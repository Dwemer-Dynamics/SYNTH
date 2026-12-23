#include "fallout/vr/VrDetailEvents.h"
#include "fallout/commonlib_capture.hpp"
#include "core/vr_native_context.hpp"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <bit>
#include <utility>

namespace synth::adapters {

void VrDetailEvents::check_mappings() {
    const REL::Offset2ID mappings{};
    // Verified VR Address Library v1.14.0 IDs:
    // 1368313 Actor::GetPerkRank, 711558 TESDataHandler::GetSingleton, 594991 LocksPicked::GetEventSource,
    // 425579 TerminalHacked::GetEventSource, 1320496 ItemCrafted::RegisterSink, 1054567 ItemCrafted::UnregisterSink,
    // 849008 Workshop::RegisterForItemPlaced, 1135470 TESObjectREFR::GetCurrentLocation,
    // 1444952 Calendar::GetSingleton, 242538 TESContainerChangedEvent::GetEventSource,
    // 885783 TESValueForm::GetFormValue, plus player (303410), UI & menu map lock (548587, 578487),
    // form map & lock (422985, 691815, 1573164), plugin getter (1376557), TESFullName sparse map (226372),
    // pointer handle smart-pointer (967277), and BSStringPool (507142, 1204430).
    constexpr std::array<std::uint64_t, 22> ids{
        1368313u, 711558u, 594991u, 425579u, 1320496u, 1054567u, 849008u, 1135470u,
        1444952u, 242538u, 885783u,
        303410u, 548587u, 578487u, 422985u, 691815u, 1573164u, 1376557u, 226372u,
        967277u, 507142u, 1204430u};
    const bool ok = std::ranges::all_of(ids, [&](std::uint64_t id) {
        return std::ranges::any_of(mappings, [id](const auto& entry) { return entry.id == id && entry.offset != 0; });
    });
    mapped_.store(ok, std::memory_order_release);
}

bool VrDetailEvents::install() {
    if (checked_) return installed_;
    checked_ = true;
    if (!mapped()) {
        core::vr_native_context::detail_events.store(false, std::memory_order_release);
        return false;
    }
    auto* locks = RE::LocksPicked::GetEventSource();
    auto* terminals = RE::TerminalHacked::GetEventSource();
    auto* containers = RE::TESContainerChangedEvent::GetEventSource();
    if (!locks || !terminals || !containers) {
        core::vr_native_context::detail_events.store(false, std::memory_order_release);
        return false;
    }
    locks->RegisterSink(&lock_sink_);
    terminals->RegisterSink(&terminal_sink_);
    containers->RegisterSink(&container_sink_);
    RE::ItemCrafted::RegisterSink(&craft_sink_);
    RE::Workshop::RegisterForItemPlaced(&placed_sink_);
    installed_ = true;
    core::vr_native_context::detail_events.store(true, std::memory_order_release);
    spdlog::info("SYNTHVR detail events: lock, terminal, crafting, workshop, perk, affliction and pickup observers installed");
    return true;
}

void VrDetailEvents::reset() noexcept {
    {
        std::scoped_lock lock{mutex_};
        raw_count_ = 0;
    }
    craft_ = {};
    build_ = {};
    workshop_open_ = false;
    perk_baseline_.clear();
    perk_pending_.clear();
    perk_settled_ = false;
    perk_have_baseline_ = false;
    level_up_open_ = false;
    affliction_settled_ = false;
    affliction_have_baseline_ = false;
    affliction_next_poll_ = {};
    active_affliction_effects_.clear();
    addicted_hours_.clear();
    ill_hours_.clear();
    recent_pickups_.clear();
}

void VrDetailEvents::record(const Raw& entry) noexcept {
    std::unique_lock lock{mutex_, std::try_to_lock};
    if (!lock.owns_lock() || raw_count_ == raw_capacity) return;
    raw_[raw_count_++] = entry;
}

RE::BSEventNotifyControl VrDetailEvents::LockSink::ProcessEvent(
    const RE::LocksPicked::Event&, RE::BSTEventSource<RE::LocksPicked::Event>*) {
    owner_.record({RawKind::lock});
    return RE::BSEventNotifyControl::kContinue;
}

RE::BSEventNotifyControl VrDetailEvents::TerminalSink::ProcessEvent(
    const RE::TerminalHacked::Event& event, RE::BSTEventSource<RE::TerminalHacked::Event>*) {
    owner_.record({RawKind::terminal, 0, 0, event.terminal});
    return RE::BSEventNotifyControl::kContinue;
}

RE::BSEventNotifyControl VrDetailEvents::CraftSink::ProcessEvent(
    const RE::ItemCrafted::Event& event, RE::BSTEventSource<RE::ItemCrafted::Event>*) {
    if (event.workbench && event.recipe)
        owner_.record({RawKind::crafted, event.workbench->GetFormID(), event.recipe->GetFormID()});
    return RE::BSEventNotifyControl::kContinue;
}

RE::BSEventNotifyControl VrDetailEvents::PlacedSink::ProcessEvent(
    const RE::Workshop::ItemPlacedEvent& event, RE::BSTEventSource<RE::Workshop::ItemPlacedEvent>*) {
    const auto* base = event.placedItem ? event.placedItem->GetObjectReference() : nullptr;
    if (event.workshop && base)
        owner_.record({RawKind::placed, event.workshop->GetFormID(), base->GetFormID()});
    return RE::BSEventNotifyControl::kContinue;
}

RE::BSEventNotifyControl VrDetailEvents::ContainerSink::ProcessEvent(
    const RE::TESContainerChangedEvent& event, RE::BSTEventSource<RE::TESContainerChangedEvent>*) {
    if (event.itemCount > 0 && event.baseObjectFormID != 0 && event.oldContainerFormID == 0 &&
        event.newContainerFormID == 0x14u && event.referenceFormID != 0) {
        owner_.record({RawKind::pickup, event.baseObjectFormID, static_cast<std::uint32_t>(event.itemCount)});
    }
    return RE::BSEventNotifyControl::kContinue;
}

void VrDetailEvents::poll(Clock::time_point now, std::vector<core::WorldEvent>& out, std::uint32_t pickup_min_value) {
    auto* ui = RE::UI::GetSingleton();
    auto* player = RE::PlayerCharacter::GetSingleton();
    if (!installed_ || !ui || !player) return;
    std::array<Raw, raw_capacity> raw{};
    std::size_t count = 0;
    {
        std::unique_lock lock{mutex_, std::try_to_lock};
        if (!lock.owns_lock()) return;
        count = raw_count_;
        std::copy_n(raw_.begin(), count, raw.begin());
        raw_count_ = 0;
    }
    const bool workshop_open = ui->GetMenuOpen(RE::BSFixedString{"WorkshopMenu"});
    const bool building = workshop_open || workshop_open_;
    workshop_open_ = workshop_open;
    std::map<std::uint32_t, std::uint64_t> pickups;

    for (std::size_t i = 0; i < count; ++i) {
        const auto& entry = raw[i];
        switch (entry.kind) {
            case RawKind::lock:
                keep(base_event(core::WorldEventKind::lock_picked, now), out);
                break;
            case RawKind::terminal: {
                auto event = base_event(core::WorldEventKind::terminal_hacked, now);
                if (const auto terminal = entry.terminal.get()) {
                    if (const auto* base = terminal->GetObjectReference())
                        event.object = named(*base, RE::TESFullName::GetFullName(*base, true));
                }
                keep(std::move(event), out);
                break;
            }
            case RawKind::crafted: {
                auto* recipe = RE::TESForm::GetFormByID<RE::BGSConstructibleObject>(entry.second);
                const auto* item = recipe ? recipe->GetCreatedItem() : nullptr;
                if (!item) break;
                if (craft_.station != entry.first) flush_craft(now, out);
                craft_.station = entry.first;
                craft_.at = now;
                craft_.items[item->GetFormID()] += (std::max)(static_cast<std::uint32_t>(recipe->data.numConstructed), 1u);
                break;
            }
            case RawKind::placed: {
                if (!building || !RE::TESForm::GetFormByID(entry.second)) break;
                if (build_.workshop != entry.first) flush_build(now, out);
                build_.workshop = entry.first;
                build_.at = now;
                auto& placed = build_.items[entry.second];
                placed = (std::min)(placed + 1u, core::world_count_limit);
                break;
            }
            case RawKind::pickup:
                pickups[entry.first] += entry.second;
                break;
        }
    }
    for (const auto& [base, picked] : pickups) emit_pickup(base, picked, pickup_min_value, now, out);
    if (!workshop_open && build_.workshop != 0 && now >= build_.at && now - build_.at >= craft_quiet)
        flush_build(now, out);
    const bool crafting = ui->GetMenuOpen(RE::BSFixedString{"ExamineMenu"}) ||
        ui->GetMenuOpen(RE::BSFixedString{"CookingMenu"}) ||
        ui->GetMenuOpen(RE::BSFixedString{"PowerArmorModMenu"}) ||
        ui->GetMenuOpen(RE::BSFixedString{"RobotModMenu"});
    if (!crafting && craft_.station != 0 && now >= craft_.at && now - craft_.at >= craft_quiet)
        flush_craft(now, out);
    poll_perks(*ui, *player, now, out);
    poll_afflictions(*ui, *player, now, out);
}

void VrDetailEvents::emit_pickup(std::uint32_t base, std::uint64_t count, std::uint32_t min_value,
                                 Clock::time_point now, std::vector<core::WorldEvent>& out) {
    if (count == 0) return;
    auto* object = RE::TESForm::GetFormByID<RE::TESBoundObject>(base);
    if (!object) return;
    if (min_value > 0 && !object->Is(RE::ENUM_FORM_ID::kKEYM) && !object->Is(RE::ENUM_FORM_ID::kNOTE)) {
        const auto raw_value = std::bit_cast<std::int32_t>(RE::TESValueForm::GetFormValue(object, nullptr));
        if (raw_value > 0 && static_cast<std::uint64_t>(raw_value) * count < min_value) return;
    }
    if (recent_pickups_.size() > 128) recent_pickups_.clear();
    auto& last = recent_pickups_[base];
    if (last != Clock::time_point{} && now >= last && now - last < pickup_window) return;
    last = now;
    auto item = named(*object, RE::TESFullName::GetFullName(*object, true));
    if (!item) return;
    auto event = base_event(core::WorldEventKind::item_picked_up, now);
    event.object = std::move(item);
    event.count = static_cast<std::uint32_t>((std::min)(count, static_cast<std::uint64_t>(core::world_count_limit)));
    keep(std::move(event), out);
}

void VrDetailEvents::poll_afflictions(RE::UI& ui, RE::PlayerCharacter& player, Clock::time_point now,
                                      std::vector<core::WorldEvent>& out) {
    if (!affliction_settled_ || ui.GetMenuOpen(RE::BSFixedString{"LoadingMenu"})) {
        affliction_settled_ = true;
        affliction_have_baseline_ = false;
        affliction_next_poll_ = now + affliction_settle;
        active_affliction_effects_.clear();
        return;
    }
    if (now < affliction_next_poll_) return;
    affliction_next_poll_ = now + affliction_interval;

    auto* effect_list = player.GetActiveEffectList();
    if (!effect_list) return;
    const auto& illness_map = illnesses();
    const auto& addiction_map = addictions();

    std::set<std::uint32_t> current;
    for (const auto& active : effect_list->data) {
        if (!active || !active->effect || !active->effect->effectSetting) continue;
        if (active->flags.any(RE::ActiveEffect::Flags::kInactive, RE::ActiveEffect::Flags::kDispelled,
                              RE::ActiveEffect::Flags::kWornOff, RE::ActiveEffect::Flags::kRemovedEffects))
            continue;
        const auto id = active->effect->effectSetting->GetFormID();
        if (illness_map.contains(id) || addiction_map.contains(id)) current.insert(id);
    }

    if (!affliction_have_baseline_) {
        active_affliction_effects_ = std::move(current);
        affliction_have_baseline_ = true;
        return;
    }

    const auto* calendar = RE::Calendar::GetSingleton();
    const double hours = calendar ? static_cast<double>(calendar->GetHoursPassed()) : 0.0;
    for (const auto id : current) {
        if (active_affliction_effects_.contains(id)) continue;
        if (const auto found_ill = illness_map.find(id); found_ill != illness_map.end()) {
            const auto* item = RE::TESForm::GetFormByID<RE::AlchemyItem>(found_ill->second);
            if (!item) continue;
            if (const auto last = ill_hours_.find(found_ill->second);
                last != ill_hours_.end() && hours >= last->second && hours - last->second < illness_quiet_hours)
                continue;
            ill_hours_[found_ill->second] = hours;
            auto event = base_event(core::WorldEventKind::player_illness, now);
            event.object = named(*item, RE::TESFullName::GetFullName(*item, true));
            keep(std::move(event), out);
        } else if (const auto found_add = addiction_map.find(id); found_add != addiction_map.end()) {
            const auto* spell = RE::TESForm::GetFormByID<RE::SpellItem>(found_add->second.spell);
            const auto* item = RE::TESForm::GetFormByID<RE::AlchemyItem>(found_add->second.item);
            if (!spell) continue;
            if (const auto last = addicted_hours_.find(found_add->second.spell);
                last != addicted_hours_.end() && hours >= last->second && hours - last->second < addiction_quiet_hours)
                continue;
            addicted_hours_[found_add->second.spell] = hours;
            std::string_view name = item ? std::string_view{item->data.addictionName} : std::string_view{};
            if (core::bound_reading_title(name).empty()) name = RE::TESFullName::GetFullName(*spell, true);
            auto event = base_event(core::WorldEventKind::player_addicted, now);
            event.object = named(*spell, name);
            keep(std::move(event), out);
        }
    }
    active_affliction_effects_ = std::move(current);
}

void VrDetailEvents::poll_perks(RE::UI& ui, RE::PlayerCharacter& player, Clock::time_point now,
                                std::vector<core::WorldEvent>& out) {
    if (!perk_settled_ || ui.GetMenuOpen(RE::BSFixedString{"LoadingMenu"})) {
        perk_baseline_.clear();
        perk_pending_.clear();
        perk_settled_ = true;
        perk_have_baseline_ = false;
        perk_settle_until_ = now + perk_settle;
    }
    const bool level_up_open = ui.GetMenuOpen(RE::BSFixedString{"LevelUpMenu"});
    const bool closed = level_up_open_ && !level_up_open;
    level_up_open_ = level_up_open;
    if (!perk_have_baseline_ && now >= perk_settle_until_ && !level_up_open) {
        for (auto* head : perk_heads()) perk_baseline_[head->GetFormID()] = chain_rank(player, *head).first;
        perk_have_baseline_ = true;
    } else if (perk_have_baseline_ && closed) {
        for (auto* head : perk_heads()) {
            const auto [rank, held] = chain_rank(player, *head);
            auto& known = perk_baseline_[head->GetFormID()];
            if (rank <= known) {
                known = rank;
                continue;
            }
            known = rank;
            if (perk_pending_.size() >= core::world_event_capacity || !held) continue;
            core::WorldEvent event;
            event.kind = core::WorldEventKind::player_perk_gained;
            event.object = named(*held, RE::TESFullName::GetFullName(*held, true));
            if (!event.object) event.object = named(*held, RE::TESFullName::GetFullName(*head, true));
            event.rank = (std::min)(rank, core::world_rank_limit);
            event.observed_at = now;
            event.serial = 1;
            if (!event.valid()) continue;
            event.serial = 0;
            perk_pending_.push_back(std::move(event));
        }
    }
    while (!perk_pending_.empty() && out.size() < core::world_event_capacity) {
        out.push_back(std::move(perk_pending_.front()));
        perk_pending_.pop_front();
    }
}

const std::vector<RE::BGSPerk*>& VrDetailEvents::perk_heads() {
    if (heads_built_) return heads_;
    heads_built_ = true;
    auto* handler = RE::TESDataHandler::GetSingleton();
    if (!handler) return heads_;
    auto& perks = handler->GetFormArray<RE::BGSPerk>();
    std::set<const RE::BGSPerk*> later;
    for (const auto* perk : perks)
        if (perk && perk->nextPerk && perk->nextPerk != perk) later.insert(perk->nextPerk);
    for (auto* perk : perks)
        if (perk && perk->data.playable && !perk->data.hidden && !later.contains(perk)) heads_.push_back(perk);
    spdlog::info("SYNTHVR detail events: {} perk rank chains mapped", heads_.size());
    return heads_;
}

const std::map<std::uint32_t, VrDetailEvents::Addiction>& VrDetailEvents::addictions() {
    if (addictions_built_) return addictions_;
    addictions_built_ = true;
    auto* handler = RE::TESDataHandler::GetSingleton();
    if (!handler) return addictions_;
    for (const auto* item : handler->GetFormArray<RE::AlchemyItem>()) {
        const auto* spell = item ? item->data.addictionItem : nullptr;
        if (!spell) continue;
        for (const auto* effect : spell->listOfEffects)
            if (effect && effect->effectSetting)
                addictions_.try_emplace(effect->effectSetting->GetFormID(), Addiction{spell->GetFormID(), item->GetFormID()});
    }
    spdlog::info("SYNTHVR detail events: {} addiction effects mapped", addictions_.size());
    return addictions_;
}

const std::map<std::uint32_t, std::uint32_t>& VrDetailEvents::illnesses() {
    if (illnesses_built_) return illnesses_;
    illnesses_built_ = true;
    auto* handler = RE::TESDataHandler::GetSingleton();
    if (!handler) return illnesses_;
    std::set<std::uint32_t> shared;
    for (const auto* item : handler->GetFormArray<RE::AlchemyItem>()) {
        if (!item) continue;
        const bool disease = item->HasKeywordString("HC_EffectType_Disease");
        for (const auto* effect : item->listOfEffects) {
            if (!effect || !effect->effectSetting) continue;
            const auto id = effect->effectSetting->GetFormID();
            if (disease) illnesses_.try_emplace(id, item->GetFormID());
            else shared.insert(id);
        }
    }
    for (const auto id : shared) illnesses_.erase(id);
    spdlog::info("SYNTHVR detail events: {} illness effects mapped", illnesses_.size());
    return illnesses_;
}

std::pair<std::uint32_t, RE::BGSPerk*> VrDetailEvents::chain_rank(RE::PlayerCharacter& player, RE::BGSPerk& head) {
    std::uint32_t total = 0;
    RE::BGSPerk* held = nullptr;
    std::size_t steps = 0;
    for (auto* perk = &head; perk && steps < chain_limit; perk = perk->nextPerk, ++steps) {
        if (steps > 0 && perk == &head) break;
        if (const auto rank = player.GetPerkRank(perk); rank > 0) {
            total += rank;
            held = perk;
        }
    }
    return {total, held};
}

std::optional<core::WorldForm> VrDetailEvents::named(const RE::TESForm& form, std::string_view name) {
    const auto id = form.GetFormID();
    if (!id || (id >> 24) == 0xff) return std::nullopt;
    core::WorldForm value{id, commonlib::origin_plugin(form), core::bound_reading_title(name)};
    if (!value.valid()) return std::nullopt;
    return value;
}

core::WorldEvent VrDetailEvents::base_event(core::WorldEventKind kind, Clock::time_point now) {
    core::WorldEvent event;
    event.kind = kind;
    event.observed_at = now;
    return event;
}

void VrDetailEvents::keep(core::WorldEvent event, std::vector<core::WorldEvent>& out) {
    event.serial = 1;
    if (!event.valid() || out.size() >= core::world_event_capacity) return;
    event.serial = 0;
    out.push_back(std::move(event));
}

void VrDetailEvents::add_stacks(const std::map<std::uint32_t, std::uint32_t>& items, core::WorldEvent& event) {
    for (const auto& [base, count] : items) {
        const auto* item = RE::TESForm::GetFormByID(base);
        auto form = item ? named(*item, RE::TESFullName::GetFullName(*item, true)) : std::nullopt;
        if (!form) continue;
        if (event.items.size() == core::world_stack_capacity) {
            event.truncated = true;
            continue;
        }
        event.items.push_back({std::move(*form), (std::min)(count, core::world_count_limit)});
    }
}

void VrDetailEvents::flush_craft(Clock::time_point now, std::vector<core::WorldEvent>& out) {
    auto done = std::exchange(craft_, {});
    if (done.station == 0) return;
    auto event = base_event(core::WorldEventKind::items_crafted, now);
    if (const auto* station = RE::TESForm::GetFormByID(done.station))
        event.object = named(*station, RE::TESFullName::GetFullName(*station, true));
    add_stacks(done.items, event);
    keep(std::move(event), out);
}

void VrDetailEvents::flush_build(Clock::time_point now, std::vector<core::WorldEvent>& out) {
    auto done = std::exchange(build_, {});
    if (done.workshop == 0) return;
    auto event = base_event(core::WorldEventKind::settlement_built, now);
    if (const auto* workshop = RE::TESForm::GetFormByID<RE::TESObjectREFR>(done.workshop))
        if (const auto* location = workshop->GetCurrentLocation())
            event.object = named(*location, commonlib::bounded_label(location->GetFullName()));
    add_stacks(done.items, event);
    keep(std::move(event), out);
}

}  // namespace synth::adapters
