#pragma once

#include "core/runtime_actors.hpp"
#include "core/save_context.hpp"
#if !defined(SYNTH_WITH_F4SEVR)
#include "core/object_npc_store.hpp"
#include "features/bgl/BglMerchantRestock.h"
#include "features/books/PhysicalDiaries.h"
#include <vector>
#endif
#include <F4SE/F4SE.h>

// The one bcrypt.dll import, declared with its exact ABI types. Including <windows.h> here would
// define near/far and other macros ahead of later SYNTH and CommonLib headers.
extern "C" long __stdcall BCryptGenRandom(void* algorithm, unsigned char* buffer, unsigned long size,
                                          unsigned long flags);

namespace synth::adapters::commonlib {

inline constexpr unsigned long bcrypt_use_system_preferred_rng = 0x00000002; // BCRYPT_USE_SYSTEM_PREFERRED_RNG

#if defined(SYNTH_WITH_F4SEVR)
inline core::SaveContextStore save_context_store{core::RuntimeVariant::vr};
#else
inline core::SaveContextStore save_context_store{core::RuntimeVariant::flat};
#endif

// Called only by NewGame or a successful PostLoadGame that needs a fresh identity, outside the store lock.
// Never called from a frame, save or load serializer callback. Any failure leaves no identity.
[[nodiscard]] inline std::optional<core::PlaythroughUuid> system_random_identity() noexcept {
    core::PlaythroughUuid bytes{};
    if (BCryptGenRandom(nullptr, bytes.data(), static_cast<unsigned long>(bytes.size()), bcrypt_use_system_preferred_rng) != 0)
        return std::nullopt;
    return bytes;
}

// Game-thread observers set once at registration: a revert outside a load hands teardown to the existing
// deferred lifecycle path, and a failed co-save write is reported once per process (never retried).
struct SaveContextObserver final {
    void (*revoked)() noexcept{};
    void (*write_failed)() noexcept{};
};
inline SaveContextObserver save_context_observer;

// F4SE owns co-save I/O. These callbacks never inspect engine objects or wait on a worker.
inline void save_context_callback(const F4SE::SerializationInterface* serialization) noexcept {
    static bool reported{};
    bool written{};
    try {
        std::optional<std::uint8_t> dialogue;
        written = serialization && core::write_saved_context(*serialization, save_context_store, &dialogue);
        if (written) {
            // A separate stamp distinguishes two saves of one ACK. Failure leaves ordinary saves usable.
            core::PlaythroughUuid bytes{};
            if (BCryptGenRandom(nullptr, bytes.data(), static_cast<unsigned long>(bytes.size()),
                                bcrypt_use_system_preferred_rng) == 0) {
                const auto stamp = core::uuid_v4(bytes);
                (void)serialization->WriteRecord(core::save_stamp_type, 1, stamp.data(),
                                                 static_cast<std::uint32_t>(stamp.size()));
            }
            // Both optional records depend on the identity, but neither depends on the other.
            try {
                written = core::write_runtime_actors(*serialization, core::runtime_actor_store());
            } catch (...) {
                written = false;
            }
            if (dialogue)
                (void)serialization->WriteRecord(core::vanilla_dialogue_record_type, core::vanilla_dialogue_record_version,
                                                 &*dialogue, 1);
#if !defined(SYNTH_WITH_F4SEVR)
            try {
                (void)core::write_object_npcs(*serialization, core::object_npc_store());
            } catch (...) {}
            try {
                const auto [diar_ver, diar_bytes] = PhysicalDiaries::get().serialize();
                if (!diar_bytes.empty()) {
                    (void)serialization->WriteRecord(PhysicalDiaries::RECORD_TYPE, diar_ver,
                                                     diar_bytes.data(), static_cast<std::uint32_t>(diar_bytes.size()));
                }
            } catch (...) {}
            try {
                const auto bglm_bytes = BglMerchantRestock::get().serialize();
                if (!bglm_bytes.empty()) {
                    (void)serialization->WriteRecord(BglMerchantRestock::RECORD_TYPE, BglMerchantRestock::RECORD_VERSION,
                                                     bglm_bytes.data(), static_cast<std::uint32_t>(bglm_bytes.size()));
                }
            } catch (...) {}
#endif
        }
    } catch (...) {}
    if (!written && !std::exchange(reported, true) && save_context_observer.write_failed) save_context_observer.write_failed();
}

// Claims the open load at entry and stages into exactly that load; PostLoadGame alone decides whether it
// becomes active. A missing interface or any exception stages a malformed outcome through the claim.
inline void load_context_callback(const F4SE::SerializationInterface* serialization) noexcept {
    try {
#if !defined(SYNTH_WITH_F4SEVR)
        try { core::object_npc_store().clear(); } catch (...) {}
        try { PhysicalDiaries::get().reset(); } catch (...) {}
        try { BglMerchantRestock::get().reset(); } catch (...) {}
#endif
        if (serialization) core::read_saved_context(*serialization, save_context_store,
            [](const F4SE::SerializationInterface& source, std::uint32_t type, std::uint32_t version, std::uint32_t length) {
                if (type == core::runtime_actors_record_type)
                    (void)core::read_runtime_actors(source, version, length, core::runtime_actor_store());
#if !defined(SYNTH_WITH_F4SEVR)
                else if (type == core::object_npc_record_type)
                    (void)core::read_object_npcs(source, version, length, core::object_npc_store());
                else if (type == PhysicalDiaries::RECORD_TYPE) {
                    if (length <= PhysicalDiaries::CAPACITY * sizeof(std::uint32_t)) {
                        std::vector<std::uint8_t> buf(length);
                        if (length == 0 || source.ReadRecordData(buf.data(), length) == length) {
                            (void)PhysicalDiaries::get().deserialize(version, buf);
                        }
                    }
                } else if (type == BglMerchantRestock::RECORD_TYPE) {
                    constexpr std::uint32_t max_bglm = static_cast<std::uint32_t>(
                        sizeof(std::uint32_t) + BglMerchantRestock::MAX_CONTAINERS * 8U);
                    if (length <= max_bglm) {
                        std::vector<std::uint8_t> buf(length);
                        if (length > 0 && source.ReadRecordData(buf.data(), length) == length) {
                            (void)BglMerchantRestock::get().deserialize(version, buf, [&](std::uint32_t old_id) {
                                std::uint32_t resolved{};
                                return source.ResolveFormID(old_id, resolved) ? resolved : 0U;
                            });
                        }
                    }
                }
#endif
            });
        else (void)save_context_store.enter_load();
    } catch (...) {}
}

inline void revert_context_callback(const F4SE::SerializationInterface*) noexcept {
    bool revoked{};
    try { revoked = save_context_store.revert(); } catch (...) {}
    try { core::runtime_actor_store().clear(); } catch (...) {}
#if !defined(SYNTH_WITH_F4SEVR)
    try { core::object_npc_store().clear(); } catch (...) {}
    try { PhysicalDiaries::get().reset(); } catch (...) {}
    try { BglMerchantRestock::get().reset(); } catch (...) {}
#endif
    if (revoked && save_context_observer.revoked) save_context_observer.revoked();
}

inline bool register_save_context(SaveContextObserver observer) {
    save_context_observer = observer;
    const auto* serialization = F4SE::GetSerializationInterface();
    if (!serialization || serialization->Version() < F4SE::SerializationInterface::kVersion) return false;
    serialization->SetUniqueID(0x53594E54); // SYNT, shared flat/VR record identity; lanes remain separately validated.
    serialization->SetSaveCallback(save_context_callback);
    serialization->SetLoadCallback(load_context_callback);
    serialization->SetRevertCallback(revert_context_callback);
    return true;
}

} // namespace synth::adapters::commonlib
