#pragma once

#include "integration/prompt_target.hpp"

#include <memory>
#include <optional>
#include <vector>

namespace synth::client { class PluginSession; }

namespace synth::adapters::flat_menu {
using Target = integration::PromptTarget;
using Snapshot = std::shared_ptr<const core::RuntimeSnapshot>;
using Capture = Snapshot (*)(std::uint32_t);
using Submit = bool (*)(Snapshot, const Target&, std::string);

// Keep the original native choices independent of the optional menu's filtered rows.
struct Fallback {
    Target target;
    std::vector<Target> nearby;
};

// Game thread only.
#if defined(SYNTH_PRISMA_F4)
void set_scale(std::uint32_t percent) noexcept;
bool open(const core::RuntimeSnapshot&, const Target&, const std::vector<Target>&);
std::optional<Fallback> pump(client::PluginSession&, core::RuntimeGeneration, bool blocked, Capture, Submit);
bool active() noexcept;
bool captures_input() noexcept;
void close() noexcept;
#else
inline void set_scale(std::uint32_t) noexcept {}
inline bool open(const core::RuntimeSnapshot&, const Target&, const std::vector<Target>&) { return false; }
inline std::optional<Fallback> pump(client::PluginSession&, core::RuntimeGeneration, bool, Capture, Submit) { return {}; }
inline bool active() noexcept { return false; }
inline bool captures_input() noexcept { return false; }
inline void close() noexcept {}
#endif
}
