<?php

declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

// The hook names of the extension API. A filter receives a payload array and returns one; an event only
// observes. Names follow chevo where SYNTH has the same moment (README.md lists where each one fires).
//
// API 1.1 added the hooks marked below to the four of 1.0 (the 1.0 names and payloads are unchanged), so every
// extension written for 1.0 still loads: a manifest asking for ^1.0 is accepted by a 1.1 host. API 1.3 adds the
// manifest's `content` and the automations permission. API 1.4 adds the unified settings form, `ingame_page`,
// `image`, `page`, and the owner-only `plugin.settings.changed` event.
final class Hooks
{
    public const API_VERSION = '1.4';

    // ---- Filters: run while the game or the dashboard waits. ----

    // 1.0
    public const DIALOGUE_CONTEXT_SECTIONS = 'dialogue.context.sections';
    public const DIALOGUE_PROMPT_MESSAGES = 'dialogue.prompt.messages';
    // 1.1
    public const API_REQUEST = 'api.request';
    public const API_RESPONSE = 'api.response';
    public const GAME_EVENT_RECEIVED = 'game.event.received';
    public const DIALOGUE_REQUEST_RECEIVED = 'dialogue.request.received';
    public const DIALOGUE_LISTENER_RESOLVED = 'dialogue.listener.resolved';
    public const DIALOGUE_RESPONSE_SCHEMA = 'dialogue.response.schema';
    public const DIALOGUE_REPLY_PARSED = 'dialogue.reply.parsed';
    public const TTS_TEXT = 'tts.text';

    // ---- Events: observe only; their result and failures never reach the caller. ----

    // 1.0 (deferrable, see DEFERRABLE)
    public const GAME_CONTEXT_RECEIVED = 'game.context.received';
    public const DIALOGUE_REPLY_COMPLETED = 'dialogue.reply.completed';
    // 1.1 (always inline: they mark a moment that is over before a worker could run)
    public const APP_BOOT = 'app.boot';
    public const SAVE_CREATED = 'save.created';
    public const SAVE_LOADED = 'save.loaded';
    // 1.4 (inline, owner-only: fires only to the extension whose own settings changed)
    public const PLUGIN_SETTINGS_CHANGED = 'plugin.settings.changed';

    // Committed observations can use the existing event worker.
    public const GAME_EVENT_RECORDED = 'game.event.recorded';
    public const NPC_REGISTERED = 'npc.registered';
    public const PLAYTHROUGH_STARTED = 'playthrough.started';

    public const CORE_ACTION_COMPLETED = 'core.action.completed';
    public const NPC_SAVED = 'npc.saved';
    public const MEMORY_RECORDED = 'memory.recorded';
    public const DIARY_PUBLISHED = 'diary.published';
    public const NPC_PLAN_FINISHED = 'npc.plan.finished';

    public const COMMITTED_CHANGES = [
        self::CORE_ACTION_COMPLETED, self::NPC_SAVED, self::MEMORY_RECORDED,
        self::DIARY_PUBLISHED, self::NPC_PLAN_FINISHED,
    ];

    public const FILTERS = [
        self::DIALOGUE_CONTEXT_SECTIONS, self::DIALOGUE_PROMPT_MESSAGES, self::API_REQUEST, self::API_RESPONSE,
        self::GAME_EVENT_RECEIVED, self::DIALOGUE_REQUEST_RECEIVED, self::DIALOGUE_LISTENER_RESOLVED,
        self::DIALOGUE_RESPONSE_SCHEMA, self::DIALOGUE_REPLY_PARSED, self::TTS_TEXT,
    ];
    public const EVENTS = [
        ...self::COMMITTED_CHANGES,
        self::GAME_CONTEXT_RECEIVED, self::DIALOGUE_REPLY_COMPLETED, self::APP_BOOT, self::SAVE_CREATED, self::SAVE_LOADED,
        self::GAME_EVENT_RECORDED, self::NPC_REGISTERED, self::PLAYTHROUGH_STARTED, self::PLUGIN_SETTINGS_CHANGED,
    ];

    /** Events a DeferredEventSink may take; every other event runs inline. */
    public const DEFERRABLE = [...self::COMMITTED_CHANGES, self::GAME_CONTEXT_RECEIVED, self::DIALOGUE_REPLY_COMPLETED,
        self::GAME_EVENT_RECORDED, self::NPC_REGISTERED, self::PLAYTHROUGH_STARTED];

    public static function all(): array
    {
        return [...self::FILTERS, ...self::EVENTS];
    }
}
