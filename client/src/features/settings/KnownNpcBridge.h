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
        std::optional<std::uint32_t> profile;
        bool cards{};
        try {
            message = json::parse(argBytes, {1024, 2, 64, 1, 9});
            const auto& fields = message.as_object();
            if (fields.size() < 5 || fields[0].first != "type" || fields[0].second.as_string() != type ||
                fields[1].first != "opening" || fields[1].second.as_string() != opening_ ||
                fields[2].first != "generation" || fields[2].second.as_string() != generation_ ||
                fields[3].first != "request" || fields[4].first != "action") return {};
            const auto id = fields[3].second.as_uint64();
            if (id <= last_ || id > 9007199254740991ULL) return {};
            const auto& action = fields[4].second.as_string();
            if (action == "page") {
                if ((fields.size() < 7 || fields.size() > 9) || fields[5].first != "query" || fields[6].first != "offset" ||
                    fields[6].second.as_uint64() > 100000) return {};
                // Cards are opt-in from the view, so an older script never receives sixteen rows.
                if (fields.size() == 9) {
                    if (fields[8].first != "cards" || !fields[8].second.as_bool() ||
                        !Directory::supportsCards(argSample)) return {};
                    cards = true;
                }
                if (fields.size() >= 8) {
                    if (fields[7].first != "profile" || !Directory::supportsProfiles(argSample)) return {};
                    const auto& selector = fields[7].second;
                    if (selector.is_null()) {
                        profile = 0;
                    } else {
                        const auto value = selector.as_uint64();
                        if (!value || value > 2147483647) return {};
                        profile = static_cast<std::uint32_t>(value);
                    }
                }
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
            return directory_.page(argSample, last_, fields[5].second.as_string(), fields[6].second.as_uint64(),
                                   argNow, profile, cards);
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
            for (const auto& row : view.rows) {
                json::Value::Object out{{"handle", row.handle}, {"label", row.label}};
                if (view.cards && row.card) {
                    const auto& card = *row.card;
                    out.emplace_back("role", card.role);
                    out.emplace_back("profile", card.profile
                        ? json::Value{static_cast<std::uint64_t>(card.profile)} : json::Value{nullptr});
                    out.emplace_back("favourite", card.favourite);
                    out.emplace_back("locked", card.locked);
                    out.emplace_back("portrait", card.portrait.empty() ? json::Value{nullptr} : json::Value{card.portrait});
                }
                rows.emplace_back(std::move(out));
            }
            reply.emplace_back("state", "page");
            reply.emplace_back("total", view.total);
            reply.emplace_back("rows", std::move(rows));
            if (view.cards) reply.emplace_back("cards", true);
            if (view.profile) {
                reply.emplace_back("profile", *view.profile
                    ? json::Value{static_cast<std::uint64_t>(*view.profile)} : json::Value{nullptr});
                json::Value::Array choices;
                for (const auto& choice : view.choices)
                    choices.emplace_back(json::Value::Object{
                        {"id", static_cast<std::uint64_t>(choice.id)}, {"label", choice.label}});
                reply.emplace_back("choices", std::move(choices));
                reply.emplace_back("overflow", view.overflow);
            }
        } else if (view.state == State::detail) {
            reply.emplace_back("state", "detail");
            reply.emplace_back("label", view.rows.front().label);
        } else {
            reply.emplace_back("state", "unavailable");
        }
        // The codec permits 16 KiB of choices plus six rows on a filtered page, or sixteen cards with thumbnails.
        const auto limits = view.cards ? json::Limits{655360, 4, 32768, 64, 11}
            : view.profile ? json::Limits{24576, 4, 512, 64, 10}
                           : json::Limits{8192, 4, 400, 6, 7};
        auto bytes = json::write(reply, limits);
        displayed_ = view.state;
        return bytes;
    }

    std::uint64_t displayedRequest() const { return last_; }

    // Bind a web handoff to the detail request, never a renderer-supplied actor.
    const KnownNpcCodec::Item* editor() const {
        return !closed_ && displayed_ == State::detail ? directory_.editor() : nullptr;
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
