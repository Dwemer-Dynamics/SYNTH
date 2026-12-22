// One bound Settings opening. Only Work crosses to the network worker.
#pragma once

#include "KnownNpcCodec.h"
#include "core/cancellation.hpp"
#include <algorithm>
#include <chrono>
#include <optional>
#include <random>

namespace synth::client {

template<class Receipt, class Grant>
class KnownNpcDirectory final {
    using Codec = KnownNpcCodec;
    using Token = core::CancellationToken;

public:
    using Clock = std::chrono::steady_clock;
    using Time = Clock::time_point;

    // diary_receipt distinguishes contention from a confirmed null publication.
    struct Sample {
        std::optional<Receipt> receipt;
        Grant grant;
        Token session;
        std::uint64_t opening{};
        bool allowed{}; // Bound, focused, direct flat paired reader.
    };

    struct Row {
        std::string handle, label;
        const Codec::Item* card{}; // v3 only: the decoded card, owned by the same Answer.
    };
    struct View {
        enum class State { unavailable, pending, page, detail } state{};
        std::vector<Row> rows;
        std::uint64_t total{};
        std::optional<std::uint32_t> profile{}; // Absent for v1, zero for v2 All.
        std::vector<Codec::Choice> choices{};
        bool overflow{};
        bool cards{};
        std::shared_ptr<const void> owner{}; // Keeps Row::card alive.
    };

    struct Work {
        Receipt receipt;
        Grant grant;
        Token token;
        Time deadline;
        Codec::Request request;
        std::string body;

        struct Answer {
            std::optional<Codec::Result> decoded;
            std::vector<Row> rows;
        };

        // Worker publishes once. Empty input also settles failed submission or transport.
        void finish(std::string_view argBytes) const {
            if (token.is_cancelled()) return;
            auto result = std::make_shared<Answer>();
            try {
                result->decoded = Codec::decode(argBytes, request);
                if (const auto* page = std::get_if<Codec::Page>(&*result->decoded)) {
                    std::random_device entropy;
                    for (const auto& item : page->items) {
                        std::string handle;
                        for (int i = 0; i < 4; ++i) {
                            auto word = std::uniform_int_distribution<std::uint32_t>{}(entropy);
                            for (int j = 0; j < 8; ++j, word >>= 4)
                                handle += "0123456789abcdef"[word & 15];
                        }
                        for (const auto& row : result->rows)
                            if (row.handle == handle) throw std::runtime_error{"duplicate handle"};
                        result->rows.push_back({std::move(handle), item.name, request.cards ? &item : nullptr});
                    }
                }
            } catch (const std::exception&) { result->decoded.reset(); }
            answer.store(std::move(result));
        }

        mutable std::atomic<std::shared_ptr<const Answer>> answer{};
    };
    using Job = std::shared_ptr<const Work>;

    explicit KnownNpcDirectory(const Sample& argSample)
        : receipt_(argSample.receipt.value_or(Receipt{})), grant_(argSample.grant),
          session_(argSample.session), opening_(argSample.opening) {
        if (!current(argSample)) close();
    }
    KnownNpcDirectory(const KnownNpcDirectory&) = delete;
    KnownNpcDirectory& operator=(const KnownNpcDirectory&) = delete;
    ~KnownNpcDirectory() { close(); }

    void close() {
        clear();
        receipt_.reset();
        grant_.reset();
    }

    // Drop focus and outstanding work immediately, even before a debounced search.
    void discard() { clear(); }

    static bool supportsProfiles(const Sample& argSample) {
        if constexpr (requires { argSample.grant->knownProfiles; })
            return argSample.grant && argSample.grant->knownProfiles;
        return false;
    }

    // Cards extend the filtered directory and need both grants.
    static bool supportsCards(const Sample& argSample) {
        if constexpr (requires { argSample.grant->knownCards; })
            return supportsProfiles(argSample) && argSample.grant->knownCards;
        return false;
    }

    // A new search cancels detail even if the codec rejects the new query.
    Job page(const Sample& argSample, std::uint64_t argId, std::string argQuery, std::uint64_t argOffset,
             Time argNow = Clock::now(), std::optional<std::uint32_t> argProfile = {}, bool argCards = false) {
        if ((argProfile && !supportsProfiles(argSample)) || (argCards && (!argProfile || !supportsCards(argSample))))
            return {};
        if (!admit(argSample, argId, argNow)) return {};
        clear();
        return start({receipt_->session_id, receipt_->playthrough_id, session_.generation().value(),
                      receipt_->context_request_id, receipt_->sequence, opening_, argId,
                      std::move(argQuery), argOffset, argId, {}, argProfile.has_value(),
                      argProfile.value_or(0), argCards},
                     argNow + std::chrono::seconds{8});
    }

    Job select(const Sample& argSample, std::uint64_t argId, std::string_view argHandle, Time argNow = Clock::now()) {
        if (!admit(argSample, argId, argNow) || view_.state != View::State::page) return {};
        for (std::size_t i = 0; i < view_.rows.size(); ++i) {
            if (view_.rows[i].handle != argHandle) continue;
            auto request = page_;
            request.requestId = argId;
            auto item = items_[i];
            request.pick = item.pick;
            const auto deadline = std::min(expires_, argNow + std::chrono::seconds{8});
            clear();
            selected_ = std::move(item);
            return start(std::move(request), deadline);
        }
        return {};
    }

    // Only the currently retained job can publish. Check ownership even on idle frames.
    View poll(const Sample& argSample, Time argNow = Clock::now()) {
        if (!check(argSample, argNow) || !job_) return view_;
        const auto answer = job_->answer.load();
        if (!answer) return view_;
        if (!answer->decoded) {
            clear();
            return view_;
        }
        try {
            if (const auto* page = std::get_if<Codec::Page>(&*answer->decoded)) {
                page_ = job_->request;
                items_ = page->items;
                view_ = {View::State::page, {}, page->total};
                view_.rows = answer->rows;
                if (page_.filteredVersion) {
                    view_.profile = page_.profile;
                    view_.choices = page->choices;
                    view_.overflow = page->overflow;
                }
                view_.cards = page_.cards;
                view_.owner = answer;
            } else {
                const auto& item = std::get<Codec::Item>(*answer->decoded);
                if (item.pick != selected_.pick || item.name != selected_.name ||
                    item.plugin != selected_.plugin || item.local != selected_.local) {
                    clear();
                    return view_;
                }
                view_ = {View::State::detail, {{{}, item.name + " (" + item.plugin + " " + item.local + ")"}}, 0};
                // Keep the validated placement until discard, expiry or ownership loss.
            }
            child_->cancel();
            child_.reset();
            job_.reset();
            expires_ = argNow + std::chrono::seconds{30};
        } catch (const std::exception&) { clear(); }
        return view_;
    }

    // Called immediately after the frame's disclosure and expiry check.
    const Codec::Item* editor() const {
        return view_.state == View::State::detail ? &selected_ : nullptr;
    }

private:
    Receipt receipt_;
    Grant grant_;
    Token session_;
    std::uint64_t opening_, last_{};
    std::optional<core::CancellationSource> child_;
    Job job_;
    Time expires_{};
    Codec::Request page_;
    std::vector<Codec::Item> items_;
    Codec::Item selected_;
    View view_;

    bool current(const Sample& argSample) const {
        return receipt_ && grant_ && opening_ && argSample.allowed && argSample.opening == opening_ &&
            argSample.grant == grant_ && session_.same_owner(argSample.session) && !session_.is_cancelled() &&
            session_.same_owner(grant_->token) && session_.generation() == receipt_->generation &&
            (!argSample.receipt || *argSample.receipt == receipt_);
    }

    bool check(const Sample& argSample, Time argNow) {
        if (!current(argSample)) { close(); return false; }
        if (!argSample.receipt) { clear(); return false; }
        if (argNow >= expires_) clear();
        return true;
    }

    bool admit(const Sample& argSample, std::uint64_t argId, Time argNow) {
        if (!check(argSample, argNow) || argId <= last_ || argId > 9007199254740991ULL) return false;
        last_ = argId;
        return true;
    }

    Job start(Codec::Request argRequest, Time argDeadline) {
        try {
            auto body = Codec::encode(argRequest);
            child_.emplace(session_);
            job_.reset(new Work{receipt_, grant_, child_->token(), argDeadline, std::move(argRequest), std::move(body)});
            expires_ = argDeadline;
            view_.state = View::State::pending;
        } catch (const std::exception&) { clear(); }
        return job_;
    }

    void clear() {
        if (child_) child_->cancel();
        child_.reset();
        job_.reset();
        page_ = {};
        items_.clear();
        selected_ = {};
        view_ = {};
    }
};

} // namespace synth::client
