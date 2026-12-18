// Portable Settings messages for a single Known opening. Group has its own sequence.
#pragma once

#include "KnownNpcDirectory.h"

namespace synth::client {

template<class Receipt, class Grant>
class KnownNpcBridge final {
    using Directory = KnownNpcDirectory<Receipt, Grant>;
    using State = typename Directory::View::State;
    static constexpr auto type = "settings.known.v1";

public:
    using Sample = typename Directory::Sample;
    using Job = typename Directory::Job;
    using Clock = typename Directory::Clock;
    using Time = typename Directory::Time;

    explicit KnownNpcBridge(const Sample& argSample)
        : directory_(argSample), opening_(std::to_string(argSample.opening)),
          generation_(std::to_string(argSample.session.generation().value())) {}

    // Validate the whole command before advancing the sequence or touching the display.
    Job command(const Sample& argSample, std::string_view argBytes, Time argNow = Clock::now()) {
        if (closed_) return {};
        json::Value message;
        try {
            message = json::parse(argBytes, {1024, 2, 64, 1, 7});
            const auto& fields = message.as_object();
            if (fields.size() < 5 || fields[0].first != "type" || fields[0].second.as_string() != type ||
                fields[1].first != "opening" || fields[1].second.as_string() != opening_ ||
                fields[2].first != "generation" || fields[2].second.as_string() != generation_ ||
                fields[3].first != "request" || fields[4].first != "action") return {};
            const auto id = fields[3].second.as_uint64();
            if (id <= last_ || id > 9007199254740991ULL) return {};
            const auto& action = fields[4].second.as_string();
            if (action == "page") {
                if (fields.size() != 7 || fields[5].first != "query" || fields[6].first != "offset" ||
                    fields[6].second.as_uint64() > 100000) return {};
                const auto& query = fields[5].second.as_string();
                for (std::size_t i = 0; i < query.size(); ++i) {
                    const auto byte = static_cast<unsigned char>(query[i]);
                    if (byte < 32 || byte == 127 ||
                        (i && query[i - 1] == '\xC2' && byte >= 128 && byte <= 159)) return {};
                }
            } else if (action == "detail") {
                if (fields.size() != 6 || fields[5].first != "handle") return {};
                const auto& handle = fields[5].second.as_string();
                if (handle.size() != 32 || handle.find_first_not_of("0123456789abcdef") != std::string::npos)
                    return {};
            } else if (action != "discard" || fields.size() != 5) return {};
        } catch (const std::exception&) { return {}; }

        const auto& fields = message.as_object();
        last_ = fields[3].second.as_uint64();
        const auto& action = fields[4].second.as_string();
        displayed_.reset();
        if (action == "discard") {
            directory_.discard();
            return {};
        }
        displayed_ = State::pending;
        if (action == "page")
            return directory_.page(argSample, last_, fields[5].second.as_string(), fields[6].second.as_uint64(), argNow);
        auto job = directory_.select(argSample, last_, fields[5].second.as_string(), argNow);
        // An unknown handle must not republish the previous page under the new request.
        if (!job) directory_.discard();
        return job;
    }

    // Poll visible views too. Expiry produces one unavailable for the displayed request.
    std::optional<std::string> poll(const Sample& argSample, Time argNow = Clock::now()) {
        if (closed_) return {};
        const auto view = directory_.poll(argSample, argNow);
        if (!displayed_ || view.state == State::pending || view.state == *displayed_) return {};
        json::Value::Object reply{{"type", type}, {"opening", opening_}, {"generation", generation_},
                                  {"request", last_}};
        if (view.state == State::page) {
            json::Value::Array rows;
            for (const auto& row : view.rows)
                rows.emplace_back(json::Value::Object{{"handle", row.handle}, {"label", row.label}});
            reply.emplace_back("state", "page");
            reply.emplace_back("total", view.total);
            reply.emplace_back("rows", std::move(rows));
        } else if (view.state == State::detail) {
            reply.emplace_back("state", "detail");
            reply.emplace_back("label", view.rows.front().label);
        } else {
            reply.emplace_back("state", "unavailable");
        }
        auto bytes = json::write(reply, {8192, 4, 400, 6, 7});
        displayed_ = view.state;
        return bytes;
    }

    // Pending reads and visible names need the full disclosure check on every tick.
    [[nodiscard]] bool needsFullCapture() const {
        return displayed_ && *displayed_ != State::unavailable;
    }

    void close() {
        closed_ = true;
        directory_.close();
    }

private:
    Directory directory_;
    const std::string opening_, generation_;
    std::uint64_t last_{};
    std::optional<State> displayed_;
    bool closed_{};
};

} // namespace synth::client
