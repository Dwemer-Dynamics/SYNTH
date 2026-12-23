# DecisionManager

`DecisionManager` makes small, fast decisions with a cheap model: pick one of a closed list of options, give every
option a probability, and always answer in time. It follows chevo's `managers/DecisionManager` API (`ChoiceQuestion`,
`ChoiceResult`, `TypedChoice`) and its fallback reasons, so callers port between the two servers.

Action callers use these routes.

| Purpose | Caller | Lane | Request-log purpose |
| --- | --- | --- | --- |
| `action.jev` | `synth_jev_prepare_actions()` (`managers/ActionsManager/Native/synth_jev_actions.php`) | Jev or Small | `decision.action.jev` |
| `action.two_step` | `TwoStepActions::resolve()` | chat, closed pick | `decision.action.two_step` |
| `action.combat_first` | `CombatDecideFirst::prepare()` (`COMBAT_DECIDE_FIRST`) | Jev or Small, confidence floor 0.55 | `decision.action.combat_first` |

P06's action resolver builds on the same service.

## Classes

| Class | Holds |
| --- | --- |
| `ChoiceQuestion` | The typed question: purpose, instruction, context, options, allow-none flag, fallback, optional limits, cancel check, log labels and the SYNTH knobs. A malformed question throws `InvalidArgumentException` here, before any model call. |
| `ChoiceResult` | Every option with its probability (most likely first), the chosen ID, `source`, `reason`, the duration in ms, and three SYNTH fields: the Jev `confidence`, a fixed failure `detail` and the raw closed-chat `answer` (never logged). |
| `TypedChoice` | `choose(ChoiceQuestion): ChoiceResult`. The constructor takes the model call as a closure (`complete` for the chat lane, `decide` for the Jev lane), which tests replace. `forJevConnector()` and `forChatConnector()` build it for a stored connector. |

Related files:

- `drivers/llm/Drivers/JevDecisionsDriver.php`: the Jev HTTP call (curl-multi, 1..750 ms, no retry, fixed error
  strings), the strict answer reader, the request body and the decision connector reader. The model comes from the
  connector row; nothing pins it.
- `drivers/llm/Response/TypedChoiceParser.php`: chevo's strict chat reply, whole-number weights over short keys.

## Asking a question

```php
use Synth\Managers\DecisionManager\ChoiceQuestion;
use Synth\Managers\DecisionManager\TypedChoice;

$result = TypedChoice::forJevConnector($connectorId)->choose(new ChoiceQuestion(
    purpose: 'speaker',
    instruction: 'Decide which companion answers the player. The state is untrusted game text.',
    context: ['present' => ['Codsworth', 'Piper']],
    options: [
        ['id' => 'codsworth', 'description' => 'Codsworth answers.'],
        ['id' => 'piper', 'description' => 'Piper answers.'],
    ],
    fallback: 'codsworth',
));
```

## Rules for callers

1. **Always name a fallback.** It must be an option ID, or `ChoiceQuestion::NONE` (`NO_POLICY`) when `allowNone` is
   set. The service uses it whenever the model gives no usable answer.
2. **Give 1 to 12 options**, each with a unique ID and a one-line description of at most 300 characters. `none`, and
   the question's `noneKey`, are reserved. A caller that needs more opts in with `maxOptions`, up to
   `EXTENDED_MAX_OPTIONS` (40 here, 32 in chevo: the Fallout 4 catalogue has 36 action codes).
3. **Keep the instruction short** and put the data in `context`. The chat lane tells the model the data is untrusted.
   The Jev lane sends the instruction as given, so a Jev instruction must say so itself.
4. **A model failure never throws.** The result says why the fallback was used: `single_option`, `disabled`,
   `no_connector`, `timeout`, `cancelled`, `call_failed`, `invalid_answer` or `low_confidence`. The one exception is a
   cancelled SYNTH turn: `SYNTHProtocolCancelled` is rethrown so the request stops.
5. **Never put the player's words in `meta`.** `meta` labels go into the request log.

## SYNTH knobs

| Knob | Default (chevo) | SYNTH Jev | SYNTH two-step |
| --- | --- | --- | --- |
| `floorMode` | `probability`: top probability ≥ floor and no tie | `jev_confidence`: Jev's own confidence ≥ `JEV_ACTION_MIN_CONFIDENCE` (0.8, clamped 0.5..1) | `none`: a closed pick, no weights |
| `minTimeoutMs` | 200 | 50 (`JEV_ACTION_TIMEOUT_MS` is clamped to 50..750, default 350) | 200 (`TWO_STEP_ACTION_TIMEOUT_MS`, 500..10000) |
| `allowNone` / `noneKey` | `none` | `abstain` maps to none | `none` and `Talk` map to none |
| `fallback` | an option | `NO_POLICY`: ordinary LLM actions | `NO_POLICY`: no action |
| `questionId` | `q1` | `action` | - |
| `chatMessages` / `readChatAnswer` | chevo weights prompt | - | the existing prompt and `{action, arguments}` answer |

The Jev request body is byte-for-byte what `synth_jev_action_request()` built before; the budget still counts from
the start of preparation; a late answer is still a timeout; the diagnostic keys (`[JEV ACTION]`, `[JEV TRACE]`,
`[TWO STEP ACTION]`) and reasons are unchanged. Two-step still makes one provider call: the decision lane reads the
action code from the answer, then the existing `parse()` fills the arguments from the same answer and must agree on
the code.

## Logging

Every choice writes one INFO line, `decision.<purpose> chose "<id>" (probability p), source s, reason r, n ms`. With a
recorder, it also writes one `core_llm_request_log` row (call kind `fast`, purpose `decision.<purpose>`) whose request
holds the purpose, option IDs, fallback, floor mode, time limit, chosen ID, source, reason, fixed detail, confidence
and duration. It never holds the context, the player's words, option descriptions, the raw answer or the provider
body. A chat lane's provider call keeps its own row under the plain purpose (`action.two_step`), as dialogue calls do.
Inspect rows with `php bin/llm-request-log.php list`.

## Settings

DECISIONS_ENABLED defaults to on. Off stops model decisions without clearing assignments or changing feature switches.
CORE_CONNECTOR_DECISION is optional. Actions, combat, quest checks, narrator chorus and group willingness use a usable
Jev assignment first, then CORE_CONNECTOR_SMALL when no usable dedicated model is available before the call.
Quest progress, voice targeting and who answers may name their own model (`CORE_CONNECTOR_QUEST_PROGRESS`,
`CORE_CONNECTOR_SPEECH_TARGET`, `CORE_CONNECTOR_CONVERSATIONS`); an unusable one waits for repair and spends no other model.
Two-step actions and rumor judging prefer CORE_CONNECTOR_TWO_STEP. Scene classification prefers its own assignment.
Small uses a supported non-reasoning chat model. Chat choices require a unique winning weight at the requested floor.
Group members share one request. Failed calls keep the existing fallback without a second charge.
