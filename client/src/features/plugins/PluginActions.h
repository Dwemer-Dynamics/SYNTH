// Actions other F4SE plugins register through the public mod API (SYNTH_GetExternalAPI version 2). A session that
// starts with at least one registered lists action.plugin and sends the declarations in its init; the server offers
// them to the model, and a chosen one comes back as a plugin_action. The action worker opens a request here, the game
// thread hands it to the registering plugin's callback, and the plugin answers once with complete_action. Only the id,
// the NPC's form ID and one bounded text argument reach the plugin; nothing it returns is run by SYNTH.

#pragma once

#include "integration/synth_external_api.h"

#include <chrono>
#include <condition_variable>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <unordered_map>
#include <vector>

namespace synth {

    class PluginActions {
    public:
        using Clock = std::chrono::steady_clock;

        static constexpr std::size_t LIMIT = 16;
        static constexpr std::size_t MAX_OPEN = 16;
        static constexpr std::size_t DESCRIPTION_LIMIT = 300;
        static constexpr std::size_t ARGUMENT_DESCRIPTION_LIMIT = 200;
        static constexpr std::size_t DETAIL_LIMIT = 200;

        // What the init sends for one registered action.
        struct Declaration {
            std::string id;
            std::string description;
            std::optional<std::string> argument;
        };

        // The action result the worker sends: a synth.action.result.v1 status and detail.
        struct Result {
            std::string status;
            std::string detail;
        };

        // Returns the process-wide registry.
        static PluginActions& get();

        // Any thread: checks and copies one registration. Returns a SYNTH_EXTERNAL_* status.
        std::uint32_t registerAction(const SynthPluginActionV2* argAction);

        // Any thread: a copy of every registration, in registration order.
        std::vector<Declaration> declarations() const;

        // Action worker: opens a request for a registered id. Empty with argRefusal set when the id is unknown or too
        // many requests are open.
        std::optional<std::string> open(std::string_view argId, std::string_view argArgument, std::uint32_t argActorFormId,
                                        std::string& argRefusal);

        // Game thread: hands an open request to its plugin, once. The callback may complete it before returning.
        void dispatch(const std::string& argRequestId);

        // Any thread: the plugin's one answer. Returns SYNTH_EXTERNAL_ACCEPTED or SYNTH_EXTERNAL_INVALID.
        std::uint32_t complete(const char* argRequestId, std::uint32_t argOutcome, const char* argDetail);

        // Action worker: waits for the plugin's answer until argDeadline or argStopped(), then closes the request.
        // A stop returns no result: the turn was cancelled and nothing is sent.
        std::optional<Result> wait(const std::string& argRequestId, Clock::time_point argDeadline,
                                   const std::function<bool()>& argStopped);

        // Action worker: drops a request the game thread never received, so a late complete_action is invalid.
        void close(const std::string& argRequestId);

        // Tests reset the shared registry between cases.
        void resetForTest();

    private:
        struct Registration {
            Declaration declaration;
            SynthPluginActionCallbackV2 callback = nullptr;
            void* context = nullptr;
        };

        // One call waiting for its plugin's answer.
        struct Request {
            std::size_t registration = 0;
            std::uint32_t actorFormId = 0;
            std::string argument;
            bool dispatched = false;
            std::optional<Result> result;
        };

        PluginActions() = default;

        mutable std::mutex mutex_;
        std::condition_variable changed_;
        std::vector<Registration> registrations_;
        std::unordered_map<std::string, Request> requests_;
        std::uint64_t nextRequest_ = 0;
    };

}  // namespace synth
