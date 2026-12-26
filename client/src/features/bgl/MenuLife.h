// One flat menu opening owns the roster, displayed page and cancellable worker result.
#pragma once

#include "client/menu_panels.hpp"
#include "integration/prompt_target.hpp"
#include "features/bgl/BglMapTileService.h"
#include "features/bgl/BglPage.h"

#include <atomic>
#include <chrono>
#include <memory>
#include <optional>
#include <utility>

namespace synth::client {

class MenuLife final {
    using Clock = std::chrono::steady_clock;
    using Action = MenuBridgeCodec::BglAction;
    using WriteAction = MenuBridgeCodec::BglWriteAction;
    using MapAction = MenuBridgeCodec::BglMapAction;
    struct Result {
        std::optional<BglPage> page;
        std::atomic_bool done{};
    };
    struct WriteResult {
        std::optional<std::string> outcome;
        std::atomic_bool done{};
    };
    struct MapResult {
        std::optional<BglMapAnswer> answer;
        std::atomic_bool done{};
    };
    // The Map tab's one read. It does not touch the roster binding, so roster and History reads keep their own slot.
    std::shared_ptr<MapResult> mapping;
    std::unique_ptr<core::CancellationSource> mapChild;
    Clock::time_point mapDeadline{};
    MapAction currentMap;
    std::uint64_t mapOpening{};
    std::uint64_t mapReadCount_{};
    // One row action at a time. It survives roster refreshes so its outcome still reaches the page.
    std::shared_ptr<WriteResult> writing;
    std::unique_ptr<core::CancellationSource> writeChild;
    Clock::time_point writeDeadline{};
    WriteAction currentWrite;
    std::uint64_t writeOpening{};
    std::shared_ptr<Result> pending;
    std::unique_ptr<core::CancellationSource> child;
    Clock::time_point deadline{};
    Action currentAction;
    BglRead currentRead;
    std::vector<std::string> actors;
    std::string revision;
    bool more{};

    void cancel();
    bool prepare(const Action& argAction, const core::CancellationToken& argSession, std::uint64_t argOpening);

public:
    std::shared_ptr<const void> receipt;
    ~MenuLife();
    void back();
    // Drop a pending row action's outcome when the menu closes; a sent request cannot be recalled.
    void cancelWrite();
    // Drop a pending map read; its late answer is never published.
    void cancelMap();

    // A dashboard command must belong to the currently displayed tab, even during a read.
    bool ownsTab(std::uint64_t argOpening, bool argHistory) const {
        return currentAction.request && currentRead.opening == argOpening && (currentAction.slot != 0) == argHistory;
    }

    // A slot selects only a displayed actor. Only the immediately adjacent pages are reachable.
    template<class Owner>
    bool start(Owner& argOwner, const Action& argAction, const core::CancellationToken& argSession, std::uint64_t argOpening) {
        if (argAction.direction == "back") {
            back();
            cancelWrite();
            return true;
        }
        if (!receipt || argSession.is_cancelled() || !argOwner.background_life_allowed() ||
            argOwner.diary_receipt(argSession) != receipt || argAction.slot > actors.size()) return false;
        if (!prepare(argAction, argSession, argOpening)) return false;
        if (!argOwner.read_life(currentRead, receipt, child->token(), [slot = pending](std::optional<BglPage> argPage) {
                slot->page = std::move(argPage);
                slot->done.store(true, std::memory_order_release);
            })) pending->done.store(true, std::memory_order_release);
        return true;
    }

    // Run and Remove name a slot of the displayed roster binding; Enrol names the menu's own NPC.
    template<class Owner>
    bool startWrite(Owner& argOwner, const WriteAction& argAction, const core::CancellationToken& argSession,
                    std::uint64_t argOpening, const integration::PromptTarget& argNpc) {
        if (writing || !receipt || argSession.is_cancelled() || !argOwner.background_life_allowed() ||
            argOwner.diary_receipt(argSession) != receipt) return false;
        BglWrite write{argOpening, argAction.request, argAction.act, {}, {}, {}};
        if (argAction.act == "enrol") {
            if (!argNpc.form_id || argNpc.origin_plugin.empty()) return false;
            write.form = core::runtime_form_text(argNpc.form_id);
            write.plugin = argNpc.origin_plugin;
        } else if (argOpening != currentRead.opening || argAction.roster.empty() || argAction.roster != currentAction.roster ||
                   !argAction.slot || argAction.slot > actors.size()) {
            return false;
        } else {
            write.actor = actors[argAction.slot - 1];
        }
        writeChild = std::make_unique<core::CancellationSource>(argSession);
        writing = std::make_shared<WriteResult>();
        currentWrite = argAction;
        writeOpening = argOpening;
        writeDeadline = Clock::now() + std::chrono::seconds{18};
        if (!argOwner.write_life(std::move(write), receipt, writeChild->token(), [slot = writing](std::optional<std::string> argOutcome) {
                slot->outcome = std::move(argOutcome);
                slot->done.store(true, std::memory_order_release);
            })) {
            writing->outcome = "not_sent";
            writing->done.store(true, std::memory_order_release);
        }
        return true;
    }

    // A newer map read replaces an older one of the same opening.
    template<class Owner>
    bool startMap(Owner& argOwner, const MapAction& argAction, const core::CancellationToken& argSession, std::uint64_t argOpening) {
        if (!receipt || argSession.is_cancelled() || !argOwner.background_life_allowed() ||
            argOwner.diary_receipt(argSession) != receipt) return false;
        // First map open kicks off the once-per-process background terrain tile build (32 -> 16 -> 8 -> 4).
        // Periodic map/status polls never restart a completed build.
        features::bgl::BglMapTileService::instance().start_auto_background();
        cancelMap();
        mapChild = std::make_unique<core::CancellationSource>(argSession);
        mapping = std::make_shared<MapResult>();
        currentMap = argAction;
        mapOpening = argOpening;
        mapDeadline = Clock::now() + std::chrono::seconds{18};
        if (!argOwner.read_life_map(BglMapRead{argOpening, argAction.request}, receipt, mapChild->token(),
                [slot = mapping](std::optional<BglMapAnswer> argAnswer) {
                    slot->answer = std::move(argAnswer);
                    slot->done.store(true, std::memory_order_release);
                })) mapping->done.store(true, std::memory_order_release);
        return true;
    }

    // Publish one finished map read. An answer read under a receipt that has since changed is published as failed.
    template<class Owner, class Codec>
    bool pollMap(Owner& argOwner, const core::CancellationToken& argSession, const Codec& argCodec, std::string& argReply) {
        if (!mapping) return true;
        if (argSession.is_cancelled() || !argOwner.background_life_allowed()) return false;
        if (argCodec.opening().serial != mapOpening) {
            cancelMap();
            return true;
        }
        const bool expired = Clock::now() >= mapDeadline;
        if (!expired && !mapping->done.load(std::memory_order_acquire)) return true;
        const auto current = argOwner.diary_receipt(argSession);
        if (!current && !expired) return true;
        auto answer = !expired && current && *current == receipt ? std::move(mapping->answer) : std::nullopt;
        const auto action = currentMap;
        cancelMap();
        if (answer) {
            // Enrich each map entry with local PrismaUI terrain cache metadata, LOD grid origin, and build progress.
            auto& tileService = features::bgl::BglMapTileService::instance();
            const auto prog = tileService.progress();
            for (auto& mapVal : answer->maps) {
                if (!mapVal.is_object()) continue;
                const auto* idVal = mapVal.find("id");
                if (!idVal || !idVal->is_string()) continue;
                const auto mapId = idVal->as_string();
                auto obj = mapVal.as_object();
                if (!mapVal.find("gridX") || !mapVal.find("gridY")) {
                    const auto [gx, gy] = features::bgl::default_grid_origin(mapId);
                    obj.emplace_back("gridX", static_cast<std::int64_t>(gx));
                    obj.emplace_back("gridY", static_cast<std::int64_t>(gy));
                }
                obj.emplace_back("tileBase", "cache/terrain/" + mapId + "/");
                obj.emplace_back("tileIndex", "cache/terrain/" + mapId + "/index.json");
                obj.emplace_back("tileScript", "cache/terrain/" + mapId + "/index.js");
                if (const auto serverTiles = tileService.server_tile_base(mapId); !serverTiles.empty()) {
                    obj.emplace_back("serverTileBase", serverTiles);
                }
                // Include up to 64 coarsest cached tiles inline (sorted 32 -> 16 -> 8 -> 4) so level 32/16 paint
                // immediately before index.js loads, staying comfortably within MenuBridgeCodec::life_map's JSON ceiling.
                const auto coarseTiles = tileService.list_cached_tiles(mapId, 64U);
                if (!coarseTiles.empty()) {
                    json::Value::Array inlineTiles;
                    inlineTiles.reserve(coarseTiles.size());
                    for (const auto& ct : coarseTiles) {
                        inlineTiles.emplace_back(json::Value::Array{
                            static_cast<std::int64_t>(ct.level),
                            static_cast<std::int64_t>(ct.x),
                            static_cast<std::int64_t>(ct.y),
                            ct.filename,
                        });
                    }
                    obj.emplace_back("tiles", std::move(inlineTiles));
                }
                obj.emplace_back("buildProgress", json::Value::Object{
                    {"running", prog.running},
                    {"total", static_cast<std::uint64_t>(prog.total)},
                    {"done", static_cast<std::uint64_t>(prog.done)},
                    {"ready", static_cast<std::uint64_t>(prog.ready)},
                    {"uploaded", static_cast<std::uint64_t>(prog.uploaded)},
                    {"message", prog.message},
                });
                mapVal = json::Value{std::move(obj)};
            }
            argReply = argCodec.life_map(action, true, std::move(answer->maps), std::move(answer->places), std::move(answer->npcs));
        }
        if (argReply.empty()) argReply = argCodec.life_map(action, false, {}, {}, {});
        return !argReply.empty();
    }

    // Publish one finished row action. A write the server may have stored is never reported as refused.
    template<class Owner, class Codec>
    bool pollWrite(Owner& argOwner, const core::CancellationToken& argSession, const Codec& argCodec, std::string& argReply) {
        if (!writing) return true;
        if (argSession.is_cancelled() || !argOwner.background_life_allowed()) return false;
        if (argCodec.opening().serial != writeOpening) {
            cancelWrite();
            return true;
        }
        const bool expired = Clock::now() >= writeDeadline;
        if (!expired && !writing->done.load(std::memory_order_acquire)) return true;
        auto outcome = !expired && writing->outcome ? *writing->outcome : std::string{"unknown"};
        const auto action = currentWrite;
        cancelWrite();
        argReply = argCodec.life_write(action, std::move(outcome));
        return !argReply.empty();
    }

    // Only snapshot-v1 joins enrollment to a unique acknowledged actor by full form AND plugin.
    // A missing snapshot is never evidence, even if the display name and form match.
    template<class Receipt>
    static std::uint64_t wheelSlot(const BglPage& page, const Receipt& context, const core::RuntimeSnapshot& now,
                                   const integration::PromptTarget& original, const integration::PromptTarget& target) {
        using Panels = MenuPanels<Receipt>;
        if (now.variant() != core::RuntimeVariant::flat || page.rows.size() != page.actors.size()) return 0;
        const auto form = original.form_id;
        const auto& actors = now.actors();
        const auto it = std::ranges::find(actors, form, &core::ActorSnapshot::form_id);
        if (!original.session.same_owner(target.session) || target.session.is_cancelled() ||
            target.session.generation() != now.generation() || !Panels::matches(context, now) ||
            original.playthrough_id != context->playthrough_id || form == now.player().form_id() || form == 0x14 ||
            it == actors.end() || std::ranges::count(actors, form, &core::ActorSnapshot::form_id) != 1 ||
            !it->alive() || it->disabled() || !original.matches(*it) || !target.matches(*it) ||
            !Panels::placed(context, {form, original.base_form_id, original.origin_plugin, original.base_origin_plugin, {}}))
            return 0;
        const auto& plugins = now.loaded_plugins();
        const auto loaded = [&](std::uint32_t id, const std::string& plugin) {
            return core::plugin_local_form_id(id, plugin, plugins) &&
                std::ranges::count(plugins, plugin, &core::LoadedPlugin::name) == 1 &&
                std::ranges::count_if(plugins, [&](const auto& entry) {
                    return entry.light ? (id >> 12) == (0xFE000U | entry.partial_index) : (id >> 24) == entry.compile_index;
                }) == 1;
        };
        if (!loaded(form, original.origin_plugin) || !loaded(original.base_form_id, original.base_origin_plugin)) return 0;

        const auto expected = core::runtime_form_text(form);
        const auto local = [](std::string_view id) { return id.substr(id.starts_with("0xFE") ? 7 : 4); };
        std::uint64_t slot{};
        for (std::size_t i = 0; i < page.rows.size(); ++i) {
            const auto& row = page.rows[i];
            const auto& id = row.find("form")->as_string();
            // Another index with the same local ID could be an old enrollment after a load-order change.
            if (local(id) != local(expected)) continue;
            const auto* snapshot = row.find("snapshot");
            if (slot || id != expected || !snapshot || snapshot->is_null()) return 0;
            slot = i + 1;
        }
        return slot;
    }

    // A busy receipt lock postpones publication. A revoked grant retires even an idle displayed page.
    template<class Owner, class Codec, class Resolve>
    bool poll(Owner& argOwner, const core::CancellationToken& argSession, const Codec& argCodec, std::string& argReply, Resolve resolve) {
        if (!currentAction.request) return true;
        if (argSession.is_cancelled() || !argOwner.background_life_allowed() || argCodec.opening().serial != currentRead.opening ||
            argCodec.opening().generation != argSession.generation()) return false;
        const auto current = argOwner.diary_receipt(argSession);
        if (!current) return !pending || Clock::now() < deadline;
        if (*current != receipt) return false;
        if (!pending) return true;
        const bool expired = Clock::now() >= deadline;
        if (!expired && !pending->done.load(std::memory_order_acquire)) return true;
        auto result = pending;
        std::uint64_t slot{};
        if (!expired && result->page && !currentAction.slot && !result->page->rows.empty()) {
            slot = resolve(*result->page, *current);
            if (pending != result) return true;
            const auto latest = argOwner.diary_receipt(argSession);
            if (!latest) return Clock::now() < deadline;
            if (argSession.is_cancelled() || !argOwner.background_life_allowed() ||
                argCodec.opening().serial != currentRead.opening || latest != current ||
                Clock::now() >= deadline) return false;
        }
        cancel();
        if (!expired && result->page) {
            auto& page = *result->page;
            // The bridge never reuses a ticket within an opening. History keeps this roster binding.
            if (!currentAction.slot)
                currentAction.roster = std::to_string(currentRead.opening) + "/" + std::to_string(currentAction.request);
            argReply = argCodec.life_page(currentAction, true, std::move(page.rows), currentRead.page, page.more, slot);
            if (!argReply.empty()) {
                if (!currentAction.slot) actors = std::move(page.actors);
                revision = std::move(page.revision);
                more = page.more;
            }
        }
        if (argReply.empty()) argReply = argCodec.life_page(currentAction, false, {}, 0, false);
        return !argReply.empty();
    }
};

}  // namespace synth::client
