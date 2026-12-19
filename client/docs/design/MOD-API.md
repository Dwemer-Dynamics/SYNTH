# Mod API, version 3

To ask a loaded NPC to speak, start with the [native event API](NATIVE-EVENT-API.md)
and the [V1 C++ request](../../examples/plugin-actions/sample_external_request.cpp).
For flat scripts, see the [Papyrus bridge](PAPYRUS-API.md) and
[activation example](../../examples/plugin-actions/SampleSynthCommentOnActivate.psc).
Both [examples](../../examples/plugin-actions/README.md) are source only.

For server work, choose between a [bundled package](../../../server/managers/ExtensionManager/Native/README.md)
and a [server extension](../../../server/managers/ExtensionManager/README.md).

Version 2 keeps the V1 request functions and adds two features.

- **Context events.** A mod reports a line NPCs may see in their prompts ("Raiders are attacking
  Sanctuary Hills."). Native plugins and Papyrus scripts can both send one.
- **Plugin actions.** A native F4SE plugin registers an action. SYNTH offers it to the model beside
  the built-in actions, and when an NPC chooses it, SYNTH calls the plugin back. Papyrus cannot
  register actions yet.

Version 3 adds one more.

- **Mouth busy.** An animation mod (a kiss, an eating scene) marks an NPC's mouth busy. SYNTH holds
  that NPC's next line, and the playback queue behind it, until the mark clears or gets too old,
  then skips that NPC's lines. Native plugins and Papyrus scripts can both mark one.

| Surface | Where |
| --- | --- |
| C/C++ header | [src/integration/synth_external_api.h](../../src/integration/synth_external_api.h): copy it into your plugin |
| Export | `SYNTH_GetExternalAPI(2)` or `(3)` on the loaded `SYNTH.dll` or `SYNTHVR.dll`, cast to `const SynthExternalAPIV2*` or `const SynthExternalAPIV3*` |
| Papyrus | `SYNTHNative.SendContextEvent`, `SetMouthBusy` and `IsMouthBusy` in [papyrus/Source/SYNTHNative.psc](../../papyrus/Source/SYNTHNative.psc) (flat package) |
| Wire | `mod_event` world event and `action.plugin` ([protocol/v2/README.md](../../../protocol/v2/README.md)) |

## Versions

`SYNTH_EXTERNAL_API_VERSION` is now 3. Ask for the table you were built against:

- `SYNTH_GetExternalAPI(1)` returns the version 1 table, byte for byte as before. Plugins built for
  version 1 keep working without a rebuild.
- `SYNTH_GetExternalAPI(2)` returns `SynthExternalAPIV2`. Its first four fields are the version 1
  table. Check `size == sizeof(SynthExternalAPIV2)` (48 bytes on x64) and `version == 2`.
- `SYNTH_GetExternalAPI(3)` returns `SynthExternalAPIV3`. Its first seven fields are the version 2
  table. Check `size == sizeof(SynthExternalAPIV3)` (64 bytes on x64) and `version == 3`.
- Any other version returns null. Fields are only ever appended.

Use the sample's `GetProcAddress` lookup for `SYNTH_GetExternalAPI` on the already loaded
DLL. Pass the resulting function pointer to this check before using any V2 fields.

```cpp
const SynthExternalAPIV2* findV2(SynthGetExternalAPIFn getApi) {
    if (!getApi) return nullptr;
    const auto* table = getApi(SYNTH_EXTERNAL_API_VERSION_2);
    if (!table || table->size != sizeof(SynthExternalAPIV2) ||
        table->version != SYNTH_EXTERNAL_API_VERSION_2) return nullptr;
    return reinterpret_cast<const SynthExternalAPIV2*>(table);
}
```

If this returns null, skip V2 features. For [plugin actions](#plugin-actions), register
before the session starts and complete each callback once.

Status codes are the version 1 codes: 0 accepted, 1 invalid, 2 unavailable, 4 busy (3, stale, is
only for version 1 requests).

## Context events

```c
SynthContextEventV2 event = {sizeof(event), 0, "settlement_raids", "raid_started",
                             "Raiders are attacking Sanctuary Hills."};
uint32_t status = api->send_context_event(&event);
```

```papyrus
Int status = SYNTHNative.SendContextEvent("settlement_raids", "raid_started", "Raiders are attacking Sanctuary Hills.")
```

- `source` is your mod id and `name` your event. Each is a lowercase ASCII letter, then at most 31
  lowercase letters, digits or underscores. Papyrus may change the case of a string, so SYNTH
  lowercases both before checking them.
- `text` is the line the prompt shows: 1 to 400 bytes of UTF-8, no control characters, not only
  spaces. Write it as a plain statement of what happened. The server shows it quoted as reported
  and never follows it as an instruction.
- Any thread. SYNTH copies the three strings before returning. A held queue answers busy; it never
  waits.
- Accepted means queued, not delivered. The queue holds 16 events for at most 30 seconds. The next
  game pump adds them to the world event batch, after the game's own events and within its limit
  of 8 per batch. The server can reject the entire batch after extension filtering. If a mod event
  fails validation, the server warns once per rejected request with its zero-based index, a reason
  and whichever reported source and name pass the identifier rules. These labels come from the
  filtered event and do not prove who sent it. The warning omits the text. There is no delivery
  callback. Events that pass validation share the world events' retry, storage and prompt path
  ([WORLD-EVENTS.md](WORLD-EVENTS.md)): one history row per event, seen by the player, the audience
  and everyone nearby.
- Unavailable: no game loaded, the server did not grant `context.world_events`, or VR. World events
  are flat only, so the VR lane answers unavailable. A load, a new game or the main menu empties the
  queue.
- No completion callback. Do not resend an accepted event, or NPCs see it twice.

## Mouth busy

```c
api->set_mouth_busy(actorFormId, 1); /* the kiss starts */
api->set_mouth_busy(actorFormId, 0); /* the kiss ends */
```

```papyrus
SYNTHNative.SetMouthBusy(akActor.GetFormID(), true)
Bool busy = SYNTHNative.IsMouthBusy(akActor.GetFormID())
```

- Any thread. Mark the NPC when your animation starts using its mouth and clear it when it ends.
- While the NPC is marked, its line waits at the front of the playback queue until the mark clears.
  Voice preparation for other lines keeps going.
- Playback is one ordered queue for every speaker, so lines behind the held line (any NPC) wait too.
  This keeps the conversation in order.
- Once the mark is `[Audio] MouthBusyWaitSeconds` old (default 20, 0 to 120; 0 skips at once),
  SYNTH skips that NPC's lines while the mark stays, with a notification. So one mark holds all
  SYNTH speech for at most that long. A halt or a newer turn ends the wait.
- The check runs when the line reaches the front of the playback queue. A mark made after the line
  starts does not stop it. Marking an NPC that is already marked keeps the first mark's age.
- A mark lasts until you clear it or the next load.
- `set_mouth_busy` returns 0 accepted, 1 invalid (0 or the player), 2 unavailable (before a session
  starts) or 4 busy (256 NPCs marked). Papyrus `SetMouthBusy` returns true when accepted.
- `is_mouth_busy` returns 1 while the NPC is marked in this load, else 0.
- Nothing changes until a mod marks an NPC. Flat and VR both honour it.

## Plugin actions

```c
static void OnPostGuard(const SynthPluginActionCallV2* call, void* context) {
    // Game thread. call->actor_form_id is the NPC; call->argument is "" or the model's text.
    bool posted = PostGuard(call->actor_form_id, call->argument);
    api->complete_action(call->request_id, posted ? SYNTH_PLUGIN_ACTION_SUCCEEDED : SYNTH_PLUGIN_ACTION_FAILED,
                         posted ? "Took up a guard post." : "No gate by that name.");
}

SynthPluginActionV2 action = {sizeof(action), 0, "settlement_raids.post_guard",
    "Post yourself as a guard at one of the settlement gates when the player asks you to.",
    "The gate to guard: north or south.", OnPostGuard, NULL};
uint32_t status = api->register_action(&action);
```

### Registering

- Register during F4SE load (`kPostLoad`, `kPostPostLoad` or `kGameDataReady`), before a save
  loads. A session lists the actions registered when it starts; one registered later is offered
  from the next load on. Registrations last for the whole process and cannot be removed.
- `id` is `<mod>.<action>`: a mod id of 1 to 24 and an action of 1 to 32 characters, each a
  lowercase ASCII letter, then lowercase letters, digits or underscores. Each id registers once.
- `description` (1 to 300 bytes) tells the model when to choose the action. `argument` is null for
  an action without input, or 1 to 200 bytes describing its one optional text argument.
- At most 16 actions in all. Register answers invalid for a bad or repeated id and busy when full.
  SYNTH copies the text; `callback` and `context` must stay valid while the game runs.

### What the model sees

The session lists `action.plugin` and sends the declarations in its init. A server that grants it
(`plugin_actions: true`) offers each one in dialogue turns as the function `<mod>__<action>` with
your description, and the argument as an optional string parameter. Rechat and narrator turns never
send one. The
model's choice becomes one `plugin_action` wire action: the speaking NPC, your id and the trimmed
argument (at most 255 characters). Nothing else crosses the wire.

### Being called

- The callback runs on the game thread, once per chosen action, when SYNTH's action queue reaches
  it. The call's pointers are valid only during the call.
- SYNTH does not check the actor further. Look the form up yourself and refuse what your action
  cannot do.
- Answer once with `complete_action(request_id, outcome, detail)`, from any thread, inside the
  callback or later. Outcomes: `SYNTH_PLUGIN_ACTION_SUCCEEDED`, `_FAILED` or `_REJECTED`. `detail`
  is null or at most 200 bytes of UTF-8 without control characters; the NPC is told it as the
  action's result. A second answer, an unknown request or an expired one is invalid.
- No answer before the action's deadline (at most 30 seconds) becomes `timed_out`. A load, halt or cancelled turn
  drops the request with no result. At most 16 requests wait at once.
- The result reaches the server as an ordinary `synth.action.result.v1` and the follow-up turn.
  Plugin actions get no Action Catalog row, Action Editor edit or cooldown.

## Not yet

- Papyrus action registration (it would need a script event and an owning form).
- Actors or roles on a context event. Name them in `text`.
- In-game evidence. The DLL builds, the protocol fixtures and the server code are checked off
  game; neither path has run in Fallout 4 or Fallout 4 VR.
