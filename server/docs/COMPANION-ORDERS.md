# Companion orders (server)

`FollowPlayer`, `StopFollowing`, `TakeASeat` and `SetPace` become typed `follow_player`, `stop_following`,
`take_a_seat` and `set_pace` actions. The server names the order; the game applies it. Paired client note: `client/docs/design/COMPANION-ORDERS.md`.
Source and disposable-test checks only; nothing here was run in the game.

- **Negotiation.** The catalogue offers an order only for flat or VR protocol-v2 owned player text/audio input whose
  client advertised `dialogue.turn_ownership`, `action.order_verified` and the order's own capability
  (`managers/ActionsManager/CompanionOrders.php`). Autonomous turns, narration and older clients never see them.
- **No arguments.** Except Set Pace's pace, the model leaves every parameter blank. A target, argument, seat or place is refused when the
  command is encoded and again when the intent is emitted. The order addresses only the captured NPC.
- **Set Pace.** `SetPace` is offered only while the captured NPC holds a SYNTH Follow order: this session's newest
  order receipt for that NPC is an applied `FollowPlayer` (a later Stop or Sit ends it; a load starts a new session).
  Its one argument is a closed pace in the target slot (`walk`, `jog`, `run`, `default`); anything else is refused
  when the command is encoded and again when the intent is emitted, and the action carries `arguments: {"pace"}`.
  The NPC sees one message per receipt: the verified pace, or `no_follow_order`, `unchanged` or `records_missing`
  from the game's detail. It rides `[Actions] CompanionOrders`; nothing is offered until the client advertises
  `action.set_pace`.
- **Follow an actor ("Follow Nick").** `Follow` becomes `follow` with one `target` and empty arguments
  (`managers/ActionsManager/FollowActorOrder.php`). It is offered with the same negotiation as the other orders plus
  `action.follow`. The model names the actor in the target slot; the server resolves it exactly like Move To: one
  unambiguous captured actor, never the NPC itself. An unknown or ambiguous name, or any other argument, sends nothing.
  The player (or `player`) is rewritten to `follow_player` and keeps the Follow Player receipt. The game checks again
  that the actor is alive, loaded, not hostile and within 1024 units in the NPC's cell or worldspace. Its receipt adds
  `follows_actor: true` and `target`; the NPC sees the verified actor it follows, or `target_unavailable` /
  `records_missing` from the game's detail. It keeps the catalogue's existing 30 s Follow cooldown (separate from
  Follow Player). Stop Following ends it. It rides `[Actions] CompanionOrders`; nothing is offered until the client
  advertises `action.follow`.
- **Bound to the reply.** The action carries `reply_line_id`, the first dialogue line of the same NPC in the same
  response. An order that precedes its reply, belongs to another NPC, or follows a second order in the request is
  not emitted.
- **Receipt.** The client's bounded `synth.action.order.result.v1` must match the action, actor and flags (an owned
  package for Follow and Sit, none for Stop). Anything else is reported to the NPC as unconfirmed, never as success.
  Stop does not dismiss a native follower.
- **Group orders.** See the next section.
- **Protocol.** `protocol/v2/schemas/order-action.schema.json`, an optional `reply_line_id` in the v1 action schema,
  three valid and six invalid fixtures; the tree is byte-identical to the client's. Follow an actor adds
  `valid/response-follow-actor.ndjson` and three invalid fixtures (no target, the player as target, a group marker).

## Enter and Exit Power Armor

`EnterPowerArmor` and `ExitPowerArmor` become `enter_power_armor` and `exit_power_armor` (`CompanionOrders::CODES`), with
the same negotiation, reply binding and one-order-per-request claim as the other orders, plus the client's
`action.enter_power_armor` or `action.exit_power_armor`.

- **Eligibility.** Offered only when the addressed NPC has exactly one captured `actor_states` entry that is the player's
  teammate, alive, out of combat, with a boolean `in_power_armor`: false for Enter, true for Exit
  (`CompanionOrders::powerArmorEligible`). The server cannot see frames; the game picks one and answers `no_frame`.
- **No arguments.** The model leaves every parameter blank; a target or argument sends nothing. Never a group order.
- **Receipt.** `resultObservation` requires the two extra receipt keys `in_power_armor` and `frame`, no owned package or
  seat, and a state that matches the order (a nonzero frame only on entry).
- **Messages.** Success: "got into a power armor frame" or "got out of power armor". A refusal with a known detail prefix
  (`CompanionOrders::POWER_ARMOR_REFUSALS`) tells the NPC why, for example "there is no free power armor frame nearby";
  anything else is reported as unconfirmed.
- **Catalog.** Two seed-backed declarations in the `orders` family (`ActionDefinitions`, `data/core_action_seed.sql`), so
  the built-in count is 53. Not run against a database or in the game.

## Group orders

`GROUP_ORDER_COMMANDS` (boolean, default false) adds one player line for 2 to 5 NPCs. The game side also stays off
until `[Actions] CompanionOrders=true`. No model call is added beyond the normal reply unless `GROUP_ORDER_WILLINGNESS`
is on (see Willingness below).

- **Phrase.** The group words of the group wait order ("Both of you", "You two", "All of you", "Everyone",
  "Everybody"), then `follow me` (`FollowPlayer`), `stop following` or `stop following me` (`StopFollowing`), or
  `take a seat` or `sit down` (`TakeASeat`). Set Pace is never a group order. `CompanionOrders::groupDirective()`.
- **Members.** The addressed NPC first, then captured audience actors with exactly one `actor_states` entry: alive,
  not disabled, not in combat, not hostile, line of sight not blocked, and the order supported for the turn. At
  most 5. Fewer than 2 eligible runs the single path. `CompanionOrders::groupPlan()`.
- **Already done.** Follow skips wait-held members and members holding a SYNTH Follow order. Stop Following orders
  only members holding a SYNTH Follow order. Take a Seat skips seated members. Nobody left runs the single path.
- **Follow me and Wait.** A wait-held member never gets Follow. With `WAIT_GROUP_COMMANDS` on, the wait-held members
  get the group `release_wait` (#524) in the same reply, so a mixed group splits by state. When every eligible member
  is wait-held, the group release runs as before.
- **Emission.** `TurnFollowerCommand` stores the plan for this request (`SYNTH_ORDER_GROUP_PLAN`) and skips the
  wait hand-offs; the normal reply runs. Right after the addressed NPC's first reply line, one order per member goes
  through the ordinary builder, validation and persisted intent. Each carries its own `action_id`, the addressed
  NPC's `reply_line_id`, `"group": true` and the member as `actor`.
- **Claims.** `claimReplyLine` claims (request, member) for a group order and (request) for a single order. A model
  order in the same request is refused once the group has claimed.
- **Validation.** A group order is refused unless its actor is a member of this request's plan for the same code.
- **Answers.** The addressed NPC answers in the reply. Every member keeps its own receipt and result message; a
  member that is not the addressed NPC gets no follow-up line.
- **Willingness.** `GROUP_ORDER_WILLINGNESS` (boolean, default false: it is one extra model call) with a usable Jev
  decision connector (`CORE_CONNECTOR_DECISION`). After the plan is built, `CompanionOrders::groupWillingness()` sends
  one Jev Decisions request with one question per member (`q1`..`q5`, options `accept`, `refuse`, `clarify`), each
  built as a `ChoiceQuestion`. The state holds the player line, the order and, per member, its name, personality,
  background, occupation, goals and attitude to the player (`RelationshipPlayerAttitude::forPrompt`); no runtime IDs.
  Each member is judged on its own; routine requests normally merit cooperation and missing history is no reason to
  refuse (CHIM 4 `GroupWillingness`). The call runs before the reply, outside every transaction, within 5 s (the
  driver itself caps one POST at 750 ms). Only a strict `accept` keeps a member's order: with per-option
  probabilities a unique top of at least 0.5, else a confidence of at least 0.5. `clarify`, `refuse`, a missing,
  low, tied or late answer, a failure or an unreadable reply authorizes nothing for that member. Nobody left emits
  no group order and does not fall back to the single path; a single model order in that request is refused too.
  The wait-held members' group release is unchanged. Only the count of accepted members is logged, never the lines,
  profiles or answers, and nothing is written: a refusal never changes relationships or memories.
- **Reply note.** The addressed NPC's prompt gets a request-local `<group_order_answers>` section
  (`CompanionOrders::groupAnswerSection()`, from `TurnPromptBuilder`): one public phrase per member ("Nick Valentine
  will not do it.", "Codsworth needs it explained.", "You will do it."), no reasons. With no decision at all it only
  says nobody agreed.
- **Limits.** Each runtime holds 4 SYNTH orders at once, so a fifth member is answered `every order slot is in use`.
  A late or refused member is reported as unconfirmed, never as success. Not run in the game.

Tests: `CompanionOrdersTest` (database-free) was deleted in R04 as a slow root test. Not covered here: the database-backed emission and result path
(`synth_protocol_action_from_legacy_line`, `synth_protocol_record_action_intent`); it follows the Wait pattern but was
not run against a disposable database. There is no explicit-phrase or Jev hand-off shortcut as Wait has; orders use
the ordinary Jev-narrowed catalogue.
