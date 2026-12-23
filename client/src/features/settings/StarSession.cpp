// Serialize flat switch and Common work on the session network lane.
#include "StarSession.h"

namespace synth::client {
namespace {
constexpr auto limit = core::RuntimeGeneration::maximum_wire_value;

bool matches(NativeStars::Owner argLive, const NativeStars::Owner& argOwner) {
    argLive.edit = argOwner.edit;
    return argLive == argOwner && argLive.publication && argLive.paired;
}
}  // namespace

struct StarSession::Work {
    Kind kind;
    Id serial;
    Deadline end;
    core::CancellationSource stop;
    std::shared_ptr<NativeGlobals> snapshot{};
    json::Value::Object expected{};
    Reply reply{};
    std::atomic_size_t active{};
};

StarSession::StarSession(tasks::TaskLanes& argLane, std::atomic_size_t& argGlobalsWrites,
    std::atomic_size_t& argProfileWrites, Token argSession, Current argCurrent, Exchange argExchange)
    : lane(argLane), globalsWrites(argGlobalsWrites), profileWrites(argProfileWrites),
      session(argSession), sample(std::move(argCurrent)), exchangeRequest(std::move(argExchange)) {}

bool StarSession::current(Id argOpening) const {
    return !pending && globals && !session.is_cancelled() && owner.opening == argOpening &&
        matches(sample(), owner);
}

void StarSession::abandon() {
    if (!pending) return;
    pending->stop.cancel();
    codec.cancel(pending->serial);
    if (pending->kind == Kind::change) reconcile = true;
    if (pending->kind == Kind::save) switchUnknown = true;
    view.display = 0;
}

void StarSession::close() {
    abandon();
    codec.retire();
    globals.reset();
    negotiated = false;
    view.positions.reset();
    view.favoriteKeys.reset();
    view.starMode = NativeStars::Mode::positions_v1;
    view.display = 0;
    // Retain the draft for this publication only. A new opening needs its own negotiation.
}

bool StarSession::read(Id argOpening, Id argRequest, Deadline argEnd) {
    auto live = sample();
    if (pending || globalsWrites || profileWrites || session.is_cancelled() || !live.paired ||
        !live.publication || live.generation != session.generation().value() ||
        live.opening != argOpening || !argOpening || argOpening > limit || !argRequest ||
        argRequest > limit || argOpening < lastOpening ||
        (argOpening == lastOpening && argRequest <= lastRequest)) return false;
    close();
    auto previous = owner;
    previous.opening = live.opening;
    if (!matches(live, previous)) view = {};
    live.edit.clear();
    owner = live;
    lastOpening = argOpening;
    lastRequest = argRequest;
    return submit(Kind::read, argEnd);
}

bool StarSession::edit(Id argOpening, Id argBase, std::string argBits) {
    if (!current(argOpening) || globals->request != argBase || globals->edit.empty() ||
        !NativeGlobals::validCode(argBits)) return false;
    // Explicitly editing after a conflict rebases against the displayed stored switches.
    view.baseline = view.observed;
    view.conflict = false;
    view.draft = std::move(argBits);
    return true;
}

bool StarSession::save(Id argOpening, Id argBase, Deadline argEnd) {
    if (!current(argOpening) || globals->request != argBase || argBase >= limit ||
        view.conflict || view.draft == view.baseline || fenced()) return false;
    return submit(Kind::save, argEnd);
}

bool StarSession::stars(Id argOpening, Deadline argEnd) {
    return current(argOpening) && negotiated && submit(Kind::stars, argEnd);
}

bool StarSession::change(Id argOpening, Id argDisplay, NativeStars::Change argChange, Deadline argEnd) {
    return current(argOpening) && negotiated && argDisplay && argDisplay == view.display &&
        submit(Kind::change, argEnd, std::move(argChange));
}

bool StarSession::submit(Kind argKind, Deadline argEnd, std::optional<NativeStars::Change> argChange) {
    using namespace tasks;
    if (globalsWrites || profileWrites || serial >= limit || argEnd <= NativeStars::Clock::now()) return false;
    const bool star = argKind == Kind::stars || argKind == Kind::change;
    const bool saving = argKind == Kind::save;
    auto work = std::shared_ptr<Work>(new Work{argKind, ++serial, argEnd, core::CancellationSource(session)});
    std::string body;
    if (star) {
        auto request = codec.begin(owner, serial, argEnd, std::move(argChange));
        if (!request) return false;
        body = std::move(*request);
        view.display = 0;
    } else {
        auto& snapshot = work->snapshot;
        snapshot.reset(new NativeGlobals{owner.opening, owner.generation, lastRequest + saving});
        work->expected = {{"type", saving ? "settings.globals.save.v1" : "settings.globals.v1"},
            {"opening", owner.opening}, {"request_id", serial}, {"generation", owner.generation},
            {"context_sequence", owner.sequence}, {"session_id", owner.session},
            {"playthrough_id", owner.playthrough}, {"context_request_id", owner.context}};
        auto payload = work->expected;
        if (saving) {
            auto command = snapshot->owner();
            command.emplace_back("base", lastRequest);
            command.emplace_back("switches", view.draft);
            if (!snapshot->accept(json::write(command), globals.get())) return false;
            payload.emplace_back("expected", snapshot->expected);
            payload.emplace_back("switches", snapshot->switches);
            ++lastRequest;
            auto positions = view.positions;
            auto favoriteKeys = view.favoriteKeys;
            const auto starMode = view.starMode;
            close();
            view.positions = std::move(positions);
            view.favoriteKeys = std::move(favoriteKeys);
            view.starMode = starMode;
        }
        body = json::write(payload);
    }
    pending = work;
    TaskLanes::Task exchange = [work, live = sample, bound = owner, send = exchangeRequest,
                                request = std::move(body)](const Token& token) {
        if (token.is_cancelled() || !matches(live(), bound) || NativeStars::Clock::now() >= work->end ||
            request.size() > 1024) return;
        auto reply = send(Request{request, token, bound, work->kind, work->end});
        if (reply.second.size() <= 12288 && !token.is_cancelled() && matches(live(), bound))
            work->reply = std::move(reply);
    };
    if (saving || argKind == Kind::change)
        exchange = TaskLanes::track_activity(globalsWrites, std::move(exchange));
    // Keep the counter alive through task destruction, including discard and session teardown.
    struct Queued {
        std::shared_ptr<Work> keepAlive;
        TaskLanes::Task tracked;
        void operator()(const Token& token) const { tracked(token); }
    };
    Queued task{work, TaskLanes::track_activity(work->active, std::move(exchange))};
    if (lane.try_submit("network", TaskClass::background, argEnd, work->stop.token(),
            std::move(task)) == SubmitResult::accepted) return true;
    abandon();
    pending.reset();
    return false;
}

std::optional<StarSession::View> StarSession::pump() {
    auto work = pending;
    if (!work) {
        if (globals && (session.is_cancelled() || !matches(sample(), owner))) close();
        return {};
    }
    const auto valid = [&] {
        return !work->stop.token().is_cancelled() && serial == work->serial &&
            matches(sample(), owner) && NativeStars::Clock::now() < work->end;
    };
    if (!valid()) close();
    if (work->active.load() != 0) return {};
    pending.reset();
    if (!valid()) return {};
    const auto& [status, body] = work->reply;
    if (!work->snapshot) {
        auto result = codec.finish(owner, work->serial, status, body);
        atCapacity = work->kind == Kind::change && status == 422;
        if (!result) {
            if (work->kind == Kind::change) reconcile = true;
            negotiated = false;
            codec.retire();
            return {};
        }
        reconcile = false;
        view.starMode = result->mode;
        if (result->mode == NativeStars::Mode::keys_v2) {
            view.favoriteKeys = std::move(result->keys);
            view.positions.reset();
        } else {
            view.positions = std::move(result->positions);
            view.favoriteKeys.reset();
        }
        if (work->kind == Kind::stars) view.display = serial;
        return view;
    }

    const bool saving = work->kind == Kind::save;
    if (saving) switchUnknown = true;
    if (status != 200) return {};
    auto snapshot = work->snapshot;
    try {
        // Validate the optional acknowledgement as one more exact echo. Keep the
        // ordinary decoder strict and never publish the acknowledgement to the page.
        std::string offer;
        auto offerMode = NativeStars::Mode::positions_v1;
        if (!saving) {
            auto reply = json::parse(body, {12288, 3, 128, 60, 80});
            if (reply.find("stars")) {
                if (!reply.find("edit")) return {};
                const auto& stars = reply.find("stars")->as_string();
                constexpr std::string_view prefixV2 = "independent-v2:";
                constexpr std::string_view prefixV1 = "independent-v1:";
                if (stars.starts_with(prefixV2)) {
                    if (!reply.find("favorites_keys")) return {};
                    offer = stars.substr(prefixV2.size());
                    offerMode = NativeStars::Mode::keys_v2;
                } else if (stars.starts_with(prefixV1)) {
                    if (!reply.find("favorites")) return {};
                    offer = stars.substr(prefixV1.size());
                    offerMode = NativeStars::Mode::positions_v1;
                } else {
                    return {};
                }
                if (offer.size() != 64 || offer.find_first_not_of("0123456789abcdef") != offer.npos ||
                    offer == reply.find("edit")->as_string()) return {};
                work->expected.emplace_back("stars", stars);
            }
        }
        auto projection = json::parse(snapshot->decode(body, work->expected));
        const auto bits = NativeGlobals::encode(*projection.find("values"));
        if (!valid()) return {};
        if (!snapshot->edit.empty() && snapshot->edit == lastEdit) return {};
        // The switch stamp stays in the snapshot. The codec sees only the negotiated offer.
        revision = projection.find("revision")->as_string();
        owner.edit = offer.empty() ? snapshot->edit : offer;
        if (!saving && !owner.edit.empty()) {
            if (!offer.empty() && !codec.acknowledge(owner, work->serial, offerMode)) return {};
            negotiated = !offer.empty();
            view.starMode = offerMode;
            switchUnknown = false;
        }
        if (reconcile && !negotiated) return {};
        if (!owner.edit.empty()) lastEdit = snapshot->edit;
        if (saving) switchUnknown = false;
        if (saving || view.draft == view.baseline || view.draft == bits)
            view.draft = view.baseline = bits;
        view.base = snapshot->request;
        view.editable = !owner.edit.empty();
        view.observed = bits;
        view.conflict = bits != view.baseline;
        if (auto favoriteKeys = projection.find("favorites_keys")) {
            std::vector<std::string> parsed;
            parsed.reserve(favoriteKeys->as_array().size());
            for (const auto& item : favoriteKeys->as_array()) parsed.push_back(item.as_string());
            view.favoriteKeys = std::move(parsed);
            view.positions.reset();
            view.starMode = NativeStars::Mode::keys_v2;
        } else if (auto positions = projection.find("favorites")) {
            view.positions = positions->as_string();
            view.favoriteKeys.reset();
            view.starMode = NativeStars::Mode::positions_v1;
        }
        globals = std::move(snapshot);
        return view;
    } catch (const std::exception&) {
        return {};
    }
}

}  // namespace synth::client
