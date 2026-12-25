#pragma once
#include "fallout/flat/flat_order_action.hpp"
#include "integration/native_api.hpp"
#include "integration/papyrus_requests.hpp"
#include "features/plugins/ModEvents.h"
#include "features/plugins/PluginSync.h"
#include "client/actor_locks.hpp"
#include "client/mouth_busy.hpp"
#include <string>
#if defined(SYNTH_WITH_F4SEVR)
#include "fallout/vr/VrObservations.h"
#include "fallout/vr/VrInventory.h"
#include "fallout/vr/VrNpcAction.h"
#include "fallout/flat/flat_attack_action.hpp"
#endif
#if !defined(SYNTH_WITH_F4SEVR)
#include "fallout/flat/flat_wait_package.hpp"
#include "fallout/flat/flat_attack_action.hpp"
#include "fallout/flat/flat_room_rental.hpp"
#include "fallout/flat/flat_npc_action.hpp"
#include "fallout/flat/flat_gift_menu.hpp"
#include "fallout/flat/flat_conversation_approach.hpp"
#include "fallout/flat/flat_social_visit.hpp"
#include "fallout/commonlib_radio_probe_api.hpp"
#include "fallout/flat/FlatLookAt.h"
#include "fallout/flat/FlatCharacterSpawn.h"
#include "fallout/flat/FlatNpcTravel.h"
#endif

namespace synth::adapters::commonlib {

// These callbacks receive primitive VM values, never actors, handles or game objects.
inline bool papyrus_available(std::monostate) {
    return integration::external_requests.get_epoch() != 0;
}
inline std::int32_t papyrus_speak_exact(std::monostate, std::int32_t actor, std::string_view text) {
    return integration::submit_papyrus_request(integration::external_requests, SYNTH_EXTERNAL_SPEAK_EXACT, actor, text);
}
inline std::int32_t papyrus_comment(std::monostate, std::int32_t actor) {
    return integration::submit_papyrus_request(integration::external_requests, SYNTH_EXTERNAL_COMMENT, actor, {});
}
inline std::int32_t papyrus_react(std::monostate, std::int32_t actor, std::string_view direction) {
    return integration::submit_papyrus_request(integration::external_requests, SYNTH_EXTERNAL_REACT, actor, direction);
}
inline std::int32_t papyrus_ask(std::monostate, std::int32_t actor, std::string_view question) {
    return integration::submit_papyrus_request(integration::external_requests, SYNTH_EXTERNAL_ASK, actor, question);
}
inline std::int32_t papyrus_open_prompt(std::monostate, std::int32_t actor) {
    return integration::submit_papyrus_request(integration::external_requests, SYNTH_EXTERNAL_OPEN_PROMPT, actor, {});
}
// Papyrus can hand back an interned string in another case, so mod and event ids are lowercased before the check.
inline std::int32_t papyrus_send_context_event(std::monostate, std::string_view source, std::string_view name, std::string_view text) {
    const auto lower = [](std::string_view value) {
        std::string result{value};
        for (auto& c : result) if (c >= 'A' && c <= 'Z') c = static_cast<char>(c - 'A' + 'a');
        return result;
    };
    return static_cast<std::int32_t>(ModEvents::get().submit(lower(source), lower(name), text));
}
// Papyrus Int carries the unsigned form ID bit for bit.
inline bool papyrus_set_mouth_busy(std::monostate, std::int32_t actor, bool busy) {
    return client::MouthBusy::get().set(static_cast<std::uint32_t>(actor), busy) == client::MouthBusy::accepted;
}
inline bool papyrus_is_mouth_busy(std::monostate, std::int32_t actor) {
    return client::MouthBusy::get().is_busy(static_cast<std::uint32_t>(actor));
}
inline bool papyrus_set_animation_busy(std::monostate, std::int32_t actor, bool busy) {
    return client::ActorLocks::get().set_animation_busy(static_cast<std::uint32_t>(actor), busy) ==
        client::ActorLocks::accepted;
}
inline bool papyrus_is_animation_busy(std::monostate, std::int32_t actor) {
    return client::ActorLocks::get().is_animation_busy(static_cast<std::uint32_t>(actor));
}
inline bool papyrus_set_locked(std::monostate, std::int32_t actor, bool locked) {
    return client::ActorLocks::get().set_speech_locked(static_cast<std::uint32_t>(actor), locked) ==
        client::ActorLocks::accepted;
}
inline bool papyrus_is_locked(std::monostate, std::int32_t actor) {
    return client::ActorLocks::get().is_speech_locked(static_cast<std::uint32_t>(actor));
}
inline std::string papyrus_get_plugin_version(std::monostate, std::string_view plugin_id) {
    return PluginSync::get().plugin_version(plugin_id);
}
inline bool papyrus_is_plugin_enabled(std::monostate, std::string_view plugin_id, std::string_view min_version) {
    return PluginSync::get().is_plugin_enabled(plugin_id, min_version);
}
inline std::string papyrus_get_plugin_setting(std::monostate, std::string_view plugin_id, std::string_view key) {
    return PluginSync::get().plugin_setting(plugin_id, key);
}
inline std::int32_t papyrus_get_plugin_setting_int(std::monostate, std::string_view plugin_id, std::string_view key, std::int32_t fallback) {
    return PluginSync::get().plugin_setting_int(plugin_id, key, fallback);
}
inline float papyrus_get_plugin_setting_float(std::monostate, std::string_view plugin_id, std::string_view key, float fallback) {
    return PluginSync::get().plugin_setting_float(plugin_id, key, fallback);
}
inline bool papyrus_get_plugin_setting_bool(std::monostate, std::string_view plugin_id, std::string_view key, bool fallback) {
    return PluginSync::get().plugin_setting_bool(plugin_id, key, fallback);
}

// Game thread: dispatches a cached settings-changed notification to registered C++ V5 listeners and notifies
// any Papyrus script declaring a static hook named SYNTH_Plugin_<snake>_SettingsChanged(String, Int).
inline void dispatch_plugin_settings_changed(const PluginSync::SettingsChangedNotification& notification) noexcept try {
    PluginSync::get().dispatch_listeners(notification);
    auto* vm = RE::GameVM::GetSingleton() ? RE::GameVM::GetSingleton()->GetVM().get() : nullptr;
    if (!vm) return;
    RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> ignored;
    (void)vm->DispatchStaticCall(notification.event_name, "OnSettingsChanged", ignored,
        notification.changed_csv, static_cast<std::int32_t>(notification.changed_count));
} catch (...) {}

// F4SE owns VM registration; subsequent callbacks only enqueue copied requests for the ordinary safe pump.
inline bool bind_papyrus_api(RE::BSScript::IVirtualMachine* vm) noexcept try {
    if (!vm) return false;
    const auto bind = [vm](const char* name, auto callback) {
        const auto bound = vm->BindNativeMethod(new RE::BSScript::NativeFunction("SYNTHNative", name, callback, false));
        if (bound) vm->SetCallableFromTasklets("SYNTHNative", name, true);
        return bound;
    };
    bool bound = bind("IsAvailable", papyrus_available);
    bound &= bind("SpeakExact", papyrus_speak_exact);
    bound &= bind("Comment", papyrus_comment);
    bound &= bind("React", papyrus_react);
    bound &= bind("Ask", papyrus_ask);
    bound &= bind("OpenPrompt", papyrus_open_prompt);
    bound &= bind("SendContextEvent", papyrus_send_context_event);
    bound &= bind("SetMouthBusy", papyrus_set_mouth_busy);
    bound &= bind("IsMouthBusy", papyrus_is_mouth_busy);
    bound &= bind("SetAnimationBusy", papyrus_set_animation_busy);
    bound &= bind("IsAnimationBusy", papyrus_is_animation_busy);
    bound &= bind("SetLocked", papyrus_set_locked);
    bound &= bind("IsLocked", papyrus_is_locked);
    bound &= bind("GetPluginVersion", papyrus_get_plugin_version);
    bound &= bind("IsPluginEnabled", papyrus_is_plugin_enabled);
    bound &= bind("GetPluginSetting", papyrus_get_plugin_setting);
    bound &= bind("GetPluginSettingInt", papyrus_get_plugin_setting_int);
    bound &= bind("GetPluginSettingFloat", papyrus_get_plugin_setting_float);
    bound &= bind("GetPluginSettingBool", papyrus_get_plugin_setting_bool);
    bound &= FlatOrderAction::bind(*vm);
#if !defined(SYNTH_WITH_F4SEVR)
    bound &= FlatWaitPackage::bind(*vm);
    bound &= FlatAttackAction::bind(*vm);
    bound &= FlatRoomRental::bind(*vm);
    bound &= FlatNpcAction::bind(*vm);
    bound &= FlatGiftMenu::bind(*vm);
    bound &= FlatConversationApproach::bind(*vm);
    bound &= FlatSocialVisit::bind(*vm);
    bound &= RadioProbeAPI::bind(*vm);
    bound &= synth::FlatLookAt::bind(*vm);
    bound &= synth::FlatNpcTravel::bind(*vm);
    bound &= synth::FlatCharacterSpawn::bind(*vm);
#endif
#if defined(SYNTH_WITH_F4SEVR)
    (void)bindVrObserver(*vm);
    VrInventory::bind(*vm);
    (void)VrNpcAction::bind(*vm);
    (void)FlatAttackAction::bind(*vm);
    spdlog::info("SYNTH Papyrus native registration complete: {}", bound);
#else
    REX::INFO("SYNTH Papyrus native registration complete: {}", bound);
#endif
    return bound;
} catch (...) {
    return false; // Optional integration must not unwind through F4SE's VM callback.
}

inline bool register_papyrus_api() noexcept try {
    const auto* papyrus = F4SE::GetPapyrusInterface();
    return papyrus && papyrus->Version() == F4SE::PapyrusInterface::kVersion && papyrus->Register(bind_papyrus_api);
} catch (...) {
    return false;
}
}
