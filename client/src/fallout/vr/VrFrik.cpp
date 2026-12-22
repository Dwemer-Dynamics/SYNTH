// FRIK API v2 interop through its exported table. Declarations are SYNTH's own: only the slot
// numbers and calling convention FRIK documents for the API are used, never its header.
#include "fallout/vr/VrFrik.h"

#include <Windows.h>
#include <spdlog/spdlog.h>

#include <bit>
#include <cstring>

namespace synth::adapters {

namespace {
// FRIK API v2 is an append-only table of __cdecl function pointers. Only the entries SYNTH reads are
// named, each with the table version that introduced it; no other entry is ever called.
enum Slot : std::size_t {
    GET_VERSION = 0,
    GET_MOD_VERSION = 1,
    IS_SKELETON_READY = 2,
    IS_WRIST_PIPBOY_OPEN = 7,
    GET_CURRENT_HAND_POSE = 10,
    GET_TRACKED_HAND_TRANSFORM = 39,  // Table version 3 (FRIK API v2.3).
};
constexpr std::uint32_t MINIMUM_VERSION = 1;
constexpr std::uint32_t TRACKED_HAND_VERSION = 3;
constexpr std::uint8_t WAND = 0;
}  // namespace

template <class Function>
Function VrFrik::slot(std::size_t argIndex) const noexcept {
    if (!present() || argIndex >= slots_) return nullptr;
    return std::bit_cast<Function>(table_[argIndex]);
}

void VrFrik::configure(bool argEnabled) noexcept {
    enabled_ = argEnabled;
    if (!argEnabled || resolved_) return;
    resolved_ = true;
    const auto module = GetModuleHandleW(L"FRIK.dll");
    if (!module) {
        spdlog::info("SYNTHVR FRIK: not loaded; using HMD and controller poses only");
        return;
    }
    using GetApi = const void* const* (__cdecl*)();
    using GetSize = std::uint32_t (__cdecl*)();
    const auto api = std::bit_cast<GetApi>(GetProcAddress(module, "FRIKAPI_V2_GetApi"));
    const auto size = std::bit_cast<GetSize>(GetProcAddress(module, "FRIKAPI_V2_GetApiStructSize"));
    const auto* table = api && size ? api() : nullptr;
    const auto slots = table ? size() / sizeof(void*) : 0;
    if (!table || slots <= GET_CURRENT_HAND_POSE || !table[GET_VERSION] || !table[GET_MOD_VERSION]) {
        spdlog::warn("SYNTHVR FRIK: loaded without a usable API v2 table; FRIK features stay off");
        return;
    }
    const auto version = std::bit_cast<std::uint32_t (__cdecl*)()>(table[GET_VERSION])();
    if (version < MINIMUM_VERSION) {
        spdlog::warn("SYNTHVR FRIK: API v2 version {} is too old; FRIK features stay off", version);
        return;
    }
    const auto* text = std::bit_cast<const char* (__cdecl*)()>(table[GET_MOD_VERSION])();
    table_ = table;
    slots_ = slots;
    version_ = version;
    modVersion_ = text ? std::string{text, strnlen(text, 32)} : std::string{};
    spdlog::info("SYNTHVR FRIK: {} with API v2 version {} ({} entries); tracked hands {}",
                 modVersion_.empty() ? "unknown release" : modVersion_, version_, slots_,
                 version_ >= TRACKED_HAND_VERSION && slots_ > GET_TRACKED_HAND_TRANSFORM ? "available" : "unavailable");
}

bool VrFrik::skeletonReady() const noexcept {
    const auto ready = slot<bool (__cdecl*)()>(IS_SKELETON_READY);
    return ready && ready();
}

bool VrFrik::wristPipboyOpen() const noexcept {
    const auto open = slot<bool (__cdecl*)()>(IS_WRIST_PIPBOY_OPEN);
    return open && open();
}

std::optional<RE::NiTransform> VrFrik::trackedHand(Hand argHand) const noexcept {
    const auto read = slot<bool (__cdecl*)(Hand, std::uint8_t, RE::NiTransform*)>(GET_TRACKED_HAND_TRANSFORM);
    RE::NiTransform transform{};
    if (version_ < TRACKED_HAND_VERSION || !read || !skeletonReady() || !read(argHand, WAND, &transform)) return {};
    return transform;
}

VrFrik::Grip VrFrik::grip(Hand argHand) const noexcept {
    const auto pose = slot<std::uint8_t (__cdecl*)(Hand)>(GET_CURRENT_HAND_POSE);
    if (!pose || !skeletonReady()) return Grip::unknown;
    // FRIK pose kinds: 0 unset, 2 open, 3 pointing, 6 attaboy and 7 thumbs-up leave the hand free. Weapon, gun,
    // melee and offhand grips (4, 9, 10, 5), a fist (8) and another mod's custom pose (1) count as holding.
    switch (pose(argHand)) {
    case 0: case 2: case 3: case 6: case 7: return Grip::empty;
    case 1: case 4: case 5: case 8: case 9: case 10: return Grip::holding;
    default: return Grip::unknown;
    }
}

}  // namespace synth::adapters
