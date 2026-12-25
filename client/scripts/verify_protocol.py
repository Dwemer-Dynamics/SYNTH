#!/usr/bin/env python3
"""Verify the shared SYNTH protocol schemas, fixtures and manifest."""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import sys
from pathlib import Path
from typing import Any

# The one protocol tree lives at the repository root, shared by client/ and server/.
PROTOCOL = Path(__file__).resolve().parents[2] / "protocol"
V1 = PROTOCOL / "v1"
MANIFEST = V1 / "manifest.sha256"
VERSIONS = (V1, PROTOCOL / "v2")


class ValidationError(ValueError):
    pass


PLAYER_CONFIRM_ACTIONS = {"director_command", "spawn_caps", "spawn_item", "teleport_actor", "kill_target", "bring_npc"}


def unique_pairs(items: list[tuple[str, Any]]) -> dict[str, Any]:
    result: dict[str, Any] = {}
    for key, value in items:
        if key in result:
            raise ValidationError(f"duplicate key {key!r}")
        result[key] = value
    return result


def parse_json(text: str) -> Any:
    return json.loads(
        text,
        object_pairs_hook=unique_pairs,
        parse_constant=lambda value: (_ for _ in ()).throw(ValidationError(f"invalid number {value}")),
    )


def load_json(path: Path) -> Any:
    return parse_json(path.read_text(encoding="utf-8"))


def resolve_ref(ref: str, schema_path: Path) -> tuple[dict[str, Any], Path]:
    if ref.startswith("#"):
        document = load_json(schema_path)
        node: Any = document
        for part in ref.removeprefix("#/").split("/") if ref != "#" else []:
            node = node[part.replace("~1", "/").replace("~0", "~")]
        return node, schema_path
    path, separator, fragment = ref.partition("#")
    target = (schema_path.parent / path).resolve()
    if PROTOCOL.resolve() not in target.parents:
        raise ValidationError(f"reference escapes protocol tree: {ref}")
    if separator:
        return resolve_ref("#" + fragment, target)
    return load_json(target), target


def validate(value: Any, schema: dict[str, Any], schema_path: Path, at: str = "$") -> None:
    if "$ref" in schema:
        target, target_path = resolve_ref(schema["$ref"], schema_path)
        validate(value, target, target_path, at)
    for child in schema.get("allOf", []):
        validate(value, child, schema_path, at)
    if "anyOf" in schema:
        matches = 0
        for child in schema["anyOf"]:
            try:
                validate(value, child, schema_path, at)
                matches += 1
            except ValidationError:
                pass
        if matches == 0:
            raise ValidationError(f"{at}: value did not match any allowed schema")
    if "oneOf" in schema:
        matches = 0
        for child in schema["oneOf"]:
            try:
                validate(value, child, schema_path, at)
                matches += 1
            except ValidationError:
                pass
        if matches != 1:
            raise ValidationError(f"{at}: value matched {matches} oneOf schemas")
    if "not" in schema:
        try:
            validate(value, schema["not"], schema_path, at)
        except ValidationError:
            pass
        else:
            raise ValidationError(f"{at}: value matched a forbidden schema")
    if "if" in schema:
        try:
            validate(value, schema["if"], schema_path, at)
            condition = True
        except ValidationError:
            condition = False
        branch = schema.get("then" if condition else "else")
        if branch is not None:
            validate(value, branch, schema_path, at)
    if "const" in schema and value != schema["const"]:
        raise ValidationError(f"{at}: expected constant {schema['const']!r}")
    if "enum" in schema and value not in schema["enum"]:
        raise ValidationError(f"{at}: value is outside enum")
    kind = schema.get("type")
    type_ok = {
        "object": lambda: isinstance(value, dict),
        "array": lambda: isinstance(value, list),
        "string": lambda: isinstance(value, str),
        "integer": lambda: isinstance(value, int) and not isinstance(value, bool),
        "number": lambda: isinstance(value, (int, float)) and not isinstance(value, bool),
        "boolean": lambda: isinstance(value, bool),
        "null": lambda: value is None,
    }
    if kind and (kind not in type_ok or not type_ok[kind]()):
        raise ValidationError(f"{at}: expected {kind}")
    if isinstance(value, dict):
        required = schema.get("required", [])
        missing = [key for key in required if key not in value]
        if missing:
            raise ValidationError(f"{at}: missing {missing}")
        properties = schema.get("properties", {})
        if schema.get("additionalProperties") is False:
            unknown = sorted(set(value) - set(properties))
            if unknown:
                raise ValidationError(f"{at}: unknown properties {unknown}")
        if "maxProperties" in schema and len(value) > schema["maxProperties"]:
            raise ValidationError(f"{at}: too many properties")
        for key, child in value.items():
            if key in properties:
                validate(child, properties[key], schema_path, f"{at}.{key}")
    if isinstance(value, list):
        if "minItems" in schema and len(value) < schema["minItems"]:
            raise ValidationError(f"{at}: too few items")
        if "contains" in schema:
            matched = False
            for item in value:
                try:
                    validate(item, schema["contains"], schema_path, at)
                    matched = True
                    break
                except ValidationError:
                    pass
            if not matched:
                raise ValidationError(f"{at}: missing required array member")
        if "maxItems" in schema and len(value) > schema["maxItems"]:
            raise ValidationError(f"{at}: too many items")
        if schema.get("uniqueItems"):
            encoded = [json.dumps(item, sort_keys=True, separators=(",", ":")) for item in value]
            if len(encoded) != len(set(encoded)):
                raise ValidationError(f"{at}: duplicate items")
        if "items" in schema:
            for index, child in enumerate(value):
                validate(child, schema["items"], schema_path, f"{at}[{index}]")
    if isinstance(value, str):
        if "minLength" in schema and len(value) < schema["minLength"]:
            raise ValidationError(f"{at}: string too short")
        if "maxLength" in schema and len(value) > schema["maxLength"]:
            raise ValidationError(f"{at}: string too long")
        if "pattern" in schema and re.fullmatch(schema["pattern"], value) is None:
            raise ValidationError(f"{at}: pattern mismatch")
    if isinstance(value, (int, float)) and not isinstance(value, bool):
        if "minimum" in schema and value < schema["minimum"]:
            raise ValidationError(f"{at}: below minimum")
        if "maximum" in schema and value > schema["maximum"]:
            raise ValidationError(f"{at}: above maximum")


# The in-game chat panel's HTTP bodies (P48) name themselves by `type`, not by `schema`.
KNOWN_PANEL_TYPES = {"settings.known.page.v1", "settings.known.detail.v1",
                     "settings.known.page.v2", "settings.known.detail.v2",
                     "settings.known.page.v3", "settings.known.detail.v3"}
MODEL_PANEL_TYPES = {"settings.models.v1", "settings.models.save.v1"}
PROFILE_PANEL_TYPES = {"settings.profiles.v1", "settings.profiles.save.v1"}
PROFILE_EDITOR_TYPES = {"settings.profile.v1", "settings.profile.save.v1", "settings.profile.create.v1",
                        "settings.profile.delete.v1"}
NPC_EDITOR_TYPES = {"settings.npc.v1", "settings.npc.save.v1"}
NPC_TAB_TYPES = {"settings.npc.schedules.v1", "settings.npc.history.v1", "settings.npc.history.add.v1"}
NARRATOR_PANEL_TYPES = {"narrator.library.v1", "narrator.library.save.v1"}
CHAT_PANEL_TYPES = {"history.read", "history.result", "history.delete", "history.deleted", "scene.note.read", "scene.note.save",
                    "scene.note.clear", "scene.note"}
DIARY_PANEL_TYPES = {"diary.page", "diary.page.result", "diary.book", "diary.book.result", "diary.diarists", "diary.diarists.result",
                     "diary.portrait", "diary.portrait.result"}


def schema_for_fixture(path: Path, value: dict[str, Any]) -> Path:
    if "schema" not in value and value.get("type") in KNOWN_PANEL_TYPES:
        return PROTOCOL / "v2/schemas/settings-known.schema.json"
    if "schema" not in value and value.get("type") in MODEL_PANEL_TYPES:
        return PROTOCOL / "v2/schemas/settings-models.schema.json"
    if "schema" not in value and value.get("type") in PROFILE_PANEL_TYPES:
        return PROTOCOL / "v2/schemas/settings-profiles.schema.json"
    if "schema" not in value and value.get("type") in PROFILE_EDITOR_TYPES:
        return PROTOCOL / "v2/schemas/settings-profile-editor.schema.json"
    if "schema" not in value and value.get("type") in NPC_EDITOR_TYPES:
        return PROTOCOL / "v2/schemas/settings-npc-editor.schema.json"
    if "schema" not in value and value.get("type") in NPC_TAB_TYPES:
        return PROTOCOL / "v2/schemas/settings-npc-tabs.schema.json"
    if "schema" not in value and value.get("type") in NARRATOR_PANEL_TYPES:
        return PROTOCOL / "v2/schemas/narrator-library.schema.json"
    if "schema" not in value and value.get("type") in CHAT_PANEL_TYPES:
        return PROTOCOL / "v2/schemas/chat-panel.schema.json"
    if "schema" not in value and value.get("type") in DIARY_PANEL_TYPES:
        return PROTOCOL / "v2/schemas/diary-page.schema.json"
    if value.get("schema") == "synth.notify.hint.v1":
        return PROTOCOL / "v2/schemas/notify-hint.schema.json"
    if value.get("schema") == "synth.rpc.v1":
        return PROTOCOL / "v2/schemas/rpc-frame.schema.json"
    if value.get("schema") == "synth.message.v1":
        return PROTOCOL / "v2/schemas/message-result.schema.json"
    if value.get("schema") == "synth.message.replay.v1":
        return PROTOCOL / "v2/schemas/message-replay.schema.json"
    if value.get("schema") == "synth.message.ack.v1":
        return PROTOCOL / "v2/schemas/message-ack.schema.json"
    if value.get("schema") == "synth.spectator.sync.v1":
        return PROTOCOL / "v2/schemas/spectator-sync.schema.json"
    if value.get("schema") == "synth.spectator.state.v1":
        return PROTOCOL / "v2/schemas/spectator-state.schema.json"
    if value.get("schema") == "synth.item.describe.v1":
        return PROTOCOL / "v2/schemas/item-describe.schema.json"
    if value.get("schema") == "synth.item.describe.result.v1":
        return PROTOCOL / "v2/schemas/item-describe-result.schema.json"
    if value.get("schema") == "synth.player_voice.menu_line.v1":
        return PROTOCOL / "v2/schemas/player-menu-voice.schema.json"
    if value.get("schema") == "synth.player_voice.menu_line.result.v1":
        return PROTOCOL / "v2/schemas/player-menu-voice-result.schema.json"
    if value.get("schema") == "synth.npc_voice.silent_line.v1":
        return PROTOCOL / "v2/schemas/npc-silent-line.schema.json"
    if value.get("schema") == "synth.npc_voice.silent_line.result.v1":
        return PROTOCOL / "v2/schemas/npc-silent-line-result.schema.json"
    if value.get("schema") == "synth.visual_context.capture.v2":
        return PROTOCOL / "v2/schemas/visual-context-capture.schema.json"
    if value.get("schema") == "synth.event.v2":
        return PROTOCOL / "v2/schemas/event.schema.json"
    if value.get("schema") == "synth.response.line.v2":
        return PROTOCOL / "v2/schemas/response-line.schema.json"
    if value.get("schema") == "synth.event.v1":
        return V1 / "schemas/event.schema.json"
    if value.get("schema") == "synth.response.line.v1":
        return V1 / "schemas/response-line.schema.json"
    if value.get("schema") == "synth.media.v1":
        return V1 / "schemas/media.schema.json"
    if value.get("schema") == "synth.visual_context.capture.v1":
        return V1 / "schemas/visual-context-capture.schema.json"
    if value.get("schema") == "synth.visual_context.response.v1":
        return V1 / "schemas/visual-context-response.schema.json"
    raise ValidationError(f"{path}: unknown fixture schema")


def validate_payloads(value: dict[str, Any], path: Path) -> None:
    # A replayed reply carries response lines; each is checked like a streamed one.
    if value.get("schema") == "synth.message.replay.v1":
        for message in value.get("messages", []):
            validate_payloads(message["payload"], path)
        return
    # Direct panel bodies have no payload envelope.
    if "schema" not in value and value.get("type") in CHAT_PANEL_TYPES | DIARY_PANEL_TYPES | PROFILE_PANEL_TYPES | PROFILE_EDITOR_TYPES | NPC_EDITOR_TYPES | NPC_TAB_TYPES | KNOWN_PANEL_TYPES | MODEL_PANEL_TYPES | NARRATOR_PANEL_TYPES:
        return
    if value.get("schema") in {
        "synth.media.v1",
        "synth.visual_context.capture.v1",
        "synth.visual_context.capture.v2",
        "synth.visual_context.response.v1",
        "synth.notify.hint.v1",
        "synth.rpc.v1",
        "synth.message.v1",
        "synth.message.ack.v1",
        "synth.spectator.sync.v1",
        "synth.spectator.state.v1",
        "synth.item.describe.v1",
        "synth.item.describe.result.v1",
        "synth.player_voice.menu_line.v1",
        "synth.player_voice.menu_line.result.v1",
        "synth.npc_voice.silent_line.v1",
        "synth.npc_voice.silent_line.result.v1",
    }:
        return
    catalog_path = V1 / "schemas/payloads.schema.json"
    catalog = load_json(catalog_path)
    payload_type = value.get("type")
    payload_schema = catalog.get("$defs", {}).get(payload_type)
    if value.get("schema") == "synth.response.line.v2" and payload_type == "status":
        catalog_path = PROTOCOL / "v2/schemas/status.schema.json"
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type == "control":
        catalog_path = PROTOCOL / "v2/schemas/control.schema.json"
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type in {"input_text", "input_audio"}:
        payload_schema = dict(payload_schema)
        payload_schema["properties"] = dict(payload_schema["properties"])
        payload_schema["properties"]["control"] = {"$ref": "../../v2/schemas/control.schema.json#/$defs/selection"}
        # Explicit public audience; its pairing and capability rules live in v2/schemas/event.schema.json.
        payload_schema["properties"]["audience_intent"] = {"const": "everyone"}
        payload_schema["properties"]["audience_reset_epoch"] = {"type": "integer", "minimum": 0, "maximum": 9007199254740991}
        if payload_type == "input_text":
            payload_schema["properties"]["intent"] = {"const": "conversation"}
            payload_schema["properties"]["text_origin"] = {"enum": ["typed", "voice"]}
            # Described Interact action from the flat wheel; its capability and flat rules live in event.schema.json.
            payload_schema["properties"]["player_action"] = {"$ref": "../../v2/schemas/event.schema.json#/$defs/player_action"}
        else:
            # Voice name addressing (speech.name_targeting.v1); its capability and flat rules live in event.schema.json.
            payload_schema["properties"]["name_candidates"] = {"$ref": "../../v2/schemas/event.schema.json#/$defs/name_candidates"}
        # Conversation continuity (dialogue.conversation): a client-created UUID; the capability rule is in event.schema.json.
        payload_schema["properties"]["conversation_id"] = {"$ref": "../../v2/schemas/conversation.schema.json#/$defs/conversation_id"}
        # Musician performance (music.performance.v1): live physical safety/role probe; capability gating lives in event.schema.json.
        payload_schema["properties"]["performer_role"] = {"enum": ["musician", "other"]}
    if value.get("schema") == "synth.event.v2" and payload_type == "profile_refresh":
        # A refresh that answers the NPC editor's "Update now" (wake topic profile.refresh_requested).
        payload_schema = dict(payload_schema)
        payload_schema["properties"] = dict(payload_schema["properties"])
        payload_schema["properties"]["requested"] = {"type": "boolean"}
    if value.get("schema") == "synth.event.v2" and payload_type == "activate":
        # agents.deactivate.v1: v2 activate accepts source "manual_off" when capability-gated in event.schema.json.
        payload_schema = dict(payload_schema)
        payload_schema["properties"] = dict(payload_schema["properties"])
        payload_schema["properties"]["source"] = {"enum": ["manual", "automatic", "manual_off"]}
    if value.get("schema") == "synth.event.v2" and payload_type == "cancel":
        catalog_path = PROTOCOL / "v2/schemas/conversation.schema.json"
        payload_schema = {"$ref": "#/$defs/cancel"}
    if value.get("schema") == "synth.response.line.v2" and payload_type == "response_start":
        catalog_path = PROTOCOL / "v2/schemas/conversation.schema.json"
        payload_schema = {"$ref": "#/$defs/response_start"}
    if value.get("schema") == "synth.response.line.v2" and payload_type == "dialogue":
        # Explicit native-turn marker: only a receipt-owned native-turn line carries it, always true.
        payload_schema = dict(payload_schema)
        payload_schema["properties"] = dict(payload_schema["properties"])
        payload_schema["properties"]["native_turn"] = {"const": True}
        payload_schema["properties"]["receipt_required"] = {"const": True}
        # Spectator (dialogue.spectator.v1): an NPC line addressed to the player, with its request's admitted policy revision.
        payload_schema["properties"]["player_directed"] = {"const": True}
        payload_schema["properties"]["spectator_revision"] = {"$ref": "../../v2/schemas/spectator-sync.schema.json#/$defs/revision"}
        # Gesture idles (speech.gesture.v1): the first line of a direct NPC reply may name one IDLE.
        payload_schema["properties"]["gesture"] = {"$ref": "../../v2/schemas/response-line.schema.json#/$defs/gesture"}
        payload_schema["properties"]["drunk_until_ticks"] = {"type": "integer", "minimum": 1, "maximum": 9007199254740991}
        # Musician performance (music.performance.v1): spoken intro and full-duration sung performance markers.
        payload_schema["properties"]["music_song_intro"] = {"const": True}
        payload_schema["properties"]["music_song"] = {"const": True}
        # Optional silent-player subtitle reading-time gate.
        payload_schema["properties"]["speak_player_lines"] = {"type": "boolean"}
        # Optional server-resolved facial expression and action feedback notices (additive, backwards-compatible).
        payload_schema["properties"]["expression"] = {"$ref": "../../v2/schemas/response-line.schema.json#/$defs/expression"}
        payload_schema["properties"]["action_feedback"] = {"enum": ["unclear", "unavailable", "item_missing"]}
        payload_schema["properties"]["action_feedback_item"] = {"type": "string", "minLength": 1, "maxLength": 40}
    if value.get("schema") == "synth.event.v2" and payload_type == "context":
        catalog_path = PROTOCOL / "v2/schemas/context.schema.json"
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type == "trigger":
        catalog_path = PROTOCOL / "v2/schemas/trigger.schema.json"
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type == "diary_request":
        catalog_path = PROTOCOL / "v2/schemas/diary-request.schema.json"
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type == "action_result":
        catalog_path = PROTOCOL / "v2/schemas/action-result-payload.schema.json"
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type in {"social_task_request", "social_task_progress"}:
        catalog_path = PROTOCOL / "v2/schemas" / ("social-task-request.schema.json" if payload_type == "social_task_request" else "social-task-progress.schema.json")
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type == "speech_receipt":
        catalog_path = PROTOCOL / "v2/schemas/speech-receipt.schema.json"
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type == "save_created":
        catalog_path = PROTOCOL / "v2/schemas/save-created.schema.json"
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type == "save_rollback":
        catalog_path = PROTOCOL / "v2/schemas/save-rollback.schema.json"
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type == "location_catalog":
        catalog_path = PROTOCOL / "v2/schemas/location-catalog.schema.json"
        payload_schema = load_json(catalog_path)
    runtime_actor_payloads = {"runtime_actor_register": "runtime-actor-register.schema.json",
                              "runtime_actor_retire": "runtime-actor-retire.schema.json",
                              "runtime_actor_sync": "runtime-actor-sync.schema.json"}
    if value.get("schema") == "synth.event.v2" and payload_type in runtime_actor_payloads:
        catalog_path = PROTOCOL / "v2/schemas" / runtime_actor_payloads[payload_type]
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type in {"note_read", "note_share"}:
        catalog_path = PROTOCOL / "v2/schemas/note.schema.json"
        payload_schema = {"$ref": "#/$defs/" + ("read" if payload_type == "note_read" else "share")}
    if value.get("schema") == "synth.event.v2" and payload_type == "npc_hypnosis":
        catalog_path = PROTOCOL / "v2/schemas/npc-hypnosis.schema.json"
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type == "npc_add":
        catalog_path = PROTOCOL / "v2/schemas/npc-add.schema.json"
        payload_schema = load_json(catalog_path)
    if value.get("schema") == "synth.event.v2" and payload_type == "place_name":
        catalog_path = PROTOCOL / "v2/schemas/place-name.schema.json"
        payload_schema = load_json(catalog_path)
    narrator_payloads = {"narrator_command": "command", "narrator_turn": "turn", "narrator_receipt": "receipt",
                         "narrator_reply": "reply", "narrator_state": "state"}
    if value.get("schema") in {"synth.event.v2", "synth.response.line.v2"} and payload_type in narrator_payloads:
        catalog_path = PROTOCOL / "v2/schemas/narrator.schema.json"
        payload_schema = {"$ref": "#/$defs/" + narrator_payloads[payload_type]}
    if value.get("schema") == "synth.response.line.v2" and payload_type == "action"             and value.get("payload", {}).get("action", {}).get("name") == "barter":
        catalog_path = PROTOCOL / "v2/schemas/response-line.schema.json"
        payload_schema = {"type": "object", "additionalProperties": False, "required": ["action"],
                          "properties": {"action": {"$ref": "barter-action.schema.json"}}}
    # A player-confirmed action (action.player_confirm) is checked whole against its own schema by response-line.schema.json.
    if value.get("schema") == "synth.response.line.v2" and payload_type == "action"             and value.get("payload", {}).get("action", {}).get("name") in PLAYER_CONFIRM_ACTIONS:
        catalog_path = PROTOCOL / "v2/schemas/response-line.schema.json"
        payload_schema = {"type": "object", "additionalProperties": False, "required": ["action"],
                          "properties": {"action": {"$ref": "confirm-action.schema.json"}}}
    # An action another mod registered (action.plugin) is checked whole against its own schema by response-line.schema.json.
    if value.get("schema") == "synth.response.line.v2" and payload_type == "action" \
            and value.get("payload", {}).get("action", {}).get("name") == "plugin_action":
        catalog_path = PROTOCOL / "v2/schemas/response-line.schema.json"
        payload_schema = {"type": "object", "additionalProperties": False, "required": ["action"],
                          "properties": {"action": {"$ref": "plugin-action.schema.json"}}}
    # A v2 init may declare the plugin actions other mods registered; the capability rule is checked below.
    if value.get("schema") == "synth.event.v2" and payload_type == "init":
        payload_schema = dict(payload_schema)
        payload_schema["properties"] = dict(payload_schema["properties"])
        payload_schema["properties"]["plugin_actions"] = {"$ref": "../../v2/schemas/plugin-actions.schema.json"}
    if value.get("schema") == "synth.response.line.v2" and payload_type == "social_task":
        catalog_path = PROTOCOL / "v2/schemas/response-line.schema.json"
        payload_schema = {"type": "object", "additionalProperties": False, "required": ["task"],
                          "properties": {"task": {"$ref": "social-task.schema.json"}}}
    if payload_schema is None:
        raise ValidationError(f"{path}: no payload schema for {payload_type!r}")
    validate(value.get("payload"), payload_schema, catalog_path, f"{path}:payload")
    payload = value.get("payload", {})
    # A runtime actor answer carries its result as JSON in the status detail (identity.runtime_actors).
    if value.get("schema") == "synth.response.line.v2" and payload_type == "status" and payload.get("code") == "runtime_actor_result":
        result_path = PROTOCOL / "v2/schemas/runtime-actor-result.schema.json"
        validate(parse_json(payload.get("detail", "")), load_json(result_path), result_path, f"{path}:payload.detail")
    # An in-game Hypnosis result carries its changed fields and undo token as JSON in the status detail (npc.hypnosis.v1).
    if value.get("schema") == "synth.response.line.v2" and payload_type == "status"             and payload.get("code") in {"npc_hypnosis_applied", "npc_hypnosis_undone"}:
        result_path = PROTOCOL / "v2/schemas/npc-hypnosis.schema.json"
        validate(parse_json(payload.get("detail", "")), {"$ref": "#/$defs/result"}, result_path, f"{path}:payload.detail")
    # Object NPCs: a registration or each listed object NPC is JSON in the status detail (npc.object.v1).
    if value.get("schema") == "synth.response.line.v2" and payload_type == "status" \
            and payload.get("code") in {"object_npc_registered", "object_npc_listed"}:
        result_path = PROTOCOL / "v2/schemas/npc-add.schema.json"
        validate(parse_json(payload.get("detail", "")),
                 {"$ref": "#/$defs/" + ("registered" if payload.get("code") == "object_npc_registered" else "listed")},
                 result_path, f"{path}:payload.detail")
    # /place: a refusal names its reason in the status detail.
    if value.get("schema") == "synth.response.line.v2" and payload_type == "status" and payload.get("code") == "place_refused":
        validate(payload.get("detail"), {"$ref": "#/$defs/refusal"}, PROTOCOL / "v2/schemas/place-name.schema.json",
                 f"{path}:payload.detail")
    # A save rollback offer carries its counts as JSON in the status detail (session.save_rollback).
    if value.get("schema") == "synth.response.line.v2" and payload_type == "status" and payload.get("code") == "save_rollback_offered":
        offer_path = PROTOCOL / "v2/schemas/save-rollback.schema.json"
        validate(parse_json(payload.get("detail", "")), {"$ref": "#/$defs/offer"}, offer_path, f"{path}:payload.detail")
    if payload_type == "dialogue" and payload.get("player_directed") is True and not payload.get("speaker", {}).get("form_id"):
        raise ValidationError(f"{path}: a player-directed marker requires an identified NPC speaker")
    if payload_type == "dialogue" and payload.get("receipt_required") is True:
        if "native_turn" in payload or not payload.get("speaker", {}).get("form_id") or value.get("context_sequence", 0) < 1:
            raise ValidationError(f"{path}: ordinary receipt marker requires a bound NPC dialogue line")
    if payload_type in {"social_task_request", "social_task_progress"}:
        if value.get("protocol_version") != 2 or value.get("runtime_variant") != "flat" or not {
            "social.tasks.v1", "context.saved_anchor", "dialogue.turn_ownership"
        }.issubset(value.get("capabilities", [])):
            raise ValidationError(f"{path}: social tasks require negotiated saved v2 flat ownership")
    if payload_type == "speech_receipt":
        capabilities = set(value.get("capabilities", []))
        if ("dialogue.turn_ownership" not in capabilities
                or not {"dialogue.native_turn", "dialogue.delivery_receipts"} & capabilities
                or not payload["line_id"].startswith(payload["dialogue_request_id"] + ":dialogue:")):
            raise ValidationError(f"{path}: speech receipt requires negotiated ownership of its exact line")
    if payload_type in {"narrator_command", "narrator_turn", "narrator_receipt"}:
        if value.get("protocol_version") != 2 or int(value.get("context_sequence", 0)) < 1 or not {
            "narrator.private.v1", "context.saved_anchor", "dialogue.turn_ownership"
        }.issubset(value.get("capabilities", [])):
            raise ValidationError(f"{path}: private narrator requires a bound, saved, owned v2 context")
    if payload_type == "narrator_receipt" and payload["line_id"] != payload["narrator_request_id"] + ":narrator":
        raise ValidationError(f"{path}: narrator receipt must name its exact reply line")
    if payload_type == "narrator_reply" and value["line_id"] != value["request_id"] + ":narrator":
        raise ValidationError(f"{path}: narrator reply line is not owned by its request")
    if payload_type == "narrator_state" and payload["state_id"] == 0 and "selected" in payload:
        raise ValidationError(f"{path}: an empty narrator state has no selection")
    if payload_type == "input_text" and "intent" in payload:
        if not {"dialogue.native_turn", "dialogue.turn_ownership"}.issubset(value.get("capabilities", [])) or                 value.get("protocol_version") != 2 or int(value.get("context_sequence", 0)) < 1:
            raise ValidationError(f"{path}: conversation intent requires a bound native-turn context")
    vr = value.get("runtime_variant") == "vr"
    supported_context = value.get("protocol_version") == 2 and (
        value.get("runtime_variant") == "flat" or (vr and value.get("runtime_version") == "1.2.72")
    )
    if payload_type == "context" and "location_ref" in payload.get("world", {}):
        if not supported_context or "context.location_identity" not in value.get("capabilities", []):
            raise ValidationError(f"{path}: canonical location requires v2 location identity on flat or VR 1.2.72")
    if payload_type == "context" and "location_ancestry" in payload.get("world", {}):
        world = payload["world"]
        reference = world.get("location_ref")
        if reference is None or "context.location_ancestry" not in value.get("capabilities", []):
            raise ValidationError(f"{path}: location ancestry requires negotiated location identity")
        runtime = int(reference["form_id"], 16)
        local = runtime & 0xFFF if runtime >> 24 == 0xFE else runtime & 0xFFFFFF
        chain = world["location_ancestry"]["chain"]
        keys = {(entry["origin_plugin"].lower(), entry["local_form_id"]) for entry in chain}
        if runtime >> 24 == 0xFF or chain[0]["origin_plugin"] != reference["origin_plugin"] \
                or int(chain[0]["local_form_id"], 16) != local or len(keys) != len(chain):
            raise ValidationError(f"{path}: location ancestry is not the plugin-local chain of location_ref")
    flat_wait = {"context.wait_state", "action.wait_verified"}
    vr_wait = {"context.vr_wait_state.v1", "action.vr_wait_verified.v1"}
    wait_caps = vr_wait if vr else flat_wait
    caps=set(value.get("capabilities", []))
    if "action.worn_gear.v1" in caps and (not supported_context or vr or
            not {"action.unequip_item", "action.inventory_observation", "dialogue.turn_ownership"} <= caps):
        raise ValidationError(f"{path}: worn gear requires owned flat v2 equipment observations")
    if payload_type == "action" and "worn" in payload.get("action", {}).get("arguments", {}):
        if not supported_context or vr or not value.get("context_sequence"):
            raise ValidationError(f"{path}: worn gear needs a bound flat v2 action")
    if payload_type == "status":
        code = payload.get("code", "")
        if payload.get("observed_deaths") and (not vr or not payload.get("actor_resurrections")
                or code not in {"init_accepted", "init_action_inventory_accepted", "init_vr_exchange_inventory_accepted"}):
            raise ValidationError(f"{path}: observed deaths require an acknowledged VR return watch")
        if payload.get("worn_gear") and ((vr and code not in {"init_action_inventory_accepted", "init_vr_exchange_inventory_accepted"}) or not code.startswith("init_") or not code.endswith("_inventory_accepted")):
            raise ValidationError(f"{path}: worn gear requires an inventory acknowledgement")
    wait_verbs = {"action.wait_here", "action.release_wait"}
    if (flat_wait if vr else vr_wait) & caps:
        raise ValidationError(f"{path}: wrong Wait runtime")
    if wait_caps & caps or (vr and wait_verbs & caps):
        if not supported_context or "dialogue.turn_ownership" not in caps or (
                vr and not (wait_caps | wait_verbs | {"action.order_verified", "dialogue.native_turn"}) <= caps):
            raise ValidationError(f"{path}: incomplete native Wait grant")
    if payload_type == "context" and any("wait_held" in state for state in payload.get("actor_states", [])):
        if ("context.vr_wait_state.v1" if vr else "context.wait_state") not in caps:
            raise ValidationError(f"{path}: owned wait state requires negotiated capability")
    # VR 1.2.72 takes the same 512-row inventory extension as flat.
    extended_runtime = value.get("runtime_variant") == "flat" or (vr and value.get("runtime_version") == "1.2.72")
    if payload_type == "action_result" and payload.get("result", {}).get("schema") == "synth.action.result.v2":
        if value.get("protocol_version") != 2 or not {"action.inventory_observation", "dialogue.turn_ownership"}.issubset(value.get("capabilities", [])):
            raise ValidationError(f"{path}: post-action inventory requires owned v2 capability")
        if len(payload["result"]["inventory"]["items"]) > 32 and (not extended_runtime or "context.inventory_512" not in value.get("capabilities", [])):
            raise ValidationError(f"{path}: post-action extended inventory requires flat or VR 1.2.72 capability")
    if payload_type == "context" and any(len(state["inventory"]) > 32 for state in payload.get("actor_states", [])):
        if value.get("protocol_version") != 2 or not extended_runtime or "context.inventory_512" not in value.get("capabilities", []):
            raise ValidationError(f"{path}: extended inventory requires v2 flat or VR 1.2.72 capability")
    if payload_type == "trigger" and payload.get("kind") in {"player_reaction", "companion_combat_comment"} and int(payload["event_id"][7:]) > 9007199254740991:
        raise ValidationError(f"{path}: player reaction ID exceeds wire-safe integer")
    if payload_type == "trigger" and payload.get("kind") == "world_reaction" and int(payload["event_id"][6:]) > 9007199254740991:
        raise ValidationError(f"{path}: world reaction ID exceeds wire-safe integer")
    if payload_type == "trigger" and payload.get("kind") == "overheard_reaction" and int(payload["event_id"][9:]) > 9007199254740991:
        raise ValidationError(f"{path}: overheard reaction ID exceeds wire-safe integer")
    if payload_type == "trigger" and "candidates" in payload:
        # The asked actor is one of the offered speakers, and every offer belongs to its playthrough.
        key = lambda actor: (actor["form_id"].upper(), actor["origin_plugin"].lower(), actor["playthrough_id"])
        offered = [key(actor) for actor in payload["candidates"]]
        if len(set(offered)) != len(offered) or key(payload["actor"]) not in offered \
                or any(actor["playthrough_id"] != payload["actor"]["playthrough_id"] for actor in payload["candidates"]):
            raise ValidationError(f"{path}: event comment candidates must be distinct, same-playthrough and include the actor")
    if payload_type == "context" and "actor_events" in payload:
        batch = payload["actor_events"]
        if not supported_context or "context.actor_events" not in caps:
            raise ValidationError(f"{path}: native actor events require v2 actor capability on flat or VR 1.2.72")
        if vr:
            seen_transitions = set()
            player = payload["player"]
            if ("context.actor_events.resurrected.v1" not in caps or int(player["form_id"], 16) != 0x14
                    or player["playthrough_id"] != payload["playthrough_id"]
                    or int(payload.get("world", {}).get("game_time_ticks", 0)) < 1):
                raise ValidationError(f"{path}: VR transitions require negotiated, owned context with game time")
        if int(batch["batch_id"][6:]) > 9007199254740991:
            raise ValidationError(f"{path}: actor batch ID exceeds wire-safe integer")
        for record in batch["events"]:
            if vr:
                # Match server ingress against the entire snapshot before checking the single subject's state.
                actor = record["actor"]
                form = int(actor["form_id"], 16)
                death = record["kind"] == "death" and "context.actor_events.observed_death.v1" in caps
                if (form in seen_transitions or (not death and record["kind"] != "resurrected")
                        or any(record[key] is not None for key in ("other_form_id", "other_actor", "item")) or form == 0x14 or form >> 24 == 0xFF
                        or actor["playthrough_id"] != payload["playthrough_id"]):
                    raise ValidationError(f"{path}: VR actor events require a persistent NPC transition")
                seen_transitions.add(form)
                matches = [state for state in payload.get("actor_states", [])
                           if state["actor"]["form_id"].lower() == actor["form_id"].lower()
                           and state["actor"]["origin_plugin"].lower() == actor["origin_plugin"].lower()
                           and state["actor"]["playthrough_id"] == actor["playthrough_id"]]
                if (len(matches) != 1 or matches[0]["disabled"] or matches[0]["alive"] == death
                        or matches[0].get("life_state") != ("dead" if death else "alive")):
                    raise ValidationError(f"{path}: VR transition requires one enabled subject in the reported state")
            other = record["other_actor"]
            if other and (other["form_id"].upper() != str(record["other_form_id"]).upper() or other["playthrough_id"] != record["actor"]["playthrough_id"]):
                raise ValidationError(f"{path}: secondary identity differs from original evidence")
    if payload_type == "context" and "observed_dialogue" in payload:
        observed = payload["observed_dialogue"]
        evidence = observed["witnesses"]
        if "topic_kind" in observed and "context.dialogue_topic" not in value.get("capabilities", []):
            raise ValidationError(f"{path}: dialogue topic requires context.dialogue_topic")
        if value.get("protocol_version") != 2 or value.get("runtime_variant") != "flat" or "context.observed_dialogue" not in value.get("capabilities", []):
            raise ValidationError(f"{path}: observed dialogue requires negotiated v2 flat capability")
        key = lambda actor: (actor["form_id"].upper(), actor["origin_plugin"].lower(), actor["playthrough_id"], actor.get("display_name"))
        audience = [key(actor) for actor in payload["audience"]]
        witnesses = [key(actor) for actor in evidence["actors"]]
        world = payload.get("world", {})
        if int(observed["observation_id"][9:]) > 9007199254740991 or "target" in payload \
                or audience != [key(observed["speaker"])] + witnesses or len(set(audience)) != len(audience) \
                or observed["speaker"]["playthrough_id"] != payload["playthrough_id"] \
                or world.get("scene") != evidence["scene"] or world.get("game_time_ticks") != evidence["game_time_ticks"]:
            raise ValidationError(f"{path}: observed dialogue is not bound to its first-observation scene")
    if payload_type == "context" and "player_event" in payload:
        event = payload["player_event"]
        before, after = event["before"], event["after"]
        vr_player = vr and value.get("runtime_version") == "1.2.72" and "context.vr_player_events.v1" in value.get("capabilities", [])
        if value.get("protocol_version") != 2 or (value.get("runtime_variant") != "flat" and not vr_player)                 or "context.player_events" not in value.get("capabilities", []):
            raise ValidationError(f"{path}: native player event requires v2 flat or VR 1.2.72 capability")
        if int(event["event_id"][7:]) > 9007199254740991 or after["game_time_ticks"] < before["game_time_ticks"] or after["level"] < before["level"]:
            raise ValidationError(f"{path}: invalid player transition ordering or ID")
        if event["kind"] == "level_up" and after["level"] <= before["level"]:
            raise ValidationError(f"{path}: level increase is unproven")
        participants = event.get("participants", [])
        if len({p["form_id"] for p in participants}) != len(participants) or any(
                p["playthrough_id"] != payload["playthrough_id"] or p["observed_game_time_ticks"] > after["game_time_ticks"]
                or p["form_id"] == payload["player"]["form_id"] for p in participants):
            raise ValidationError(f"{path}: combat participant evidence is not bound to this encounter")
        members = event.get("joined", []) + event.get("left", [])
        if len({m["form_id"] for m in members}) != len(members) or any(
                m["playthrough_id"] != payload["playthrough_id"] or m["form_id"] == payload["player"]["form_id"] for m in members):
            raise ValidationError(f"{path}: party members are not bound to this playthrough")
    if value.get("schema") == "synth.response.line.v2" and payload_type == "status" and "location_sync" in payload:
        # The catalog sync verdict only accompanies a granted catalog: a client never exports into a server that does not store.
        if payload.get("location_catalog") is not True or not str(payload.get("code", "")).startswith("init_"):
            raise ValidationError(f"{path}: location_sync requires an init acknowledgement that grants location_catalog")
    if payload_type == "context":
        for quest in payload.get("active_quests", []):
            if "vr_journal" not in quest:
                continue
            rows = quest["vr_journal"]["rows"]
            if len(rows) > 4 and "context.vr_journal.v2" not in value.get("capabilities", []):
                raise ValidationError(f"{path}: extended VR journal requires v2 offer")
            if (value.get("protocol_version") != 2 or value.get("runtime_variant") != "vr"
                    or value.get("runtime_version") != "1.2.72"
                    or not {"context.vr_quest_stage.v1", "context.vr_journal.v1"}.issubset(value.get("capabilities", []))
                    or payload["player"]["form_id"] != "0x00000014" or payload["player"]["origin_plugin"] != "Fallout4.esm"
                    or payload["player"]["playthrough_id"] != payload["playthrough_id"]
                    or payload.get("active_quests_observation") != "partial" or quest["form_id"].lower().startswith("0xff")
                    or quest.get("objectives_observation") != "partial" or quest["objectives"] or "tracked" in quest
                    or len({row["index"] for row in rows}) != len(rows)
                    or sum(row["state"] == "displayed" for row in rows) != quest["active_objectives"]):
                raise ValidationError(f"{path}: invalid VR journal observation")
    if payload_type == "context" and "quest_events" in payload:
        vr = value.get("runtime_variant") == "vr" and value.get("runtime_version") == "1.2.72"
        capability = "context.vr_quest_stage.v1" if vr else "context.quest_events"
        if value.get("protocol_version") != 2 or (not vr and value.get("runtime_variant") != "flat") or capability not in value.get("capabilities", []):
            raise ValidationError(f"{path}: native quest batch requires v2 capability")
        if vr:
            records = payload["quest_events"]["events"]
            if len(records) != 1:
                raise ValidationError(f"{path}: VR requires one stage")
            record = records[0]
            matches = [q for q in payload["active_quests"] if q["form_id"].lower() == record["form_id"].lower()]
            if (record["kind"] != "stage" or record["visibility_sequence"] != 0
                    or payload["player"]["form_id"] != "0x00000014" or payload["player"]["origin_plugin"] != "Fallout4.esm"
                    or payload["player"]["playthrough_id"] != payload["playthrough_id"]
                    or record["form_id"].lower().startswith("0xff") or payload.get("active_quests_observation") != "partial"
                    or len(matches) != 1 or "tracked" in matches[0] or matches[0]["origin_plugin"] != record["origin_plugin"]
                    or matches[0]["current_stage"] != record["stage"] or matches[0]["active_objectives"] < 1
                    or ("vr_journal" not in matches[0] and matches[0]["active_objectives"] != 1)
                    or matches[0].get("objectives_observation") != "partial" or matches[0]["objectives"]):
                raise ValidationError(f"{path}: VR requires a visible current stage")
        if any(event["visibility_sequence"] >= payload["snapshot_sequence"] for event in payload["quest_events"]["events"]):
            raise ValidationError(f"{path}: quest visibility witness must precede context or use zero")
    vr_observations = (value.get("runtime_variant") == "vr" and value.get("runtime_version") == "1.2.72"
                       and "context.vr_observations.v1" in value.get("capabilities", []))
    vr_reading_text = (value.get("runtime_variant") == "vr" and value.get("runtime_version") == "1.2.72"
                       and "context.vr_reading_text.v1" in value.get("capabilities", []))
    if payload_type == "context" and "reading_event" in payload:
        if value.get("protocol_version") != 2 or not (vr_observations or vr_reading_text or
                (value.get("runtime_variant") == "flat" and "context.reading_events" in value.get("capabilities", []))):
            raise ValidationError(f"{path}: reading event requires negotiated v2 lane capability")
        if int(payload["reading_event"]["event_id"][8:]) > 9007199254740991:
            raise ValidationError(f"{path}: reading event ID exceeds wire-safe integer")
    if payload_type == "context" and "world_events" in payload:
        caps = set(value.get("capabilities", []))
        variant = value.get("runtime_variant")
        if value.get("protocol_version") != 2 or variant not in ("flat", "vr") or (variant == "flat" and "context.world_events" not in caps):
            raise ValidationError(f"{path}: world events require negotiated v2 capability")
        if variant == "vr":
            rows = payload["world_events"]
            rest = rows[0]["kind"] == "mod_event"
            if rest and (not vr_observations or len(rows) != 1):
                raise ValidationError(f"{path}: invalid VR rest observation")
            player = payload["player"]
            base_allowed = {"context.world_events.vr.v1", "context.world_events.activation.v1"}
            detail_cap = "context.world_events.vr_detail.v1"
            discovery_cap = "context.world_events.discovery.v1"
            vr_detail_kinds = {
                "lock_picked", "terminal_hacked", "items_crafted", "settlement_built",
                "player_perk_gained", "player_illness", "player_addicted", "item_picked_up", "location_cleared",
            }
            extensions = {cap for cap in caps if cap.startswith("context.world_events.")}
            vr_detail = detail_cap in extensions
            vr_discovery = discovery_cap in extensions
            optional_vr = {detail_cap, discovery_cap}
            pair = "context.world_events" in caps and base_allowed.issubset(extensions) and extensions.issubset(base_allowed | optional_vr)
            if (extensions and not pair) or (not rest and not pair):
                raise ValidationError(f"{path}: incomplete VR world offer")
            if not rest and (value.get("runtime_version") != "1.2.72" or player["form_id"] != "0x00000014"
                    or player["origin_plugin"] != "Fallout4.esm"):
                raise ValidationError(f"{path}: invalid VR world event contract")
            seen_bases = set()
            for event in ([] if rest else rows):
                kind = event["kind"]
                if kind in vr_detail_kinds and (vr_detail or (kind == "location_cleared" and vr_discovery)):
                    obj = event.get("object")
                    if obj is not None and obj["form_id"].lower().startswith("0xff"):
                        raise ValidationError(f"{path}: VR detail world event object must not be 0xFF")
                    if kind == "item_picked_up" and "actor" in event:
                        raise ValidationError(f"{path}: VR item_picked_up must be a player pickup without actor")
                    continue
                if kind == "location_discovered":
                    if not vr_discovery:
                        raise ValidationError(f"{path}: VR location_discovered requires context.world_events.discovery.v1")
                    obj = event.get("object")
                    if obj is None or obj["form_id"].lower().startswith("0xff"):
                        raise ValidationError(f"{path}: VR location_discovered object must not be 0xFF")
                    continue
                if kind in vr_detail_kinds:
                    raise ValidationError(f"{path}: VR detail world event requires context.world_events.vr_detail.v1")
                if (kind not in ("furniture_used", "object_activated")
                        or event["object"]["form_id"].lower().startswith("0xff")
                        or event["object"]["form_id"].lower() in seen_bases
                        or (kind == "furniture_used" and any(
                            event["actor"][key] != player[key] for key in ("form_id", "origin_plugin", "display_name")))):
                    raise ValidationError(f"{path}: unsupported VR world event or actor")
                seen_bases.add(event["object"]["form_id"].lower())
        ids = [event["event_id"] for event in payload["world_events"]]
        if len(set(ids)) != len(ids) or any(int(event_id[6:]) > 9007199254740991 for event_id in ids):
            raise ValidationError(f"{path}: world event IDs must be unique wire-safe integers")
    if payload_type == "context" and "player_standing" in payload:
        names = [row["faction"] for row in payload["player_standing"]["factions"]]
        if len(set(names)) != len(names):
            raise ValidationError(f"{path}: player standing lists a faction twice")
    if payload_type == "context" and "merchant_stock" in payload:
        stock = payload["merchant_stock"]
        actor = stock["actor"]
        if int(actor["form_id"], 16) == 0 or actor["playthrough_id"] != payload["playthrough_id"]:
            raise ValidationError(f"{path}: merchant stock actor must belong to this playthrough")
        actor_key = lambda a: (a["form_id"].upper(), a["origin_plugin"].lower(), a["playthrough_id"])
        present = {actor_key(a) for a in payload.get("audience", [])}
        present.update(actor_key(state["actor"]) for state in payload.get("actor_states", []))
        if actor_key(actor) not in present:
            raise ValidationError(f"{path}: merchant stock actor is not present in audience or actor_states")
        seen_items = set()
        for item in stock["items"]:
            fid = int(item["form_id"], 16)
            if fid == 0 or (fid == 0x0000000F and item["origin_plugin"].lower() == "fallout4.esm"):
                raise ValidationError(f"{path}: merchant stock items cannot include zero or bottlecaps")
            item_key = (item["form_id"].upper(), item["origin_plugin"].lower())
            if item_key in seen_items:
                raise ValidationError(f"{path}: merchant stock lists an item twice")
            seen_items.add(item_key)
    if payload_type == "context" and "power_armor_detail" in payload:
        pa = payload["power_armor_detail"]
        broken = set(pa["broken_pieces"])
        damaged = set(pa["damaged_pieces"])
        if broken & damaged:
            raise ValidationError(f"{path}: power armor detail lists a slot as both broken and damaged")
        if pa["equipped_pieces"] + len(broken) > 6 or len(damaged) > pa["equipped_pieces"]:
            raise ValidationError(f"{path}: power armor detail plate counts exceed six slots")
    if payload_type == "context" and "player_stats" in payload:
        stats = payload["player_stats"]
        if stats["observation"] == "complete" and not stats["counters"]:
            raise ValidationError(f"{path}: complete player stats require at least one counter")
    if payload_type == "init" and "plugin_actions" in payload:
        ids = [declaration["id"] for declaration in payload["plugin_actions"]]
        if "action.plugin" not in value.get("capabilities", []) or len(set(ids)) != len(ids):
            raise ValidationError(f"{path}: plugin actions require action.plugin and unique ids")
    if payload_type == "context" and "loaded_context" in payload:
        if "context.saved_anchor" not in value.get("capabilities", []) or payload["loaded_context"]["playthrough_id"] != payload["playthrough_id"]:
            raise ValidationError(f"{path}: unnegotiated or cross-playthrough loaded context")


def verify_fixtures(version: Path = V1) -> int:
    checked = 0
    # Wake-up hints and direct chat and Settings HTTP bodies are not events. They
    # stay out of the event fixture directories that the server's ingress tests replay.
    extras = [version / "fixtures" / name for name in ("notify", "chat", "diary", "profiles", "known", "narrator") if (version / "fixtures" / name).is_dir()]
    valid_dirs = [version / "fixtures/valid"] + [extra / "valid" for extra in extras]
    invalid_dirs = [version / "fixtures/invalid"] + [extra / "invalid" for extra in extras]
    for path in sorted(item for directory in valid_dirs for item in directory.iterdir()):
        lines = path.read_text(encoding="utf-8").splitlines() if path.suffix == ".ndjson" else [path.read_text(encoding="utf-8")]
        values = []
        for line in lines:
            value = parse_json(line)
            schema_path = schema_for_fixture(path, value)
            validate(value, load_json(schema_path), schema_path, str(path))
            validate_payloads(value, path)
            values.append(value)
            checked += 1
        if path.suffix == ".ndjson":
            types = [value["type"] for value in values]
            if not types or types[0] != "response_start" or types[-1] != "response_end" or types.count("response_end") != 1:
                raise ValidationError(f"{path}: invalid stream lifecycle")
            correlation = {(v["request_id"], v["turn_id"], v["generation"], v["runtime_variant"], v["protocol_version"], v.get("context_sequence", 0)) for v in values}
            if len(correlation) != 1:
                raise ValidationError(f"{path}: inconsistent stream correlation")
            line_ids = [v["line_id"] for v in values]
            if len(line_ids) != len(set(line_ids)):
                raise ValidationError(f"{path}: duplicate line ids")
    for path in sorted(item for directory in invalid_dirs for item in directory.iterdir()):
        try:
            lines = path.read_text(encoding="utf-8").splitlines() if path.suffix == ".ndjson" else [path.read_text(encoding="utf-8")]
            for line in lines:
                value = parse_json(line)
                schema_path = schema_for_fixture(path, value)
                validate(value, load_json(schema_path), schema_path, str(path))
                validate_payloads(value, path)
        except (json.JSONDecodeError, ValidationError, TypeError):
            checked += 1
            continue
        raise ValidationError(f"{path}: invalid fixture unexpectedly passed")
    return checked


def verify_schema_closure(version: Path = V1) -> int:
    checked = 0
    for path in sorted((version / "schemas").glob("*.json")):
        value = load_json(path)
        if value.get("type") == "object" and value.get("additionalProperties") is not False:
            raise ValidationError(f"{path}: root object schema is not closed")
        checked += 1
    return checked


def protocol_files(root: Path) -> list[Path]:
    # pathlib's native ordering differs between Windows and Linux; the wire manifest must not.
    return sorted((path for path in root.rglob("*") if path.is_file() and path.name != "manifest.sha256"),
                  key=lambda path: path.relative_to(root).as_posix())


def generate_manifest(version: Path = V1) -> str:
    rows = []
    for path in protocol_files(version):
        rows.append(f"{hashlib.sha256(path.read_bytes()).hexdigest()}  {path.relative_to(version).as_posix()}")
    return "\n".join(rows) + "\n"


def verify_canonical_bytes() -> int:
    checked = 0
    for path in protocol_files(PROTOCOL):
        data = path.read_bytes()
        if data.startswith(b"\xef\xbb\xbf") or b"\r" in data or not data.endswith(b"\n") or data.endswith(b"\n\n"):
            raise ValidationError(f"{path}: non-canonical text bytes")
        checked += 1
    for version in VERSIONS:
        expected = generate_manifest(version)
        manifest = version / "manifest.sha256"
        if not manifest.exists() or manifest.read_text(encoding="utf-8") != expected:
            raise ValidationError(f"{manifest} is missing or stale; run with --write-manifest")
    return checked


def main() -> int:
    parser = argparse.ArgumentParser()
    # Kept so older commands still run: client and server now read the same protocol/ tree.
    parser.add_argument("--peer", type=Path, help="ignored; there is one shared protocol/ tree")
    parser.add_argument("--write-manifest", action="store_true")
    args = parser.parse_args()
    if args.write_manifest:
        for version in VERSIONS:
            (version / "manifest.sha256").write_text(generate_manifest(version), encoding="utf-8", newline="\n")
    schemas = sum(verify_schema_closure(version) for version in VERSIONS)
    fixtures = sum(verify_fixtures(version) for version in VERSIONS)
    files = verify_canonical_bytes()
    if args.peer:
        print("--peer ignored: client/ and server/ share the root protocol/ tree, so there is no mirror to compare")
    print(f"protocol verification passed: schemas={schemas} fixture-cases={fixtures} canonical-files={files}")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except ValidationError as error:
        print(f"protocol verification failed: {error}", file=sys.stderr)
        raise SystemExit(1)
