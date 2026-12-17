#include "features/bgl/MenuLife.h"

namespace synth::client {

void MenuLife::cancel() {
    if (child) child->cancel();
    child.reset();
    pending.reset();
}

MenuLife::~MenuLife() { cancel(); }

void MenuLife::back() {
    cancel();
    actors.clear();
    currentAction = {};
    currentRead = {};
    revision.clear();
    more = false;
}

// Resolve the displayed slot before replacing the outstanding read.
bool MenuLife::prepare(const Action& argAction, const core::CancellationToken& argSession, std::uint64_t argOpening) {
    BglRead next{argOpening, argAction.request, 0, {}, {}};
    if (argAction.slot) {
        next.actor = actors[argAction.slot - 1];
        if (argOpening != currentRead.opening) return false;
        if (argAction.direction != "latest") {
            if (pending || revision.empty() || next.actor != currentRead.actor) return false;
            if (argAction.direction == "older" && more) next.page = currentRead.page + 1;
            else if (argAction.direction == "newer" && currentRead.page) next.page = currentRead.page - 1;
            else return false;
            next.revision = revision;
        }
    } else {
        back();
    }
    cancel();
    currentAction = argAction;
    currentRead = next;
    revision.clear();
    more = false;
    deadline = Clock::now() + std::chrono::seconds{18};
    child = std::make_unique<core::CancellationSource>(argSession);
    pending = std::make_shared<Result>();
    return true;
}

}  // namespace synth::client
