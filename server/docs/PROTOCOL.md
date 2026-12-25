# SYNTH protocol contract

## Room rentals

The optional v2 status `room_rental_dialogue` ends follow-up for the matching request and suggests Talk. For Tony, Clair or Yefim, optional detail gives the lowercase placed Fallout4.esm reference for local observation only. It carries no action, fee, lease or receipt. Older clients can use the spoken referral alone.

The optional `actors.positions` vendor read binds up to two participants to a session and generation.
See [vendor chest samples](../managers/BglManager/README.md#vendor-chest-samples) for prompt limits.

The [v2 game RPC contract](../../protocol/v2/README.md#game-rpc-over-the-wake-up-channel-2026-11-20)
reserves `actors.positions.snapshot` for a private flat fixture. Require explicit advertisement in the bound
session. Never substitute `actors.positions`. Normal flat and VR sessions omit the method.

## Flat Known NPC reads

Direct local native POST `/api/v1/settings/known` accepts the
[page and detail bodies](../../protocol/v2/README.md#flat-known-npc-reads) without URL parameters.
Keep the existing native panel and loaded-session checks. No new permission or edit operation.
The server rechecks the page and selected placement before returning a no-store reply.
Reject malformed requests (400), disallowed origins (403), unavailable or changed context
or selection (409) and service failures (503). A refusal is never an empty page.
The [assigned profile format](../../protocol/v2/README.md#assigned-profile-filter)
checks stored assignments before pagination and repeats the check for detail.
A changed or unavailable selection requires a fresh user choice.

## Flat model selection

The [selection messages](../../protocol/v2/README.md#flat-model-selection) use the native
Profiles endpoint. Require direct local management access, `X-Synth-Request: edit-api`,
`X-Synth-Models: selection-v1` and same-origin checks on both read and save. No browser,
proxy or ordinary inspection can obtain a model edit receipt. Missing storage or a conflicting
edit requires a fresh read. These requests never activate assigned memory editing.

## Flat profile editor

The [editor messages](../../protocol/v2/README.md#flat-profile-editor) use the native Profiles
endpoint with `X-Synth-Request: edit-api`, `X-Synth-Profile-Editor: editor-v1`, direct local
management access and same-origin checks. `NativeProfileEditor` binds each request to the current
flat context, then reads, saves, creates or deletes through `EntityEditor`, the web Profiles page's
entity: the same columns, metadata merge, connector locks, slot check, default-profile and
reference refusals and `expected_revision`. A stale revision answers `conflict`; any other refusal
answers `refused` with the editor's message. Both still carry a fresh snapshot.

## Flat NPC editor

The [editor messages](../../protocol/v2/README.md#flat-npc-editor) use the native Profiles
endpoint with `X-Synth-Request: edit-api`, `X-Synth-Npc-Editor: editor-v1`, direct local
management access and same-origin checks. `NativeNpcEditor` binds each request to the current
flat context and resolves the placement with `Npc::editorIdForActor`, as the web NPC handoff does.
A save runs the web NPC editor's PATCH: `CommittedEvents::editNpc` (recorded profile history in
the same transaction) around `EntityEditor::update('npc', ...)`. Inside that locked transaction
it first takes the Globals session guard (`RuntimeContext::guardOpenTransaction`), then compares the
NPC's revision with `expected`. A changed NPC or placement answers
`conflict`; any other refusal answers `refused` with the editor's message. Both carry a fresh
snapshot.

## Flat NPC editor tabs

`NativeNpcTabs` answers the [tab messages](../../protocol/v2/README.md#flat-npc-editor-tabs) for the NPC at the
host's placement. Schedules are `ScheduleEditor::owner` and `::read`, read-only in game.

## Flat NPC editor History

`settings.npc.history.v1` pages `NpcRecentHistory::page` for the NPC (CHIM 4's NpcRecentHistory): the NPC manager's event
types naming it in the loaded playthrough, plus the editor notes it was told. `settings.npc.history.add.v1` is CHIM 4's
Add Event: `NpcEditorEvent::create` for the NPC alone, written by `NpcEditorEventDao::write` with this flat context as its
save scope (an exact current snapshot is required, else refused). `EditorNotes::promptBlock` puts the speaking NPC's newest
notes in its character prompt, read through the loaded save's history ancestry.

## Flat chat Narrator tab

The chat Scene drawer's Narrator tab lists the narrators the save applied. Talk, Talk to NPCs, Make Active,
Retire, Comment On This Scene and the Everyone in the chorus row (`/narrator chorus`, on narrator.conversation.v1) run on
the private narrator protocol, exactly as the `/narrator` commands do. Saving the active narrator selects it again, so the
save takes the new version at once, as in CHIM 4.
Edit Narrators reads and saves the private narrator library through POST `narrator/native`
([messages](../../protocol/v2/README.md#flat-chat-narrator-library)). `NativeNarratorEditor` binds each
request to the current flat context and calls `PrivateNarratorLibrary::read` and `::save`, the Narration page's
own code: the same field limits, the 16-narrator cap and `expected_revision`. A save needs
`X-Synth-Request: edit-api` and direct local management access. A stale revision answers `conflict`; any
other refusal answers `refused` with the library's message. Both still carry the current library.

## Flat Profiles edit fixture

The existing direct flat POST to `/api/v1/settings/profiles` reads `settings.profiles.v1`.
The [candidate exchange](../../protocol/v2/README.md#flat-profile-inspection-and-assigned-memory-flag)
adds no init capability. Keep both changes fixture-only. The direct WinHTTP transport marks
Profiles requests with `X-Synth-Request: edit-api`. The server handler separately negotiates
editable reads and admits `settings.profiles.save.v1` after native, local management and
same-origin checks. Removing the client marker alone leaves the handler able to grant edits.

An older client receives the original unmarked snapshot. An older server ignores the marker,
returns a read-only snapshot and rejects a save (400). Missing management permission denies
saves (403). Before migration 56 or after downgrade, otherwise eligible reads remain read-only.
Saves require the recorded migration and usable grant storage. A missing grant, stale ownership
or a conflicting change can return 409. Treat any unconfirmed
save, including a timeout or 503, as uncertain. Reread before another edit.

## Paired chat menu routes

A flat v2 client may list `menu.profile_scene.v1`. Only an accepted init with that listing returns
`paired_menu_routes: true` in its status. This advertises both POST contracts under `/api/v1/dialogue/`
(`profile` and `scene-note`). Older servers ignore the listing. Missing or false means unavailable.
The grant belongs to that session and generation and expires on cancellation, halt or replacement.
It conveys no permission to edit and says nothing about transport routing. Check direct transport
eligibility and current context independently before using either route.
Portrait reads also require the flat client to list `menu.portrait.v1` and receive `menu_portraits: true`.

The opt-in flat client posts `profile.portrait.missing` to `dialogue/profile` with the same
correlation and placed-actor fields as `profile.portrait.read`. Only a matching successful echo
with `data.missing` equal to boolean true permits automatic upload. Missing support, a null
thumbnail or a failed read grants nothing. A v2 `npc_portrait` capture may include
`only_if_missing: true` on flat only. The server checks both portrait fields under the NPC row
lock and reports HTTP 409 `portrait_exists` if another selection won. Manual captures omit the
field and keep replacement behavior.
Both handlers verify the stored session listing under the current context lock.

A flat v2 client can offer `synth.isolated_render.v1` alongside `media.image.upload`,
`visual_context.capture` and `visual_context.portrait`. Only an accepted init with
`isolated_render: true` permits a manual `npc_portrait` with `perspective: "isolated"`.
The client supplies one 512 by 768 JPEG up to 2 MiB, the exact snapshot target, and no
nearby actors or custom visual key. World fields still match the snapshot for correlation.
This path updates the portrait without scene interpretation, a reaction or an automatic
write. Without a grant the client keeps its existing camera path.

The client rechecks the actor and appearance on the game thread after JPEG encoding.
The media PUT sends `X-SYNTH-Portrait-Session`, `X-SYNTH-Portrait-Generation` and
`X-SYNTH-Portrait-Capture` together. These identifiers bind the uploaded hash to one
pending capture for that session for two minutes. A new capture supersedes the old one.
An identical PUT does not extend the deadline. Claiming the capture consumes the
receipt atomically. An exact retry returns the stored result. Reusing the image for
another isolated capture needs a new upload even when storage deduplicates the bytes.

Optional v2 post-combat companion comments use negotiated participant evidence and
the `companion_combat_comment` trigger. See [the feature contract](COMPANION-COMBAT-COMMENTS.md).
The v1 contract remains unchanged.

## Barter quantity offers

With an enrolled vendor's quantity dialog open on flat Fallout 4, run
`php bin/barter-quote.php SESSION PLAYTHROUGH VENDOR_REF ORIGIN_PLUGIN` from the server directory.
Use the full reference ID (for example `0x0001D16A`) and exact plugin spelling. Exit 0 reports the
selected row, direction, quantity and displayed total at capture. Exit 1 means unavailable.
The observation expires with that selection. It never authorizes payment, creates a receipt or
updates a stock sample. Older clients, VR and menus without a verified dialog provide no offer.

For a single-item question, flat dialogue can request `actors.positions` with `barter=selection`.
The recent quote shape then describes one focused row at the engine unit price, with age under
30 seconds. This does not require a quantity popup. Earlier peers can still supply popup quotes.
Questions about past purchases use up to four saved, completed Barter receipts for that exact
seller and player. Both inventory deltas are checked again. An absent receipt proves nothing
about vanilla menu trades or current stock.

## Confirmed NPC trade

The optional flat v2 `action.barter` + `action.trade_confirmation` contract lets an NPC offer one stack of one item for caps;
only the player's Yes moves anything. The offer is a `barter` action, every outcome the existing paired transfer receipt. See
[the feature contract](CONFIRMED-TRADE.md) and `protocol/v2/README.md`.

## Actor SPECIAL observations

The optional v2 `context.actor_stats` capability adds seven exact-actor SPECIAL base/current pairs or unknown entries to the bound session snapshot. Clients require the explicit `actor_stats: true` init acknowledgement, including specialized `init_*_accepted` status codes. Wholly unread observations are `unavailable`. Values are never profile fields or generic history. See `protocol/v2/README.md` for the mirrored shape and bounds.

## Actor condition (radiation, addictions, effects, limbs)

The optional v2 `context.actor_condition` capability adds one `actor_states[].actor_condition` object for the
deep-captured actors (the player and the selected NPC): `radiation_percent`, up to eight `addictions`, up to
eight active `effects` (`chem` or `effect`), unique `crippled_limbs` and `truncated`. Clients send it only after
the explicit `actor_condition: true` init acknowledgement, so older servers never see the key and older clients
never send it. Low health and power armor are not repeated: they reuse `health_percent` (when attested) and
`in_power_armor`. See `protocol/v2/README.md` for the mirrored shape and bounds.

The player's Survival needs ride inside the same object as an optional `survival` (capability
`context.actor_condition.survival.v1`, acknowledged as `survival_needs: true`, player row only): `active` from
difficulty 6, and the hunger, thirst and sleep tiers from the Fallout4.esm `HC_HungerEffect`, `HC_ThirstEffect` and
`HC_SleepEffect` actor values. The condition line adds one `survival needs:` clause only while `active` is true.

The server projects at most one condition line for the player and the exact responder
(`managers/ContextManager/ConditionProjector.php`, `ContextManager::situation`): clauses are fixed templates, names are plain
text normalised to 64 characters, deduplicated case-insensitively and capped, the line is capped at 700
characters, and an actor with nothing noteworthy is omitted. The values are copied from the turn's claimed
snapshot only (exact form, origin plugin and playthrough, never a name), are not live and are never written
to a profile or history. A client without the capability still gets low health and power armor. The general
setting `CONDITION_CONTEXT_ENABLED` (Context group, default on) removes the line. Nothing is stored beyond
the existing snapshot and there are no new tables.

Unverified in game: the radiation ratio and the limb rule (limb condition value driven to zero while its
base is positive) have not been compared with the HUD; addictions are recognised by numeric spell type 10
because the pinned CommonLibF4 only forward-declares the enum; the VR adapter does not read the active-effect
list and reports `truncated: true`; chems are alchemy-item sources that are not food.

## Read-only Interact comparison

The native exchange route also accepts separate interact.offer.v1 and interact.compare.v1
reads under the player-exchange schema. Both require the Exchange publication and grants
plus action.check_inventory and action.player_item_inventory. Compare requires the published
player’s single matching unequipped base, plugin and count. Amount cannot exceed that count.
The server echoes the stack binding. Only the game can verify the unique ID and lifetime.
The result is a local comparison of base counts. Neither read permits transfer or trade.

## Installed generic gift menu

The shared wording check is installed for every NPC. Named offers such as
"take my pistol", "grab the submachine gun from my pack" or
"I have a gift for you, a laser musket" use TakeItemFromPlayer.
The coordinated candidate adds a separate flat v2 generic offer route:
"I have a gift for you" exposes OpenInventory with empty model arguments. A
trailing address matching the captured NPC's name also uses OpenInventory.
The server binds the captured NPC performer and Player target itself.

The menu requires action.open_inventory plus action.gift_menu_inventory and the
existing paired-transfer/inventory/turn ownership dependencies. Only
init_gift_menu_inventory_accepted grants client readiness. Older ACKs and VR
cannot open this menu through SYNTH. Existing separately negotiated actions retain
their readiness under the higher ACK.

The owned Papyrus ticket calls the engine Actor.OpenInventory(True) API, using
only captured form IDs and rechecking cancellation/cell/actor state. The native
adapter confirms ContainerMenu belongs to the exact NPC, waits for closure within
the original bounded two-minute window, and verifies complete paired inventory
conservation. Queueing the script and opening an empty menu are not received gifts.
The normal UI controls item choice; SYNTH does not remove/add items itself.

The existing paired action receipt carries the final Player/NPC inventories.
Conserved actual donations become synth.player-gift-batch.v1 facts, including any
NPC items taken in the same exchange so the model can judge the whole interaction.
Empty, unobserved, wrong-owner, failed or cancelled exchanges award no gift facts.
The existing personality-based relationship evaluator accepts the batch and
deduplicates by action ID. No fixed gratitude/caps-price bonus is assigned.

The coordinated DLL, PEX and backend update is installed and hash verified.
Automated validation remains separate from the required flat gameplay check. The older Jun post-transfer
continuation cancellation still has no saved personal appraisal; this change does
not weaken cancellation or saved-frontier rules to force one.


## Player-pack gifts (installed flat; gameplay pending)

`take_item_from_player` / `TakeItemFromPlayer` accepts an explicitly offered item
from the captured player into the addressed NPC's inventory. Flat protocol v2
requires `action.take_item_from_player`, `action.player_item_inventory` and the
paired transfer/inventory/turn ownership dependencies. Only
`init_player_item_inventory_accepted` grants client readiness. Older ACKs and VR
cannot execute it; the new ACK preserves separately advertised existing contracts.
Server bootstrap registers this action on existing catalogs through the versioned
action migration and preserves saved action overrides.

NPC actor and Player target retain dialogue roles. Physical receipt inventories
are Player donor and NPC recipient. Exact observed item/quantity, stack/quest
ownership, native cancellation, loaded participants, deadline and conservation
checks apply. Equipped player gear is excluded; caps retain their own contract.
Direct input text or its owner-bound raw speech transcription must identify
one observed stack and its quantity (one when omitted). The server compares
those terms with the proposed action. A shorthand name must resolve uniquely,
and a pronoun by itself cannot authorize a transfer. Rechat, action-result
continuations and narrator input cannot authorize a new player-pack debit.

A successful, accepted, conserved paired handoff produces `synth.player-gift.v1`
facts. Offers, failures and unknown inventory counts do not establish gifts.
The recipient's save-scoped biography and dynamic personality/goals are frozen
with dedicated relationship evidence. The model judges practical/sentimental
value and may choose positive, negative or zero change; no fixed price, NPC bonus
or automatic maximum affinity is assigned. Existing relationship bounds, locks,
saved frontiers and history ownership remain in force. One action owns one gift
evaluation even if a receipt is retried under another request ID.

Automated client, protocol and disposable-database checks are separate from the
pending flat gameplay test: ask Jun to take an unequipped weapon from your pack,
then verify both inventories, the receipt and his personal reaction.


## Locally installed player caps payment (2026-09-08)

The maintained server now implements `take_caps_from_player` with a separately
acknowledged `action.player_caps_inventory` contract. NPC performer and player
target remain stored dialogue roles; the paired inventory receipt instead names
the player donor and NPC receiver. Only the player's observed exact currency can
authorize the required integer amount. Read-only rechat cannot issue payment.
See the [player payment wire contract](../../protocol/v2/README.md) for dependencies,
receipt ownership, agreement semantics and compatibility limits. The matched flat
client08f5d2d and compatible servercd59050/c020de9 are locally installed; the HTTP
endpoint returns the exact player-payment ACK. Client readiness and paired receipt
forwarding are tested against lower/malformed ACKs and reinitialization. This is
source, synthetic-pipeline and deployment proof, not manual game acceptance.

## Current transfer status (2026-09-08)

Equipment, Consume, paired GiveItemTo and GiveCapsTo are locally installed in
the matched flat client/server candidate. Manual gameplay acceptance remains open.
Older staged notes below are historical. Caps require flat v2, their exact
init_caps_inventory_accepted acknowledgement and all paired-transfer dependencies.
Read-only rechat cannot issue mutations through either catalog fallback or direct
emission. See the retired parity ledger ([handoff](HANDOFF.md#retired-ledgers)) for builds, hashes and outstanding flat/VR gates.

## Staged post-action inventory receipts (2026-09-08)

SOURCE ONLY / NOT ENABLED. A v2 action_result event may carry the tagged
synth.action.result.v2 result with a closed inventory object: canonical actor,
items and complete/partial/unavailable observation. Unavailable requires no rows.
The existing v1 result remains valid and unchanged. The extension requires
action.inventory_observation, dialogue.turn_ownership and a positive original
context_sequence. More than 32 rows additionally requires flat or VR 1.2.72 context.inventory_512;
512 rows is the maximum and the existing request-byte limit still applies.

The server binds observations to the stored EquipItem/UnequipItem intent, its
canonical actor/playthrough, parent request, turn, generation, context, lane and
capabilities, with an active runtime/turn and non-retired intent. Exact repeats are
idempotent; conflicting observations cannot overwrite the first terminal result.
The original context snapshot is never rewritten.

The plugin does NOT yet advertise this capability. Its forwarding path and ordinary
action-chain prompt/CheckInventory/client inventory views are now source-connected.
Receipt admission reads the original context; consumers overlay only accepted exact
ancestry (64 actions / 8 MiB maximum), without changing original snapshots.
Cross-rechat ancestry, explicit readiness and full-main/model acceptance remain pending.
Wire/database tests do not establish end-to-end AI freshness or gameplay acceptance.

## Server-only rechat route evidence (2026-09-07)

Native v2 turn-owned dialogue now persists independent emitted route evidence
in synth_meta.response_routes (schema 20260907001). It does not add response
wire fields: the client still receives the existing closed dialogue payload.
Route rows alone do not prove a completed parent. The evidence reader verifies
the canonical owner, complete stored response and exact line hashes.
One-child admission, mode/budget selection and readiness acknowledgement are
still pending; dialogue.rechat.ownership remains disabled.

## Staged native rechat parent contract (2026-09-07)

SOURCE ONLY / NOT ENABLED. Protocol v2 capability dialogue.rechat.ownership
requires dialogue.turn_ownership. Rechat triggers using it require paired
reply_to_request_id and reply_to_line_id plus a positive context_sequence.
IDs contain 1-128 ASCII characters: first alphanumeric, then alphanumeric or
._:-. Parent fields are rejected on non-rechat or capability-off requests;
the parent request cannot equal the current request. V1 and capability-off
wire shapes are unchanged.

The client retains the actual eligible Line request/line IDs in one
PendingRechat bundle with its copied actor, snapshot and original context,
turn, generation and cancellation binding. Queue dispatch moves that bundle;
halt, supersession and actor suppression clear it together.

The plugin does not advertise this capability. SynthClient's
uses_rechat_parent_contract checks wire selection, not acknowledged server
support. The server validates the shape but rejects owned rechat with
owned_rechat_not_ready before legacy binding. Schema acceptance is not proof
of a completed parent. Enablement still requires explicit server readiness,
durable emitted routes, completed-parent admission and replay-safe decisions.

## Extended inventory transport (2026-09-06)

V2 flat `context.inventory_512` is explicitly acknowledged by
`init_inventory_512_accepted`. It allows 512 rows per actor under the existing
1 MiB ingress budget; VR 1.2.72 takes it with its VR equipment acknowledgement,
old peers and other VR runtimes keep 32. Trimming stays partial and owned
by the original snapshot. See protocol/v2/README.md for negotiation, byte-budget
and incomplete native/prompt coverage boundaries.

## Native actor-event source contract (2026-09-06)

Optional v2 flat capability `context.actor_events` permits `payload.actor_events`.
The following source contract is extended by the negotiated delivery checkpoint
in protocol/v2/README.md. Flat host capture is wired behind exact native
availability, negotiation and lifecycle ownership; reactions remain unimplemented.

A batch has `batch_id=actor:<positive wire-safe serial>`, nonnegative integer
`age_ms` and 1-32 ordered events. Age measures delivery delay since the bound
scene; each event's immutable `capture_delay_ms` measures original callback to
scene capture (0-2000 ms). Retrying never replaces the scene or refreshes source
time. Batch IDs are scoped to session, generation and playthrough.

Each event carries kind (death/equipped/unequipped), canonical actor identity,
original secondary FormID, optional resolved secondary identity, optional base
item metadata, original reference, uint16 unique ID, capture delay and explicit
player knowledge. An unresolved nonzero killer ID stays nonzero with null identity.
Death carries no reference or unique ID. Its item is null, or the weapon of the
killer's last hit (form_type 43, WEAP) when the flat client remembered that hit
from the killer within 10 s; a hit with no weapon source, another attacker's
last hit or an unresolved form gives null, and VR always sends null. The item rides
`context.actor_events` (the v2 capability list is full), so client and server ship
together: an older server refuses a death item, and the flat client then resends that
batch once without death items and sends none for the rest of the session. Equipment carries no secondary actor;
base item labels do not establish stack counts, consumption or instance identity.

Admission resolves every named identity against exactly one enabled actor state
in the owned context. Only the player's own equip/unequip can claim
`player_equipment`; all other source records remain `unavailable`. Nearby
presence or later line-of-sight is not evidence of witnessing the earlier event.
Actor states remain bounded to 16 and require player/audience membership; bounded
delivery retains all event identities without inventing witness eligibility.

Schema migration 20260906004 adds `synth_meta.actor_event_batches` for raw source.
Source insertion and the player-only `actor_equipment` history projection share
the context transaction. NPC events never enter that projection or eventlog.
Raw actor batches are removed from the shared prompt snapshot, not from stored
evidence. History is player-only, has no inferred location or NPC witnesses, and
obeys the existing context/save frontier. Duplicate batches retain their original
context and age; changed bodies/player identities conflict and roll back. Inactive
or wrong-generation owners cannot persist or reuse a prior batch receipt.

## Native acknowledged player reactions (2026-09-06)

Optional v2 flat dialogue.player_reactions also requires context.player_events.
Only a complete correlated three-line init_player_reactions_accepted handshake
enables it. That marker also acknowledges requested player-history and existing
quest features; init_player_events_accepted still enables history only. v1 and
VR cannot activate or send player reactions.

trigger kind player_reaction carries only actor and event_id (player:<positive
wire-safe serial>). Client narration, game time, visual capture and previous quest
sequence are forbidden. The server derives level_up/combat_end and text from the
original immutable history, exact session/generation/player/playthrough and current
save frontier. A currently active, visible, available audience NPC is required.
The player must be alive, enabled, out of combat, at least the observed level,
and no earlier on the game clock. The current context must have been received
within ten seconds; original capture age plus server elapsed time must be at most
sixty seconds. Retries never refresh the original age.

The first admitted trigger for that owned event ID is the only reaction candidate,
even across different context sequences. Ineligibility returns
player_reaction_suppressed without a model call. Existing levelup/combat_end profile
settings, chance and atomic RPG cooldown still apply. The bound native cue overrides
legacy/custom victory assumptions after prompt loading, without changing policy
extras: combat ending does not prove victory, kills, enemies, weapons or witnesses.
Level-up does not prove a perk, skill, reward or cause.

Client history ACKs can retain up to sixteen independent reaction candidates.
They expire sixty seconds after the original steady-clock observation and are
discarded on identity/timeline discontinuity. History delivery continues when no
speaker exists or reactions are unsupported. Existing owner/crosshair/nearest
active-NPC selection is shared with quest reactions. Worker context must be no
older than two seconds; an accepted queue submission consumes the candidate once.
Normal turn/generation cancellation applies. One-shot responses cannot enqueue
actions or rechat. Flat dispatch is connected; VR remains explicitly gated off.
Source/build/SQL/HTTP validation is not gameplay acceptance.


## Native sampled player history (2026-09-06)

Optional v2 flat context.player_events permits one player_event object on a context
publication. The client must first receive a complete three-line init response with
init_player_events_accepted. This marker also acknowledges any requested quest-event,
quest-tracking and quest-reaction capabilities implemented by this server; older
markers retain their existing meaning and never enable player events. v1 and VR
neither send nor negotiate this extension.

player_event contains event_id (player:<positive wire-safe serial>), kind
(level_up|combat_end|party_changed), before and after states, interval_ms and age_ms. A state has
only positive game_time_ticks, level 1..32767 and boolean in_combat. Times/levels
must not reverse; level_up requires a strict increase, combat_end requires true
then false. interval_ms is positive and age_ms is nonnegative; both are wire-safe
integers. No text, action, victory, kills, weapons or witness claims are allowed.
party_changed (flat only) also carries joined and/or left (at least one, each 1..16
members of form_id, origin_plugin, playthrough_id and display_name, unique, never the
player, same playthrough), copied from periodic scenes. The client remembers up to 16
companions (teammate flag or CurrentCompanionFaction) per load, keeps unloaded ones
for 3 game days, ignores the first 10 s after a load and sends a change once it has
held for one 2 s look. It is history and World Knowledge only, never a reaction.
The envelope's exact player identity owns the transition; native encoding checks
both original samples against that identity, generation and lane.

Delivery attaches original evidence to a newly captured scene, never republishes an
old scene to acquire an event sequence. Workers reject scenes older than two seconds;
transient failures retain the same event identity/facts for another fresh capture.
The client requires a complete context_accepted response before consuming the FIFO
head; game-thread receipts carry exact serial ownership. Terminal rejection is
observable. Sampling stays independent of response work, while delivery is bounded
and yields to current dialogue/input. Unsupported servers leave capture disabled.

Server admission validates the current player/time evidence, writes one immutable
player_event history row under the session transaction/lock, and finalizes its
context/save frontier atomically. Schema migration 20260906003 adds the matching
partial unique index. Same session/generation/playthrough/event ID plus identical
player and facts is a retry; conflicting evidence fails the transaction. age_ms is
delivery metadata rather than event identity, and retries never rewrite the first
insertion age or original save frontier. Event time comes from the original after
sample; location is unspecified and only the player is marked as an observer.
Passive history does not activate NPCs, create model jobs or replace dialogue owners.

Automatic level-up/combat-end reactions are a separate unfinished gate. They must
bind this durable event to a fresh eligible active NPC, deduplicate reaction admission,
apply existing RPG settings/chance/cooldown, and avoid legacy combat prompts that
assume defeated enemies. History admission alone is not gameplay or response proof.

## Native owned quest reactions (2026-09-06)

Optional v2 flat quest_updated requires dialogue.quest_reactions plus context.quest_tracking
and an explicitly negotiated init_quest_reactions_accepted or init_player_events_accepted response. It binds a positive
previous_context_sequence strictly older than the current owned context. No client prose
or visual binding is accepted; the server recomputes the change and speaker eligibility.
v1 and VR do not enable it. See QUEST-REACTIONS.md and protocol/v2 for the full contract.

## Native quest tracking evidence (2026-09-06)

Protocol v2 context quests may carry an optional boolean `tracked`. True and
false are observed player tracking states; omission means unavailable. Explicit
null is invalid on the wire. The field requires the flat lane and negotiated
`context.quest_tracking`; v1 quest schemas remain unchanged. Fallout 4 can track
multiple quests, so this is per quest, not a guessed single selected entry.

The flat adapter copies the pinned CommonLibF4 `QUEST_DATA::flags` kActive bit
inside the existing bounded game-thread journal capture. It does not call
Papyrus, add a hook, spin on a lock, or perform network work. VR leaves the
optional value unset. Tracking participates in immutable snapshot equality, so
toggling it is a journal change even when stage and objective text are unchanged.

For an admitted v2 flat init, the server acknowledges requested support:

| Requested supported capabilities | Status code |
| --- | --- |
| Quest events only | `init_quest_events_accepted` |
| Quest tracking only | `init_quest_tracking_accepted` |
| Both | `init_quest_events_tracking_accepted` |

VR equipment may receive `init_action_inventory_accepted` without any quest grant.
Legacy peers without opt-ins retain `init_accepted`. The client requires the complete
correlated start/status/end acknowledgement and its requested capability before
sending tracking. An older server's quest-events acknowledgement still enables
quest capture, but tracking is stripped from contexts and read-quests results.
Failed initialization clears both acknowledgements.

Server-owned prompt/history projections normalize absent tracking to null and
label it unavailable. History comparison preserves the distinction between null
and false while ignoring JSON object-key order. The original context stays
immutable. Tracking is journal knowledge, not proof that an NPC heard an event.
This does not yet enable automatic quest-reaction dispatch.


## Passive world observations and native history (2026-09-06)

The existing v2 context message can be published without a target, activation or
model request. Both native entry pumps consider changed location/cell/worldspace/
weather/interior labels on their existing two-second background cadence. Clock-only
changes do not trigger passive publication. Admission is single-flight, idle-only,
menu/cancellation/generation-aware and rechecked against newer acknowledged frames.
Ordinary successful context publication acknowledges the same observed state.
Failure does not acknowledge it; later eligible observations may retry. This samples
world facts, not every intervening movement or a proven entry/exit event.

V2 derived world, nearby-item and point-of-interest observations now enter eventlog
and immutable native history in one database statement within context admission's
transaction. Their owner is payload.snapshot_sequence, not the envelope's zero
context_sequence. The referenced snapshot/playthrough and active runtime generation
must exist. World observations belong to the captured player; no Narrator speaker
or NPC visibility is invented. Existing exact-reader and saved-frontier rules apply.
Before admission commits, the new context frontier includes its own derived
observations as well as preceding history. Finalization selects only this exact
session/generation/playthrough/snapshot/request's observation rows while the existing
native-writer lock remains held. Failure rolls back admission; later dialogue,
workers and future observations cannot advance an acknowledged checkpoint.
Loading an older anchor retains its own observations but excludes later branches.
Mutable log edits cannot rewrite that history.
Legacy v1 writes remain unchanged; no old records are backfilled or given guessed
ownership. There is no new wire field, schema migration or product version.

## Captured audience completeness (2026-09-06)

Both context payload versions accept optional `audience_observation`: `complete`,
`partial`, or `unavailable`. Unavailable requires an empty audience. This describes
the exported captured actor set, not every actor in the world and not the separate
player/target state. Missing quality on an old snapshot means partial when its
audience is nonempty, otherwise unavailable; stored history is never rewritten.

The native adapter reports partial when the nearest-64 retention limit omits
actors, handles/identities/positions cannot be resolved, or snapshot construction
rejects a candidate. No process lists/bootstrap means unavailable. An exhaustive
successful empty traversal is complete. Supplemental exact-actor capture and
hearing/participant filtering downgrade completeness when they add/omit identities.
This change does not cap source traversal, change targeting, create departure
events or prove bounded frame time. No actor pointers are retained across frames.

The server preserves the field with its exact context sequence and supplies it
to text/audio/trigger context and the native main prompt. An omission must not be
interpreted as departure, death or world absence. Complete attests only this
capture's discovery set. Deploy server first: older strict servers reject the new
optional field until their coordinated schema/ingress update is installed.

## Current NPC combat target observations

Optional v2 capability `context.combat_targets` permits actor-state `combat_target`.
Its closed fields are `observation` (`identified|none|unavailable`), `actor` (exact
canonical identity with displayed name, or null) and `race` (captured label, or
empty). Identified targets require a live, enabled combat owner, a distinct target
in the same playthrough and a nonzero form ID. None/unavailable carries no identity.
The observation never adds the opponent to audience, witnesses or history readers.

The client sends this field only after a complete correlated v2 init explicitly
acknowledges `combat_targets: true`. An older server leaves it omitted; v1 remains
unchanged. Only the actual response speaker receives its own current observation,
including a prepared NPC different from the scene focus. Generic prompt states and
structured internal/history copies omit the field. Missing or ambiguous frames
render unavailable, without substituting nearby names or older history. See
[COMBAT-TARGETS.md](COMBAT-TARGETS.md) for capture and independent gameplay gates.

## Health and action-point observation availability (2026-09-05)

Actor states accept optional booleans `health_percent_available` and
`action_points_percent_available`, independently. The numeric fields retain
their0..100 wire shape for older payloads; a number is authoritative only when
its corresponding availability flag is explicitly true. Missing flags on older
snapshots are unknown, not proof of a successful read. No history is backfilled.

Native capture emits false with a zero placeholder for a missing definition,
non-finite current/permanent actor value or non-positive denominator. Observed
zero remains true/0. The existing ratio to permanent actor value and0..100 clamping
are unchanged; temporary-effect/full engine percentage semantics are not newly
established by these flags. No additional actor-value engine calls were added.

Saved snapshots retain original numbers/flags. AI prompt projections emit null
for unavailable or legacy-unattested percentages and preserve each independent
flag. Inspect-actor action detail likewise emits null instead of a numeric default
when that snapshot did not attest availability. Selected-NPC detail enrichment
preserves the originally frozen scalar values and flags rather than mixing reads.
Roll out the accepting server before the emitting client; strict older servers
reject unknown optional fields. Both protocol lanes share this additive contract.

The native typed `/talk` prompt adds a `condition` block for the player and the
exact responder only (`managers/PromptManager/Native/synth_condition_prompt.php`). Each value is copied once
from that turn's claimed snapshot as the current/permanent actor value ratio,
clamped to 0-100 percent; the effective HUD maximum is unverified. It is not live,
not a trend, not a cause or visible injury. A row matches
only the exact runtime form ID, origin plugin and playthrough, never a display name.
A missing, duplicate or foreign row, or one attesting neither value, is `unknown`
with nulls; an unattested value is null; an attested zero stays zero. Generic,
`input_audio` and voice routes keep the generic actor-state projection above.


## Faction-list completeness (2026-09-05)

Actor states accept optional `faction_completeness`: `complete`, `partial` or
`unavailable`. This is separate from `faction_observation`, which identifies
the source as effective runtime membership, base-only membership or unavailable.
Complete base-only data does not attest current runtime memberships.
Only complete effective data can support absence from the current faction list.
An unavailable list must be empty and use unavailable observation mode; conversely,
complete/partial requires effective or base_only mode. Both protocol lanes accept
older payloads without this field. Their completeness is interpreted conservatively
as partial when a source was observed, otherwise unavailable; never rewritten in
historical snapshots. Server-first coordinated local deployment is required before
the new client emits this optional field to strict older servers.

Native capture downgrades completeness when invalid entries are omitted or the
32-result cap applies. A failed/nonblocking capture remains unavailable. Current
actor and linked NPC metadata carry completeness alongside factions. Prompt caps
(16 for player/selected NPC,8 for bystanders) also downgrade complete to partial.
Neither incomplete membership nor a base-only empty list means an NPC has no
runtime affiliations. This field is not companion affinity.


## Nearby reference observation quality (2026-09-05)

Both context lanes accept optional nearby_items_observation and
points_of_interest_observation: complete, partial, cached or unavailable. Omitted
legacy quality means partial for nonempty rows and unavailable for empty rows.
Unavailable requires an empty array, but never means there are no nearby objects.

Native completeness covers supported object types in the player's current parent
cell within 4096 game units of the flat camera or VR HMD observer. It is not a scan
of adjacent exterior cells or a line-of-sight guarantee. Each scan visits at most
512 cell-reference entries under a nonblocking try-lock, then processes copied
references on the game thread. Output retains at most 32 items and 16 points of
interest. Scan/output caps or unrepresentable candidates mark the affected lists
partial. Missing cell/identity, bootstrap or lock failure is unavailable. Flat
non-dialogue snapshots explicitly mark retained observations cached, including old
distances/looking-at values; moving cells invalidates that cache.

Saved source payloads remain immutable. Both dialogue and trigger prompt paths
carry quality; their 16-item/12-point caps downgrade complete lists to partial.
Derived event metadata and human-readable summaries retain quality. No historical
event backfill is performed. inspect_surroundings carries the two quality fields
and downgrades completeness at its row/byte budget; successful actor information
does not imply fresh or complete object knowledge. Cached rows remain labeled
cached, not current. Existing per-object weight/value/count/lock estimates and
actual flat/VR capture timing still need separate semantic/gameplay acceptance.


## Active quest observation quality (2026-09-05)

Both context lanes accept optional active_quests_observation: complete, partial,
cached or unavailable. Unavailable requires an empty array but means unknown, not
no quests. Legacy nonempty arrays are partial; legacy empty arrays are unavailable.
Flat dialogue captures use a nonblocking try-lock, at most 128 target entries and
256 objective instances, retaining at most 16 quests. Other flat snapshots label
previously captured quest data cached. Bootstrap and failed lock acquisition are unavailable.

Each quest optionally declares objectives_observation: complete, partial or unavailable.
Unavailable requires zero/empty wire placeholders; prompts expose its count as null.
Objective capture retains at most eight texts per quest and marks bounded or missing
text partial. VR's pinned headers cannot attest displayed objective state/text or
complete non-target discovery: quest lists are partial and objectives unavailable.

Only a complete fresh list replaces the playthrough quest projection. Partial lists
update observed quest identities only; cached, unavailable and legacy empty lists do
not modify it. Unobserved projection rows can therefore remain historical. Request
prompts use the exact immutable saved snapshot and its quality, never that projection.
read_quests refuses cached/unavailable observations as a fresh read. Its 1024-byte
result budget downgrades truncated lists to partial. These limits do not establish
measured game-thread timing or flat/VR gameplay acceptance.


## Inventory observation quality (2026-09-05)

Both protocol lanes accept optional actor-state `inventory_observation`:
`complete`, `partial`, or `unavailable`. An explicit unavailable observation requires
an empty inventory array. New clients always send the field. Older payloads remain
valid and retain their original saved bytes: during prompt construction, missing
quality means partial for nonempty data and unavailable for empty data, never complete.
The server downgrades complete to partial whenever prompt filtering removes an item.

Capture is still game-thread-only with a nonblocking inventory try-lock. Skipped
capture, a missing inventory list or lock contention is unavailable, not observed empty.
A full successful scan may attest complete, including an actually observed empty list.
The scan accepts at most32 items, inspects at most128 entries and64 linked stacks per
entry; truncation, an incomplete stack count or omitted unrepresentable data is partial.
It does not enable deep player capture or add blocking retries.

`check_inventory` returns unavailable when capture is unavailable. Otherwise its
JSON detail carries inventory_observation and truncated. The1024-byte response budget
also downgrades completeness, including when no item fits. Complete-empty and
partial-empty are distinct. Correlated actor, generation, request and result handling
are unchanged. Install the paired server support before the updated client.
This quality contract does not prove gameplay observation, physical visibility or
safety of untested game/runtime combinations.


The byte-identical schemas, payload catalog and golden fixtures live in `protocol/`
in both RANGROO/SYNTH and RANGROO/Synthserver. `protocol/v1` is the compatibility
contract. `protocol/v2/README.md` defines exact request-owned context binding.

The server accepts both versions. Init pins the version to a runtime generation;
there is no silent version downgrade or latest-context fallback for v2. A new
generation is required to change versions or playthrough after context publication.
The coordinated native client now selects v2; older v1 sessions remain supported.

Canonical identities, actions, speech and opaque media keep their v1 schemas. Context
has a dedicated v2 payload schema for optional loaded_context; other leaf payloads
retain v1. v2 event and response envelopes add context_sequence.
Bound requests require an acknowledged positive sequence; init/context/cancel/halt
require zero. All v2 stream lines echo the binding. An action result must also match
its original action request's sequence. Ambiguous speaker names are rejected.

Validation: PHP ingress tests plus the SYNTH client verifier validate both versions;
each version has its own manifest, and CI checks both. Unknown fields, unsupported
versions, invalid bindings and stale/cross-session/runtime-lane work fail closed.
Build/SQL/HTTP evidence is separate from actual Fallout and VR headset acceptance.

Empty halt payloads preserve the JSON object/list distinction through decoding and
canonical persistence: {} is valid, [] is not. Generated action IDs and idempotency
keys include the runtime session and generation so repeated native request counters
in a later process do not collide with a previous session's actions.

The optional v2 dialogue.turn_ownership capability makes turn_id stable across a
logical response chain. A higher acknowledged context sequence can establish a new
root; obsolete rechat/action continuations return superseded_turn. Context publication
alone does not interrupt an owner. The paired native client advertises this capability.
Migration synth_protocol_schema 20260904001 adds owner fields and nullable worker
session attribution. Cancel/Halt/reload are session scoped, and late completion cannot
revive cancelled executions. Provider/response/action/deferred-speech guards enforce
coarse cancellation boundaries; immediate provider abort and legacy persistence
isolation remain unfinished. See protocol/v2/README.md for the exact contract.

Negotiated dialogue.turn_cancel (with dialogue.turn_ownership) permits cancel_request_id
to identify an acknowledged context publication. This cancels its exact logical turn
and prevents a later dialogue claim on the cancelled anchor. Old cancels cannot clear
a newer sequence. Ordinary request IDs and non-negotiated clients remain request scoped.

Optional v2 runtime.retirement lets Halt establish a halted session before init arrives,
covering retirement after a lost initialization acknowledgement. Late same-generation
init cannot revive it; a higher generation can initialize. Unknown-session Halt without
this capability retains its prior rejection. See the mirrored v2 README for limitations.

Optional context.saved_anchor carries the loaded co-save's last acknowledged context.
It is fixed by the first context in a generation and persisted as bounded metadata.
Exact historical resolution requires matching playthrough and runtime lane; missing
anchors remain unavailable. It is not a unique save ID or completed history watermark,
and does not yet scope narrative/memory retrieval or authorize rollback. See v2 README.

## Native PipVision capture ownership (2026-09-05)

Native v2 sessions use `synth.visual_context.capture.v2` with the acknowledged
`context_sequence` and the same `turn_id` as the capture's immutable context.
The client publishes that snapshot before image processing and passes the returned
`capture_id` in its v2 `external_reaction` payload. `synth.visual_context.response.v1`
remains the closed capture-result envelope; its request/turn/generation/capture ID
must all match. Ordinary triggers omit `capture_id`; v1 triggers reject it.

Ingress checks initialized protocol/lane/generation, completed non-cancelled context,
frozen subject and nearby actors, matching observed world values, and supersession.
The v2 world FormID fields stay empty because the snapshot does not attest those IDs.
Completion locks the session and exact capture claim, rechecks ownership, then commits
the description or portrait metadata without holding a transaction during image/model work.

An explicit reaction reads only its successful capture with matching actor, session,
generation, turn and sequence; missing/mismatched captures never select a gallery fallback.
Current and ancestral ambient descriptions require an accepted typed visual result within
the exact snapshot's ordered native history frontier. Both require actor/playthrough/lane
ownership and matching accepted result bytes. A pre-result snapshot cannot import a later
completion in the same generation. Legacy captures are never backfilled.

After a successful image/reaction chain, the client acknowledges another immutable context
to advance the co-save frontier past completion. Pending/failed acknowledgement is reported
without undoing the accepted reply. Capture work registers its context with the independent
turn-cancel lane before image processing. A cancelled anchor blocks late server completion.

Gallery active/delete/lock controls remain respected; locking only extends scene TTL, never
ancestry visibility. These controls are current global policy, not saved description state.

Native description corrections use `ui/api/native_visual_context.php`, separate from the
game protocol. GET takes exact session/generation/context_sequence. Confirmed CSRF-protected
POST additionally takes capture_id, expected_revision and description (nonempty UTF-8,
at most 12000 bytes, or explicit null to restore the original). Names cannot select an actor.
Writes are session-locked, optimistic and refused when a newer unsaved correction exists.
The typed `visual_manual` journal has no game request ID and no dialogue/hearing recipients.
Only subsequent acknowledged snapshots can include the new revision; prior snapshots and
forks keep their earlier state. Hash-checked corrections never mutate the original image
result. Reset is a new revision, not deletion. Legacy gallery edits remain separate.
The native gallery is read-only for description text and directs users to scoped corrections.
Actual capture, correction, acknowledgment, save/load and speech still require manual game proof.

### Native profile refresh ownership

The v2 game envelope is unchanged. Internal profile batches now use
`synth.profile_update_batch.v2` with the exact canonical request and frozen NPC row/actor
links. Requested actors must be in the acknowledged target/audience snapshot; admission
does not register unknown identities. Narrator inclusion is an explicit batch member.
The background processor verifies the persisted completed request/hash and active runtime,
then restores the original context and checks each link before provider work and final writes.
Actor history comes from that actor's saved native frontier. Narrator history uses the
canonical player's recorded visibility, including snapshots without a selected NPC; it
does not read omniscient global speech.
The provider runs outside the database transaction; final profile/Narrator writes acquire
the native session lock and reject old generations. NPC rows are locked while the original
link is rechecked. Request and connector globals are restored after processing.

Legacy non-native batches and newly queued explicit v1 batches keep their legacy path.
Old native-looking batches without enough ownership evidence are refused, not reassigned
to the current session; request a fresh native refresh.

Schema 20260905023 adds immutable `synth_meta.profile_revisions` for native generated
personality, occupation, skills, speechstyle and goals. Each result retains its real
profile-refresh request, canonical actor (player for Narrator), role, exact context,
prior revision, frozen profile/history and actual field prompts, configured connector ID,
and JSONB input/result hashes. It publishes typed derived history without inventing speech.
The base NPC/Narrator configuration is not overwritten or automatically backfilled.
Native dialogue globals and subsequent refresh inputs overlay only revisions acknowledged
by the selected snapshot or its explicit saved ancestry. Complete accepted provenance and
the full prior chain are required. Earlier saves cannot inherit later generated fields.
Legacy profile writes retain their prior behavior. Current base edits remain configuration,
not save-versioned manual development; visible generated fields take precedence in prompts.

Final publication checks the original link, active generation, unchanged base dynamic fields
and prior revision under the session lock. Conflicting replay and a newer unacknowledged
result reject publication. Provider calls are outside the lock.

Schema 20260905024 connects native batches to `worker_jobs` as one idempotent job per
request/actor/role. The batch is removed only in the transaction that creates those jobs.
A claimed/streaming refresh waits for completion; a definitively invalid completed owner
is retained under `dynamic_profiles_failed_*` rather than repeatedly blocking dispatch.
All selected field prompts, token options, saved history, base/prior profile and connector
ID are persisted in `profile_job_inputs` before the first provider call. Credentials remain
live configuration and are never copied into the frozen input. The existing field prompt
builder is reused in provider-free preparation mode. Each accepted field has an independent
hash-checked checkpoint; retries do not regenerate completed fields or reload prompts.

Jobs allow three attempts, a 30-minute deadline and a two-minute fencing lease renewed
before each unfinished field. A different live worker cannot own the same canonical actor.
The scheduled dynamic-profile task recovers expired attempts, uses ten-second retry backoff,
and retires old generations or terminal failures while retaining diagnostic state. Invalid
hashes/inputs are terminal. Final complete-set publication and ready state commit together.
Failures never publish a partial selected field set. Provider calls can repeat if a process
dies after the remote response but before its checkpoint; only publication is exactly-once.
This is not a claim of exactly-once remote billing. Real configured-provider and manual
in-game save/load acceptance remain separate from controlled worker/protocol tests.

Schema 20260905025 adds native NPC diary inputs, source references and accepted
results. Storage originally landed without public admission; the manual v2 client path
is described below. Internal capture verifies
the original canonical protocol/request records and freezes the acknowledged actor/snapshot,
saved profile revision, bounded visible history, prior diary and supplied generation settings.
Publication requires the completed owner under the native active-generation lock, preserves
input/result hashes, and emits a derived reflection with no audience. It never writes diarylog.
The latest-diary prompt reader accepts only entries whose full prior/profile/source provenance
is valid and visible from the selected saved frontier; legacy lookup remains v1-only.
NPC and Narrator roles share this journal machinery but never share entries.

Schema 20260905026 adds a unique diary-input link to worker_jobs and input-hash-bound accepted
text checkpoints. Manual NPC admission freezes profile diary settings, actual messages and the
selected diary connector before creating its job transactionally. No connector means disabled;
automatic-diary toggles do not block explicit manual requests. Diary history is bounded to200
records and total frozen input to1MiB. No credentials are stored in the frozen input.
The existing dynamic-profile task dispatches up to five eligible completed-owner diary jobs per
tick. Claiming serializes by canonical actor; retries use three attempts, a 30-minute deadline,
two-minute fencing lease and ten-second backoff. Accepted text is checkpointed before journal
publication and ready state commit together. A changed input cannot accept an earlier checkpoint.
Session-generation and lease checks reject late side effects. Provider calls remain outside
transactions and may repeat if a process dies before checkpointing; publication is idempotent.

Native v2 diary_request accepts 0-16 unique canonical actors, boolean include_player and
include_narrator, and reason=manual|sleep|wait. At least one NPC, Player or Narrator must be selected.
Each selected role requires its own diary.manual.npc/player/narrator capability.
Automatic reasons additionally require diary.automatic.sleep or diary.automatic.wait, matching
the initialized session. These are server admission contracts; the current client does not yet
advertise automatic observation or emit automatic requests. Engine-event wiring is still required.
Only linked actors visible in the exact acknowledged target/audience snapshot are admitted.
Unknown modes/keys, unnegotiated capability, invalid identities and stale ownership reject.
The client /diary command submits one pointed actor on its bounded background network lane.
The exact /diary narrator command needs no target and sends actors=[]/include_narrator=true.
Narrator ownership comes from the canonical player in the acknowledged context, never from
a roleplay alias or fabricated NPC. Its profile diary connector falls back to profile.connector_id.
Its saved profile, player-owned history and prior Narrator diary are frozen independently from NPCs.
Roleplay placeholders render in messages only; canonical identity and stored source evidence stay unchanged.
The existing latest-diary prompt toggle also reads save-visible Narrator entries, with no legacy fallback.
The exact /diary player command is targetless and gated by the existing Player diary_enabled
setting, including manual requests. Auto-diary enablement is separate. Player has its own journal
role, configured presentation name/background/bio fallback/appearance/speech style, player-owned
history and prior Player diary. It never inherits a Narrator dynamic profile or NPC private history.
Core connector selection follows explicit player diary ID, otherwise first configured summary,
player or profiles ID; if that selected core record is unavailable, the configured legacy driver
is selected. Frozen inputs explicitly distinguish {kind:core,id} from {kind:legacy,driver}; legacy
selection has connector_id=null. Workers never infer a core record from that driver or re-resolve
defaults during replay. Old positive-ID-only frozen inputs remain supported. Player's diary is
private reflection; it is not automatically inserted into NPC/Narrator dialogue or legacy diary UI.
Admission atomically commits jobs and the replayable response_start/status/response_end body:
status code diary_queued means at least one job was admitted; diary_disabled means all selected
roles lack eligibility. Detail gives queued/disabled counts, never a completion claim.
Player batches also count a disabled diary setting. Automatic batches count disabled role policy,
active cooldown, pending work/result or absent connector; status accepts old and new receipt forms.
NPC automatic settings inherit profile AUTO_DIARY_ENABLED/AUTO_DIARY_WAIT_ENABLED with explicit
extended_data overrides, and AUTO_DIARY_NEARBY_ENABLED (no NPC override) for actors the snapshot does not
mark as teammates; a wait admits at most four of those. Player requires diary_enabled and auto_diary_enabled, plus
auto_diary_wait_enabled for waiting. Narrator uses auto_diary_enabled for both sleep and waiting,
without a separate wait/master diary gate. Its missing setting can use NARRATOR_AUTO_DIARY_ENABLED.
Cooldowns are real seconds: DIARY_COOLDOWN (default30), with NPC profile override only.
Admission serializes under the active session-generation lock and refuses another pending attempt
or unacknowledged result for the same actor/role. Only successful, integrity-valid, save-visible
automatic diary publications start cooldowns; sleep and wait share the role's cooldown. Manual
requests bypass automatic policy/cooldown (Player's master gate still applies). Policy and duration
are frozen before dispatch; changing settings does not redirect replay. Failures start no cooldown.
Earlier saves exclude future cooldowns and descendant saves retain their accepted ancestor state;
no name-based conf_opts timestamp or game-time jump determines this decision.
Any invalid actor/configuration aborts the complete batch; repeated IDs replay original bytes.
Native diary jobs survive a normal newer dialogue turn, but not lifecycle/explicit cancellation.
Generated results require a later acknowledged snapshot for saved visibility. POST the exact
original diary_request to /diary_status.php for a read-only status; the endpoint never claims,
replays or dispatches admission. Replies are exactly start/status/end with original ownership.
Codes: diary_queued/running/ready/failed/cancelled/disabled. Ready validates all admitted jobs,
input/result/source provenance and actor binding, but does not mean saved. Changed/missing/
retired owners reject HTTP409; transient reads return HTTP503. No output content is returned.
Both native adapters capture a fresh game-thread snapshot only after ready; completion
notification requires its local co-save acknowledgement. Earlier saves remain isolated.
This adds no v1 diary behavior. Manual flat/VR acceptance remains outstanding.

Native quest transitions use optional v2 context.quest_events batches; see
protocol/v2/README.md and schemas/quest-events.schema.json for the closed contract.
Flat sessions must register context.quest_events. Native stage/item/failed scalars
are kept separate from sampled quest journals. Visibility requires fresh displayed
objectives in this or a prior same-owner context; missing evidence rejects HTTP409.
Batch conflicts reject HTTP409, persistence failures HTTP500, malformed batches
HTTP422. Every failure rolls back admission. Identical same-owner batch retries
preserve the original history once, even if the quest later leaves the journal.
Client hook activation and automatic AI reactions are not enabled by this contract.

Authored AI quest notices ride the same flat context.quest_events capability (the v2 manifest has no room for
its own entry). While QUEST_AUTHORED_NOTICES is on (default on), a flat context_accepted status may carry
authored_quest_notices: at most 4 {id, text} entries, newest first, for an activation, a step or a completion in
the last two game hours before the context's game time (an activation takes the game time of the session's newest
context received by then; one from before the current load has none). The text is built by the
server ("AI quest started|updated|completed: ..."), at most 120 bytes without control characters. The flat client
shows each new id once in the HUD, at most two per status, and treats the first accepted context of a session, load
or playthrough as a baseline that shows nothing ([Quests] AiQuestNotices). A client older than the field rejects the
status, so client and server ship together. VR never receives it. Notices are hints, never proof of game state.

`/place` (A86-2): a v2 `place_name` event, payload {name: 1 to 80 characters, description?: at most 1000 characters, no
control characters} (place-name.schema.json), context_sequence 0 and no request claim. It names the spot the player stands
on through LocationPlaces::here() for the session's playthrough, reading the position over the session's game RPC. It rides
rpc.game (the v2 capability list is full): the init status carries place_names: true exactly when it carries the rpc_game
token, and the client sends the event only after that grant. The answer is one status line, place_named (detail: the stored
name) or place_refused (detail: unavailable, bad_body, no_game, no_position, interior, name_taken or limit). A client older
than the field rejects an init status that carries it, so client and server ship together. Nothing calls a model.

Custom Location card (V219): the same event with an action, granted by place_editor: true beside place_names. look (no
other field), create (name, description?, radius 256 to 20000, tags?), update (place_id and at least one of name,
description, radius, tags; an empty description clears it) and remove (place_id). tags are at most 8 of home, camp,
settlement, city, bar, shop, farm and landmark. The answer is place_result (detail: the outcome) with place_state {outcome:
found, none, created, updated or removed; here: the place whose radius holds the player's spot, or null; count; limit}, or
place_refused (also not_found). here and count cover this playthrough's own places; places shared by every playthrough are
managed on the Locations page, and an update or remove of one is not_found. place_state is only ever sent with place_result.

Flat sessions that register context.reading_events receive status.reading_events and may send one
optional context.reading_event: the bounded title and text of something the player read. The server
stores one history row for the target NPC only; paper notes are never sent; nothing is summarized, truncation is flagged, and VR is rejected. See
docs/READING-EVENTS.md and schemas/reading-event.schema.json.

Flat sessions that register context.world_events receive status.world_events and may send one optional
context.world_events list of 1 to 8 closed events (crime witnessed, fast travel, furniture used, item picked up,
container exchange, downed). The server stores one history row per event for the NPCs present.
VR 1.2.72 can negotiate magazine titles and paired sleep/wait outcomes via `context.vr_observations.v1`
with reading and world grants respectively. It has a separate negotiated subset for player furniture use and activations. See
docs/WORLD-EVENTS.md and schemas/world-events.schema.json.

Quest-aware NPC prompts project only that responder's save-visible, directly addressed
player reports and exact authored participant background. Journal capture and scalar
quest transitions remain immutable audit evidence, not NPC hearing or event witnessing.
Only an explicit narrator response role receives the owned player journal. The existing
native journal-action permission and old-result redaction remain in force. This projection
uses the current v2 contract without changing schemas; see [QUEST-AWARE-KNOWLEDGE.md](QUEST-AWARE-KNOWLEDGE.md).
# Native control menu extension

The additive v2 `control.menu` capability permits a `control` event with `context_sequence: 0` and exactly `payload.setting` / `payload.value`. Settings are `status` (empty value), `mode` (the ten allowed mode identifiers, including `AUTOCHAT`), or `model_slot` (`"1"` through `"4"`). It uses normal initialized-session, generation, request replay and capability checks, and never advances the active dialogue turn. Preferences reuse existing `conf_opts` rows inside the session claim transaction. The terminal acknowledgement has status `control_state` and bounded detail `MODE|SLOT`.

The additive `dialogue.everyone` capability adds setting `audience` (`normal` or `everyone`), status `control_audience` on a negotiated init or `control_state`, and paired `audience_intent: "everyone"` / `audience_reset_epoch` on Standard or Shout input. See [protocol/v2/README.md](../../protocol/v2/README.md) and [EVERYONE-AUDIENCE.md](EVERYONE-AUDIENCE.md).

The additive `control.ai_quests` capability adds setting `ai_quests` (value `stop_all`): the flat Utilities card's Stop AI Quests. Every `control_state` for a client that offers it carries `ai_quests: {"stop_all": true}`; the answer to `ai_quests`/`stop_all` adds `stopped`, the number of AI quest activations removed, and leaves it out when the asking session is no longer the loaded game.

For flat v2 name targeting, the optional `speech.text_origin.v1` grant distinguishes typed text from
resent transcripts. See the [wire contract](../../protocol/v2/README.md) for older peers and memory fallback.

Negotiated v2 `input_text` and `input_audio` may additionally include `payload.control` containing exactly `mode` and integer `model_slot`. These are admission-time values, not a read of subsequent global settings. Narrator input owns the narrator response role. Native Director uses the selected NPC's safe structured response/action pipeline; full multi-NPC Director orchestration remains unimplemented. Native `AUTOCHAT` turns the input into one generated player line, which the selected NPC then answers on the ordinary route. It is never combined with `intent: "conversation"` (refused as `conversation_mode_unsupported`) or with Everyone. A failed rewrite ends the turn with status `provider_failed`; see [AUTO-CHAT.md](AUTO-CHAT.md). Existing v1 payloads remain unchanged.

## Fresh-scene continuation contract (not activated)

The additive v2 `dialogue.rechat.scene` contract adds a separate
`payload.scene_context_sequence` to an owned rechat trigger. It requires parent
and turn ownership, a positive safe integer newer than `context_sequence`, and
the unchanged parent request/line. Neither chain ancestry nor response ownership
is replaced with the fresh reference. See `protocol/v2/README.md` for activation
requirements across selection, prompts, listener routing, actions and witnessed
history. Client defaults do not advertise this capability. Until those consumers
and the explicit acknowledgement are implemented together, preparation rejects
scene-bearing requests before database/profile/provider work. Existing parent-only
rechat remains unchanged; schema acceptance is not runtime support.

## Voice is optional

A native `/talk` turn is never rejected or failed because of voice. A profile without a portable
TTS connector, a line whose speech cannot be queued, speech that later reports `failed`, and
synthesized audio that is digital silence (every PCM sample at zero level; the server refuses to
publish it) are all delivered as text: the `dialogue` line has no `speech` block (or a `failed`
status) and the client shows the subtitle for its reading window. The client then sends
`text_presented`, which the server stores as `presented` and enters into conversation history;
a line never shown, replaced or cancelled stays unheard. `tts_profile_unsupported` is no longer
reported. Details are in `protocol/v2/README.md`.

## Ordinary NPC delivery receipts

Ordinary NPC delivery receipts use the optional `dialogue.delivery_receipts` capability with
`dialogue.turn_ownership`. The init acknowledgement grants it independently of `/talk`. A v2
dialogue line carries `receipt_required: true` when the server has stored its exact route and
enrolled the placed NPC utterance. Its first accepted `audio_completed` or `text_presented` receipt
inserts heard history at the receipt's save frontier. The stored route and original scene determine
attribution and hearers. The v2 protocol README describes legacy fallback and continuation rules.

## Conversation continuity and line lifecycle

The optional `dialogue.conversation` capability (v2, with `dialogue.turn_ownership`; acknowledged by `conversation: true` on the init status) adds a client-created `conversation_id` to `input_text`, `input_audio` and every `trigger`. The server stores it with the admitted event, echoes it on every `response_start` on both dialogue lanes, prefers same-conversation history rows when history fills its row limit, and scopes an explicit cancel by it. With it a `speech_receipt` may report `skipped` (stored unheard) and an `interrupted` line stays in context marked ` [cut off]`, never heard. The `cancel` event gains `{"scope","reason","conversation_id"}`; `scope: conversation` revokes every in-flight or completed-undelivered request of that conversation. No schema migration: the id lives in the stored canonical events and `skipped` reuses the `failed` utterance state. The v2 protocol README is the normative text.

## Optional wake-up channel

The optional v2 `notify.wake` capability lets a client that opted in (INI) connect a WebSocket and receive content-free
hints that stored speech state changed, so its wait for ready speech ends early. It never carries a message, identifier
or secret, never replaces fetching over this protocol, and never changes a response: polling remains the default and
the fallback. A server answers the init with status `notify_wake: {"port": N}` only when `bin/notify-server.php` is
running; otherwise (or for an older server or client) nothing is sent and the client polls as before. Hint frames
(`synth.notify.hint.v1`: `welcome`, then `wake` with topic `speech`) are defined by
`protocol/v2/schemas/notify-hint.schema.json`; see `protocol/v2/README.md` and `managers/Notification/README.md`.

## Ordered Auto Chat speech

The optional v2 capability `dialogue.autochat_ordered.v1` promises that NPC playback and captions,
including failed and text-only replies, wait for the same turn's player line. With `MessageQueue`
enabled, the client lists it alongside `message.queue` and `message.outbox` if the 128-entry manifest
has room. The initialized set must match each request. Only streaming owned turns with all three
capabilities and an enabled server queue can send pending player speech. Otherwise the server
synthesizes configured player speech synchronously. The existing speech message ID identifies a
queued result. No new response field is required.

## Queued speech results (`message.queue`)

The optional v2 capability `message.queue` lets the server hand a speech result over through the durable queue
(`core_message_queue`, `managers/MessageHandler/README.md`) instead of the repeatable cache-key poll. When the server's
queue is on and the session listed the capability, the dialogue line's `speech` block gains `message_id` (a positive
integer). The client fetches `GET /api/v1/messages/<message_id>`: 200 with a `synth.message.v1` document (`status:
delivered`, the owner `session_id`, `request_id`, `generation`, and the `synth.tts_status.v1` `payload`) exactly once; 409
`pending` while the speech is still being made, 409 `delivered` for every later fetch; 404 `cancelled`, `expired` or
`unknown`. A `message_available {message_id}` hint on the wake-up channel announces completion, and the client polls as
the fallback when the channel is down. The client drops a result whose session or generation is not its current one.
Schemas: `protocol/v2/schemas/message-result.schema.json`, `notify-hint.schema.json` and `protocol/v1/schemas/speech.schema.json`.

## Dialogue turn replies through the queue (`message.outbox`)

The optional v2 capability `message.outbox` (listed with `message.queue`) stores the reply lines of the session's dialogue and narrator turns (`input_text`, `input_audio`, `activate`, `trigger`, `action_result` and `narrator_turn`) in the
durable queue when the request's outcome commits, with ids, and returns them again until the client acknowledges them. A
client whose stream broke reads `GET /api/v1/messages/?session_id=&request_id=` (`synth.message.replay.v1`) and acknowledges
with `POST /api/v1/messages/ack` (`synth.message.ack.v1`); queued speech results also repeat until acknowledged. The init
status carries `message_outbox: true` only when granted. Schemas: `protocol/v2/schemas/message-replay.schema.json` and
`message-ack.schema.json`; see `protocol/v2/README.md` and `managers/MessageHandler/README.md`.

## Player-controlled inventory exchange

The non-pausing flat wheel checks the newest acknowledged placed NPC through
direct local POST context/exchange before showing Exchange and again on Open inventory.
exchange.offer.v1 and exchange.confirm.v1 bind session_id, playthrough_id,
context_request_id, generation, context_sequence, opening, request_id, form_id
and origin_plugin. A 200 response echoes the request with authorized true.
Cancel retires the opening's child request locally. Neither read queues work on the server.
Only the game thread can consume confirmation, once, after focus returns and the
same actor passes fresh inspection. Fallout controls item choice. Script admission
says nothing about a transfer, a gift or an NPC reaction. No VR or stack picker.
