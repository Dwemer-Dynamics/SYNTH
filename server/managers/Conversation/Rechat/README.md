# managers/Conversation/Rechat

## Voice timing

Flat and VR v2 init grants `rechat_timing_enabled` for `speech.rechat_timing.v1` with fresh scenes
and delivery receipts. The route transaction offers `rechat_timing` on an enrolled
Rechat reply up to 160 bytes without Spectator projection, a gesture or a stumble.
An angry line requests `interrupt`, other qualifying lines request `overlap`. Settings >
Conversations › NPCs Interrupt and NPCs Talk Over (`CONVERSATIONS_INTERRUPT`, `CONVERSATIONS_TALK_OVER`, both on by
default) can switch either off; the line then carries no timing and its reply waits. The client
can decline either offer. It waits for a complete action-free response and freshly
validated actors. Admission and heard history still require the original proof.
Unmarked ambient parents have emission-time history and never send a heard receipt.

With the additional capability speech.rechat_prepare.v1, an enrolled ordinary
text or voice input reply can grant rechat_timing = prepare. The server checks the
completed response for actions and the selected policy for random narration.
With `speech.rechat_actions.v1` on both requests, action-enabled profiles and proven action
results may prepare a reply. A parent containing more actions waits. A child containing
actions stays buffered until accepted parent delivery and fresh actor checks. The server
validates the selected actor and live intent at emission and checks parent hearing again
on action result. No new action types are granted.
A rechat_complete status with wait_for_receipt declines before reservation. Only
that refusal allows a fresh serial request after accepted delivery. A prepared round
uses the normal budget. The pending quote stays separate from heard history.
Only a single prepared and enrolled overlap reply can play early. Cuts, text
fallbacks and other responses wait for the exact parent receipt. An unenrollable
prepared line fails closed. The server checks both receipts before crediting the child.

## Manual conversation groups

A flat v2 init with fresh Rechat scenes and `dialogue.manual_group.v1` receives `manual_group`.
Only normal text or audio input can carry `rechat_roster`, one to six distinct actor identities.
The original request fixes the roster for its reply chain. The selector intersects those identities
with original and current hearers. Without a roster an ordinary paired line uses the original hearers
still present. Profile selection never grants hearing. The full hearing context remains available to
history and prompts. Direct input opens no continuation. Older sessions keep their existing routing.

Rechat admission, selection, history, preparation, emission and routes, plus auto chat, player rewrite and auto greeting, moved from lib/.

Files: `auto_greeting.php` `synth_autochat.php` `synth_player_rewrite.php` `synth_rechat_admission.php` `synth_rechat_emission.php` `synth_rechat_history.php` `synth_rechat_prepare.php` `synth_rechat_profile.php` `synth_rechat_routes.php` `synth_rechat_selection.php` 

The matching `lib/` paths are thin `require_once` hooks over these files, so entry points, tools and tests are unchanged. The functions are still global; they move into namespaced classes in later steps.
