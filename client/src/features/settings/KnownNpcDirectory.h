// One bound Settings opening. Only Work crosses to the network worker.
#pragma once

#include "KnownNpcCodec.h"
#include "core/cancellation.hpp"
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

    struct Row { std::string handle, label; };
    struct View {
        enum class State { unavailable, pending, page, detail } state{};
        std::vector<Row> rows;
        std::uint64_t total{};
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
        void finish(std::string_view bytes) const {
            if (token.is_cancelled()) return;
            auto result = std::make_shared<Answer>();
            try {
                result->decoded = Codec::decode(bytes, request);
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
                        result->rows.push_back({std::move(handle), item.name});
                    }
                }
            } catch (const std::exception&) { result->decoded.reset(); }
            answer.store(std::move(result));
        }

        mutable std::atomic<std::shared_ptr<const Answer>> answer{};
    };
    using Job = std::shared_ptr<const Work>;

    explicit KnownNpcDirectory(const Sample& sample)
        : receipt_(sample.receipt.value_or(Receipt{})), grant_(sample.grant),
          session_(sample.session), opening_(sample.opening) {
        if (!current(sample)) close();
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

    // A new search cancels detail even if the codec rejects the new query.
    Job page(const Sample& sample, std::uint64_t id, std::string query, std::uint64_t offset,
             Time now = Clock::now()) {
        if (!admit(sample, id, now)) return {};
        clear();
        return start({receipt_->session_id, receipt_->playthrough_id, session_.generation().value(),
                      receipt_->context_request_id, receipt_->sequence, opening_, id,
                      std::move(query), offset, id, {}}, now + std::chrono::seconds{8});
    }

    Job select(const Sample& sample, std::uint64_t id, std::string_view handle, Time now = Clock::now()) {
        if (!admit(sample, id, now) || view_.state != View::State::page) return {};
        for (std::size_t i = 0; i < view_.rows.size(); ++i) {
            if (view_.rows[i].handle != handle) continue;
            auto request = page_;
            request.requestId = id;
            auto item = items_[i];
            request.pick = item.pick;
            const auto deadline = std::min(expires_, now + std::chrono::seconds{8});
            clear();
            selected_ = std::move(item);
            return start(std::move(request), deadline);
        }
        return {};
    }

    // Only the currently retained job can publish. Check ownership even on idle frames.
    View poll(const Sample& sample, Time now = Clock::now()) {
        if (!check(sample, now) || !job_) return view_;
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
            } else {
                const auto& item = std::get<Codec::Item>(*answer->decoded);
                if (item.pick != selected_.pick || item.name != selected_.name ||
                    item.plugin != selected_.plugin || item.local != selected_.local) {
                    clear();
                    return view_;
                }
                view_ = {View::State::detail, {{{}, item.name + " (" + item.plugin + " " + item.local + ")"}}, 0};
                selected_ = {};
            }
            child_->cancel();
            child_.reset();
            job_.reset();
            expires_ = now + std::chrono::seconds{30};
        } catch (const std::exception&) { clear(); }
        return view_;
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

    bool current(const Sample& sample) const {
        return receipt_ && grant_ && opening_ && sample.allowed && sample.opening == opening_ &&
            sample.grant == grant_ && session_.same_owner(sample.session) && !session_.is_cancelled() &&
            session_.same_owner(grant_->token) && session_.generation() == receipt_->generation &&
            (!sample.receipt || *sample.receipt == receipt_);
    }

    bool check(const Sample& sample, Time now) {
        if (!current(sample)) { close(); return false; }
        if (!sample.receipt) { clear(); return false; }
        if (now >= expires_) clear();
        return true;
    }

    bool admit(const Sample& sample, std::uint64_t id, Time now) {
        if (!check(sample, now) || id <= last_ || id > 9007199254740991ULL) return false;
        last_ = id;
        return true;
    }

    Job start(Codec::Request request, Time deadline) {
        try {
            auto body = Codec::encode(request);
            child_.emplace(session_);
            job_.reset(new Work{receipt_, grant_, child_->token(), deadline, std::move(request), std::move(body)});
            expires_ = deadline;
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
