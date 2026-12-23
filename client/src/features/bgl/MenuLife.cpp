// Keep page selection and cancellation scoped to one flat menu opening.
#include "features/bgl/MenuLife.h"

namespace synth::client {

// Retire only the child read so late completion cannot replace the next page.
void MenuLife::cancel() {
    if (child) child->cancel();
    child.reset();
    pending.reset();
}

// Drop a pending row action's outcome; a sent request cannot be recalled.
void MenuLife::cancelWrite() {
    if (writeChild) writeChild->cancel();
    writeChild.reset();
    writing.reset();
    currentWrite = {};
    writeOpening = 0;
}

// Drop a pending map read; its late answer is never published.
void MenuLife::cancelMap() {
    if (mapChild) mapChild->cancel();
    mapChild.reset();
    mapping.reset();
    currentMap = {};
    mapOpening = 0;
}

MenuLife::~MenuLife() {
    cancel();
    cancelWrite();
    cancelMap();
}

// Forget actor handles and paging state when returning to the launcher.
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
        if (argOpening != currentRead.opening || argAction.roster.empty() ||
            argAction.roster != currentAction.roster) return false;
        next.actor = actors[argAction.slot - 1];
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
