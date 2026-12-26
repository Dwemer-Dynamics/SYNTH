#if !defined(SYNTH_WITH_F4SE) || defined(SYNTH_WITH_F4SEVR)
#error "Interact inventory inspection is flat only"
#endif

#include "fallout/flat/FlatInteractInspection.h"
#include "fallout/flat/flat_fallout_runtime.hpp"
#include "fallout/commonlib_capture.hpp"
#include <RE/M/Main.h>
#include <RE/U/UIMessageQueue.h>

namespace synth::adapters::commonlib {

namespace {
// Serialize queue requests until the exact factory instance has left the stack. No shared pause count writes.
constexpr auto pauseName = "SYNTHInteractPause";
constexpr auto menuPauseName = "SYNTHPause";
std::atomic<const char*> interned{};
std::atomic<const char*> internedMenuPause{};
std::atomic<RE::IMenu*> instance{};
std::atomic_uint64_t openings{}, closings{}, interruptions{};
RE::UI* registeredUi{};
std::uint64_t holder{}, opened{}, closed{}, interrupted{};
bool releasing{}, hideSent{}, activeChoice{}, shuttingDown{};
core::SnapshotClock::time_point keepAlive{};
float playerUpdate{};

[[nodiscard]] std::uint32_t synth_menu_pause_open(const RE::UI* ui) noexcept {
    return ui && ui->GetMenuOpen(RE::BSFixedString{menuPauseName}) ? 1U : 0U;
}

class InteractPause final : public RE::IMenu {
public:
    InteractPause() {
        menuName = pauseName;
        menuFlags.set(RE::UI_MENU_FLAGS::kPausesGame);
        instance.store(this);
    }
    bool ShouldHandleEvent(const RE::InputEvent*) override { return false; }
    RE::UI_MESSAGE_RESULTS ProcessMessage(RE::UIMessage&) override { return RE::UI_MESSAGE_RESULTS::kHandled; }
};

RE::IMenu* createPause(const RE::UIMessage&) { return new InteractPause{}; }

struct PauseEvents final : RE::BSTEventSink<RE::MenuOpenCloseEvent> {
    RE::BSEventNotifyControl ProcessEvent(const RE::MenuOpenCloseEvent& event,
                                         RE::BSTEventSource<RE::MenuOpenCloseEvent>*) override {
        const auto* name = event.menuName.data();
        if (name == internedMenuPause.load()) return RE::BSEventNotifyControl::kContinue;
        if (name != interned.load()) ++interruptions;
        else if (event.opening) ++openings;
        else ++closings;
        return RE::BSEventNotifyControl::kContinue;
    }
} pauseEvents;

// Do not close a different registration even if it uses our name.
bool ownsRegistration(RE::UI* ui) {
    if (!ui || ui != registeredUi) return false;
    RE::BSAutoReadLock lock{RE::UI::GetMenuMapRWLock()};
    const auto it = ui->menuMap.find(RE::BSFixedString{pauseName});
    return it != ui->menuMap.end() && it->second.create == createPause;
}
}

bool FlatInteractInspection::acquire(std::uint64_t opening) {
    auto* ui = RE::UI::GetSingleton();
    auto* queue = RE::UIMessageQueue::GetSingleton();
    if (shuttingDown || !opening || holder || !ui || !queue || ui->menuMode > synth_menu_pause_open(ui) || ui->closingAllMenus) return false;
    if (!registeredUi) {
        const RE::BSFixedString name{pauseName};
        const RE::BSFixedString menuPause{menuPauseName};
        {
            RE::BSAutoReadLock lock{RE::UI::GetMenuMapRWLock()};
            if (ui->menuMap.find(name) != ui->menuMap.end()) return false;
        }
        ui->RegisterMenu(pauseName, createPause);
        registeredUi = ui;
        interned.store(name.data());
        internedMenuPause.store(menuPause.data());
        ui->RegisterSink<RE::MenuOpenCloseEvent>(&pauseEvents);
    }
    if (!ownsRegistration(ui) || ui->GetMenuOpen(pauseName)) return false;
    opened = openings.load();
    closed = closings.load();
    interrupted = interruptions.load();
    keepAlive = core::SnapshotClock::now() + std::chrono::milliseconds{500};
    holder = opening;
    activeChoice = true;
    releasing = hideSent = false;
    queue->AddMessage(pauseName, RE::UI_MESSAGE_TYPE::kShow);
    return true;
}

FlatInteractInspection::Pause FlatInteractInspection::observe(std::uint64_t opening) {
    auto* ui = RE::UI::GetSingleton();
    if (!activeChoice || !opening || holder != opening || !ownsRegistration(ui) || ui->closingAllMenus ||
        ui->freezeFramePause || interruptions.load() != interrupted || openings.load() > opened + 1 ||
        closings.load() > closed + 1) return Pause::invalid;
    const auto menu = ui->GetMenu(pauseName);
    if (menu && (menu.get() != instance.load() || !menu->menuFlags.all(RE::UI_MENU_FLAGS::kPausesGame)))
        return Pause::invalid;
    const auto basePause = synth_menu_pause_open(ui);
    keepAlive = core::SnapshotClock::now() + std::chrono::milliseconds{500};
    // A queued hide can leave the exact pause on the stack for another pump.
    if (menu && menu->OnStack() && ui->menuMode == 1U + basePause && openings.load() == opened + 1 &&
        closings.load() == closed) return Pause::held;
    if (releasing) {
        if (hideSent && openings.load() == opened + 1 && closings.load() == closed + 1 &&
            (!menu || !menu->OnStack()) && ui->menuMode <= basePause) return Pause::released;
        return Pause::waiting;
    }
    if (closings.load() != closed || ui->menuMode > 1U + basePause) return Pause::invalid;
    return Pause::waiting;
}

// Called even after cancellation. A late show must drain before another acquisition is allowed.
void FlatInteractInspection::reconcile() {
    if (!holder) return;
    if (core::SnapshotClock::now() >= keepAlive) activeChoice = false;
    if (!activeChoice) releasing = true;
    if (!releasing) return;
    auto* ui = RE::UI::GetSingleton();
    if (!ownsRegistration(ui)) return;
    const auto menu = ui->GetMenu(pauseName);
    // On teardown queue a matching hide behind a pending show even if no further pump will run.
    const bool pendingShow = shuttingDown && openings.load() == opened &&
        (!menu || (menu.get() == instance.load() && !menu->OnStack()));
    if (!hideSent && (pendingShow || (menu && menu.get() == instance.load() && menu->OnStack()))) {
        if (auto* queue = RE::UIMessageQueue::GetSingleton()) {
            hideSent = true;
            queue->AddMessage(pauseName, RE::UI_MESSAGE_TYPE::kForceHide);
        }
    }
    if ((!menu || !menu->OnStack()) && openings.load() > opened && closings.load() > closed && !activeChoice)
        holder = 0;
}

void FlatInteractInspection::shutdown() {
    shuttingDown = true;
    release(0);
}

void FlatInteractInspection::release(std::uint64_t opening) {
    if (!holder || (opening && opening != holder)) return;
    if (!opening) activeChoice = false;
    releasing = true;
    reconcile();
}

bool FlatInteractInspection::ownMenuPauseActive() noexcept {
    return synth_menu_pause_open(RE::UI::GetSingleton()) != 0;
}

std::uint64_t FlatInteractInspection::resumedTicks(std::string_view playthrough, bool baseline) {
    // Distinguish external pause from our own SYNTHPause/SYNTHInteractPause: Give/Compare needs a real
    // unpaused simulation tick, so wait until both SYNTHPause and SYNTHInteractPause have drained.
    if (external_menu_mode_active() || ownMenuPauseActive() || menu_mode_active() ||
        !exchangeLifetime(playthrough) || !RE::Main::QGameSystemsShouldUpdate()) return 0;
    const auto* player = RE::PlayerCharacter::GetSingleton();
    if (!player || !std::isfinite(player->lastUpdate)) return 0;
    if (baseline) playerUpdate = player->lastUpdate;
    else if (player->lastUpdate <= playerUpdate) return 0;
    return game_time_ticks();
}

// A player-controlled exchange never acquires a pause or reads a selected stack.
std::uint64_t FlatInteractInspection::exchangeLifetime(std::string_view playthrough) {
    const auto lifetime = save_context_store.lifetime();
    const auto* ui = RE::UI::GetSingleton();
    const auto* main = RE::Main::GetSingleton();
    const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
    if (REX::FModule::GetExecutingModule().GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack()) return 0;
    const auto ownPause = synth_menu_pause_open(ui);
    if (!ui || ui->menuMode > ownPause || ui->freezeFramePause || !main ||
        (main->inMenuMode && !ownPause) || main->freezeTime ||
        main->freezeNextFrame || !manager || !manager->currentPlayerID ||
        save_context_store.playthrough_id() != playthrough || save_context_store.lifetime() != lifetime) return 0;
    return lifetime;
}

FlatInteractInspection::Bridge::InteractEvidence FlatInteractInspection::inspect(
    const FlatFalloutRuntime& argRuntime, const core::RuntimeSnapshot& argNow,
    const Bridge::Actor& argTarget, std::span<const core::InventoryItemSnapshot> argRows) {
    if (!argRuntime.current_native_capture(argNow)) return {};
    const auto deadline = core::SnapshotClock::now() + std::chrono::milliseconds{2};
    if (REX::FModule::GetExecutingModule().GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack() ||
        argRows.empty() || argRows.size() > maximum_inventory_items) return {};
    // Reject visible interruptions on either side of the read. Clear samples cannot prove a simulation step.
    const auto lifetime = save_context_store.lifetime();
    const auto available = [&] {
        const auto* ui = RE::UI::GetSingleton();
        const auto* main = RE::Main::GetSingleton();
        const auto* manager = RE::BGSSaveLoadManager::GetSingleton();
        const auto ownPause = synth_menu_pause_open(ui);
        return ui && ui->menuMode <= ownPause && !ui->freezeFramePause && main &&
               (!main->inMenuMode || ownPause != 0) &&
               !main->freezeTime && !main->freezeNextFrame && manager && manager->currentPlayerID &&
               lifetime && save_context_store.playthrough_id() == argNow.player().playthrough_id() &&
               save_context_store.lifetime() == lifetime;
    };
    if (!available()) return {};
    auto* player = RE::PlayerCharacter::GetSingleton();
    RE::NiPointer<RE::Actor> actor{RE::TESForm::GetFormByID<RE::Actor>(argTarget.form)};
    if (!player || !actor || player == actor.get() || player->GetFormID() != argNow.player().form_id() ||
        !player->GetParentCell() || actor->GetParentCell() != player->GetParentCell()) return {};
    for (auto* participant : {static_cast<RE::Actor*>(player), actor.get()}) {
        if (participant->IsDeleted() || participant->IsDisabled() || participant->IsDead(false) ||
            participant->IsInCombat() || !participant->Get3D() || !participant->currentProcess ||
            !participant->inventoryList) return {};
    }
    auto* npc = actor->GetNPC();
    auto* donor = player->GetNPC();
    if (!npc || npc->GetFormID() != argTarget.base || origin_plugin(*npc) != argTarget.base_plugin ||
        origin_plugin(*actor) != argTarget.plugin || !donor || donor->GetFormID() != argNow.player().base_form_id() ||
        origin_plugin(*donor) != argNow.player().base_origin_plugin()) return {};

    // Only one native entry with one stack can match. Index zero is positional, never an identity.
    std::map<std::uint32_t, const core::InventoryItemSnapshot*> wanted;
    for (const auto& row : argRows) if (!wanted.emplace(row.form_id, &row).second) return {};
    struct Candidate final {
        RE::BGSInventoryItem item;
        RE::BSTSmartPointer<RE::ExtraDataList> extra;
        const core::InventoryItemSnapshot* row;
    };
    std::vector<Candidate> entries;
    entries.reserve(argRows.size());
    using Flag = RE::BGSInventoryItem::Stack::Flag;
    {
        const auto limit = core::SnapshotClock::now() + std::chrono::microseconds{500};
        const TryReadLock lock{player->inventoryList->rwLock};
        if (!lock.owns_lock()) return {};
        std::size_t inspected{};
        for (const auto& entry : player->inventoryList->data) {
            if (!entry.object || !entry.stackData || ++inspected > maximum_inventory_entries ||
                core::SnapshotClock::now() >= limit) return {};
            auto found = wanted.find(entry.object->GetFormID());
            if (found == wanted.end()) continue;
            const auto* row = std::exchange(found->second, nullptr);
            if (!row) return {};
            const auto& stack = *entry.stackData;
            if (stack.nextStack || !stack.extra || stack.GetCount() != row->count ||
                stack.flags.any(Flag::kSlotMask, Flag::kEquipStateLocked, Flag::kInvShouldEquip, Flag::kTemporary))
                continue;
            entries.push_back({entry, stack.extra, row});
        }
    }

    Bridge::InteractEvidence result;
    using Type = RE::EXTRA_DATA_TYPE;
    for (auto& [entry, extra, row] : entries) {
        if (core::SnapshotClock::now() >= deadline) return {};
        auto& object = *entry.object;
        if (origin_plugin(object) != row->origin_plugin ||
            static_cast<std::uint16_t>(object.GetFormType()) != row->form_type) continue;

        // Admit only a lone unique ID. Reject ownership overrides, aliases, locks, instance
        // modifiers and unknown extras. Absence of an override cannot establish legal title.
        Bridge::InteractStack key{};
        {
            const TryReadLock lock{extra->extraRWLock};
            if (!lock.owns_lock()) return {};
            const auto& data = extra->extraData;
            if (!data.HasType(Type::kUniqueID) || data.HasType(Type::kAliasInstanceArray) ||
                data.HasType(Type::kOwnership) || data.HasType(Type::kLock) || data.HasType(Type::kLockList)) continue;
            // Same pinned BaseExtraList head layout as inventory_metadata. Avoid an unbounded list walk.
            const RE::BSExtraData* head{};
            std::memcpy(&head, &data, sizeof(head));
            if (!head || head->next || head->GetExtraType() != RE::ExtraUniqueID::TYPE) continue;
            const auto* id = static_cast<const RE::ExtraUniqueID*>(head);
            if (!id->baseID || !id->uniqueID) continue;
            key = {id->baseID, id->uniqueID, lifetime};
        }
        const auto metadata = inventory_metadata(object, extra);
        const auto* instance = object.GetBaseInstanceData();
        if (!metadata || metadata->instance || metadata->name != row->display_name ||
            !object.GetPlayable(instance) || entry.IsQuestObject(0)) continue;
        const auto stats = inventory_statistics(object, instance);
        if (!stats || stats->weight != row->weight || stats->value != row->value) continue;
        result.emplace(row->form_id, key);
    }
    if (!available() || !argRuntime.current_native_capture(argNow) || core::SnapshotClock::now() >= deadline) return {};
    return result;
}

}  // namespace synth::adapters::commonlib
