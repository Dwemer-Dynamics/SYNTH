// Registry and open requests of plugin actions; see PluginActions.h.

#include "features/plugins/PluginActions.h"

#include "protocol/json.hpp"

#include <cstring>

namespace synth {

    namespace {

        // A mod or action part of an id: a lowercase ASCII letter, then lowercase letters, digits or underscores.
        bool validIdPart(std::string_view argPart, std::size_t argLimit) {
            if (argPart.empty() || argPart.size() > argLimit || argPart.front() < 'a' || argPart.front() > 'z') {
                return false;
            }
            for (const char c : argPart) {
                if (!((c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || c == '_')) {
                    return false;
                }
            }
            return true;
        }

        // "<mod>.<action>", the shape the server's plugin-actions schema accepts.
        bool validId(std::string_view argId) {
            const auto dot = argId.find('.');
            return dot != std::string_view::npos && validIdPart(argId.substr(0, dot), 24) &&
                validIdPart(argId.substr(dot + 1), 32);
        }

        // Text the model or an NPC reads: UTF-8, at most argLimit bytes, no control characters, not only spaces.
        bool validText(std::string_view argText, std::size_t argLimit) {
            if (argText.empty() || argText.size() > argLimit || !json::detail::valid_utf8(argText)) {
                return false;
            }
            bool visible = false;
            for (const char c : argText) {
                const auto byte = static_cast<unsigned char>(c);
                if (byte < 0x20 || byte == 0x7F) {
                    return false;
                }
                if (byte != ' ') {
                    visible = true;
                }
            }
            return visible;
        }

        // A caller's C string, read at most argLimit + 1 bytes so an unterminated buffer is refused, not overrun.
        std::optional<std::string_view> boundedString(const char* argText, std::size_t argLimit) {
            if (!argText) {
                return std::nullopt;
            }
            const auto* end = static_cast<const char*>(std::memchr(argText, 0, argLimit + 1));
            if (!end) {
                return std::nullopt;
            }
            return std::string_view{argText, static_cast<std::size_t>(end - argText)};
        }

    }  // namespace

    PluginActions& PluginActions::get() {
        static PluginActions instance;
        return instance;
    }

    std::uint32_t PluginActions::registerAction(const SynthPluginActionV2* argAction) {
        if (!argAction || argAction->size != sizeof(SynthPluginActionV2) || argAction->reserved != 0 || !argAction->callback) {
            return SYNTH_EXTERNAL_INVALID;
        }
        const auto id = boundedString(argAction->id, 57);
        const auto description = boundedString(argAction->description, DESCRIPTION_LIMIT);
        const auto argument = argAction->argument ? boundedString(argAction->argument, ARGUMENT_DESCRIPTION_LIMIT)
                                                  : std::optional<std::string_view>{};
        if (!id || !validId(*id) || !description || !validText(*description, DESCRIPTION_LIMIT) ||
            (argAction->argument && (!argument || !validText(*argument, ARGUMENT_DESCRIPTION_LIMIT)))) {
            return SYNTH_EXTERNAL_INVALID;
        }
        std::scoped_lock lock{mutex_};
        for (const auto& registration : registrations_) {
            if (registration.declaration.id == *id) {
                return SYNTH_EXTERNAL_INVALID;
            }
        }
        if (registrations_.size() == LIMIT) {
            return SYNTH_EXTERNAL_BUSY;
        }
        Registration registration;
        registration.declaration.id = std::string{*id};
        registration.declaration.description = std::string{*description};
        if (argument) {
            registration.declaration.argument = std::string{*argument};
        }
        registration.callback = argAction->callback;
        registration.context = argAction->context;
        registrations_.push_back(std::move(registration));
        return SYNTH_EXTERNAL_ACCEPTED;
    }

    std::vector<PluginActions::Declaration> PluginActions::declarations() const {
        std::scoped_lock lock{mutex_};
        std::vector<Declaration> result;
        result.reserve(registrations_.size());
        for (const auto& registration : registrations_) {
            result.push_back(registration.declaration);
        }
        return result;
    }

    std::optional<std::string> PluginActions::open(std::string_view argId, std::string_view argArgument,
                                                   std::uint32_t argActorFormId, std::string& argRefusal) {
        std::scoped_lock lock{mutex_};
        std::optional<std::size_t> found;
        for (std::size_t index = 0; index < registrations_.size(); ++index) {
            if (registrations_[index].declaration.id == argId) {
                found = index;
            }
        }
        if (!found) {
            argRefusal = "no loaded plugin registered this action";
            return std::nullopt;
        }
        // An argument the declaration does not take was never offered; refuse it rather than pass it on.
        if (!argArgument.empty() && !registrations_[*found].declaration.argument) {
            argRefusal = "plugin action does not take an argument";
            return std::nullopt;
        }
        if (requests_.size() >= MAX_OPEN) {
            argRefusal = "too many plugin actions are waiting for their plugins";
            return std::nullopt;
        }
        auto requestId = "plugin:" + std::to_string(++nextRequest_);
        requests_.emplace(requestId, Request{*found, argActorFormId, std::string{argArgument}, false, std::nullopt});
        return requestId;
    }

    void PluginActions::dispatch(const std::string& argRequestId) {
        // Copy what the callback needs, then call it unlocked: the plugin may complete the request from inside it.
        SynthPluginActionCallbackV2 callback = nullptr;
        void* context = nullptr;
        std::string actionId;
        std::string argument;
        std::uint32_t actorFormId = 0;
        {
            std::scoped_lock lock{mutex_};
            const auto request = requests_.find(argRequestId);
            if (request == requests_.end() || request->second.dispatched || request->second.result) {
                return;
            }
            request->second.dispatched = true;
            const auto& registration = registrations_[request->second.registration];
            callback = registration.callback;
            context = registration.context;
            actionId = registration.declaration.id;
            argument = request->second.argument;
            actorFormId = request->second.actorFormId;
        }
        SynthPluginActionCallV2 call{sizeof(SynthPluginActionCallV2), actorFormId, argRequestId.c_str(), actionId.c_str(),
                                     argument.c_str()};
        try {
            callback(&call, context);
        } catch (...) {
            // A plugin must not unwind into the game loop; its request then fails like any unanswered one.
            complete(argRequestId.c_str(), SYNTH_PLUGIN_ACTION_FAILED, "the plugin's action handler failed");
        }
    }

    std::uint32_t PluginActions::complete(const char* argRequestId, std::uint32_t argOutcome, const char* argDetail) {
        const auto requestId = boundedString(argRequestId, 64);
        const auto detail = argDetail ? boundedString(argDetail, DETAIL_LIMIT) : std::optional<std::string_view>{""};
        if (!requestId || !detail || (!detail->empty() && !validText(*detail, DETAIL_LIMIT)) ||
            argOutcome > SYNTH_PLUGIN_ACTION_REJECTED) {
            return SYNTH_EXTERNAL_INVALID;
        }
        {
            std::scoped_lock lock{mutex_};
            const auto request = requests_.find(std::string{*requestId});
            if (request == requests_.end() || !request->second.dispatched || request->second.result) {
                return SYNTH_EXTERNAL_INVALID;
            }
            const auto status = argOutcome == SYNTH_PLUGIN_ACTION_SUCCEEDED ? "succeeded"
                : argOutcome == SYNTH_PLUGIN_ACTION_FAILED                  ? "failed"
                                                                            : "rejected";
            request->second.result = Result{status, detail->empty() ? std::string{"the plugin reported "} + status
                                                                    : std::string{*detail}};
        }
        changed_.notify_all();
        return SYNTH_EXTERNAL_ACCEPTED;
    }

    std::optional<PluginActions::Result> PluginActions::wait(const std::string& argRequestId, Clock::time_point argDeadline,
                                                             const std::function<bool()>& argStopped) {
        std::unique_lock lock{mutex_};
        for (;;) {
            const auto request = requests_.find(argRequestId);
            if (request == requests_.end()) {
                return Result{"failed", "plugin action request was lost"};
            }
            if (request->second.result) {
                auto result = std::move(*request->second.result);
                requests_.erase(request);
                return result;
            }
            // Closing the request here makes a late complete_action invalid, so the plugin hears it was too late.
            if (argStopped()) {
                requests_.erase(request);
                return std::nullopt;
            }
            if (Clock::now() >= argDeadline) {
                const bool dispatched = request->second.dispatched;
                requests_.erase(request);
                return Result{"timed_out", dispatched ? "the plugin did not report its action in time"
                                                      : "plugin action expired before the game ran it"};
            }
            changed_.wait_for(lock, std::chrono::milliseconds{10});
        }
    }

    void PluginActions::close(const std::string& argRequestId) {
        std::scoped_lock lock{mutex_};
        requests_.erase(argRequestId);
    }

    void PluginActions::resetForTest() {
        std::scoped_lock lock{mutex_};
        registrations_.clear();
        requests_.clear();
        nextRequest_ = 0;
    }

}  // namespace synth
