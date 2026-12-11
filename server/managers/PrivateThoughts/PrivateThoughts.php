<?php

/**
 * Checks, attaches and reads an NPC's private thought: an unspoken reflection kept with one of its own replies.
 *
 * The privacy is in-fiction: a thought is never spoken, never shown to another NPC and never turned into memory, but the
 * owner (the player running the server) can read it again in the Event Log viewer.
 *
 * - Request. When SETTING resolves to on for the speaking NPC, the main JSON dialogue pipeline asks for the optional reply
 *   field FIELD (requestField()). Only native (protocol v2) requests on a driver that reports its finish reason ask for it.
 * - Extract. The logged provider wrapper notes the raw reply of the request's 'standard' call and its finish reason
 *   (noteReply()). A thought is kept only from a reply the provider ended with "stop", only when it is clean text of 1 to
 *   MAX_LENGTH characters and the reply's character, when named, is the owner (extract()).
 * - Attach. After the turn's lines are emitted (attachNoted()), the thought goes to the owner's first line of the request:
 *   waiting on it while its delivery receipt is open, or straight onto its heard history row. Storage and its rules are in
 *   PrivateThoughtDao and migration Version20261208140000 (bind when heard, purge when it closes unheard).
 * - Read. Up to MAX_PROMPT_THOUGHTS thoughts on lines of the owner's own fetched history come back in its next prompt as a
 *   [YOUR PRIVATE THOUGHTS] block (promptBlock()). Another NPC's prompt never reads them: the read is keyed by owner.
 * - File logs never hold a thought (PrivateReplyAudit); the database request log keeps the raw reply.
 *
 * The setting resolves NPC -> profile -> global -> default (off) through ConfigManager::explain(). Failures never fail the
 * dialogue: anything that cannot be read or stored is logged without the thought and treated as off.
 */
declare(strict_types=1);

namespace Synth\Managers\PrivateThoughts;

use JsonException;
use Synth\Core\DbManager\Dao\PrivateThoughtDao;
use Synth\Lib\Logger;
use Synth\Managers\ConfigManager\ConfigManager;
use Throwable;

final class PrivateThoughts
{
    // The chevo name of the switch. SynthServer stores it as the general setting SETTING_KEY (conf/conf_schema.json, scope
    // profile), as the profile metadata key SETTING_KEY and as the NPC override extended_data[SETTING_KEY].
    public const SETTING = 'dialogue.private_thoughts.enabled';
    public const SETTING_KEY = 'PRIVATE_THOUGHTS_ENABLED';

    // The optional reply field the model writes the thought in.
    public const FIELD = 'internal_thought';

    // The longest thought kept, in characters.
    public const MAX_LENGTH = 600;

    // What the model is told about the field.
    public const INSTRUCTIONS = 'Write message first. After all other fields, write internal_thought: one or two brief sentences '
        . 'in your own character voice, at most 600 characters, never spoken aloud. Reflect on an observation, motive or decision '
        . 'grounded in what you know. Keep uncertainty explicit; do not invent facts or speak to anyone. Use an empty string when '
        . 'no useful reflection arises. Never put private thoughts in message.';

    // The most thoughts one prompt shows again, and the most history ids one read looks at.
    public const MAX_PROMPT_THOUGHTS = 4;
    public const MAX_READ_IDS = 64;

    // The prompt block's markers; PrivateReplyAudit removes everything between them from file logs.
    public const BLOCK_START = '[YOUR PRIVATE THOUGHTS]';
    public const BLOCK_END = '[/YOUR PRIVATE THOUGHTS]';

    // Connector drivers whose wrapper reports the provider's finish reason; no other driver is asked for the field.
    public const DRIVERS = ['openaijson', 'openrouterjson'];

    // Request types of the main pipeline whose reply is not an NPC's own spoken dialogue line.
    private const NON_DIALOGUE_REQUESTS = ['diary', 'diary_followers', 'vision', 'narration', 'narrator_inputtext', 'narrator_welcome',
        'narrator_quest_comment', 'cheatmode', 'funcret', 'playerinfo', 'player_consumed', 'newgame', 'captured_dialogue', 'updateprofile'];

    // Runtime keys: the active request's switch decision, and the noted reply.
    private const ACTIVE = 'SYNTH_PRIVATE_THOUGHTS_ACTIVE';
    private const NOTED = 'SYNTH_PRIVATE_THOUGHTS_REPLY';
    private const RENDERED = 'SYNTH_PRIVATE_THOUGHTS_HISTORY_IDS';

    private const LOG = 'PrivateThoughts';

    /**
     * Whether the setting is on for an NPC: its own override, then its profile's, then the global value, else off.
     *
     * @param array<string, mixed>|string|null $npcExtendedData core_npc.extended_data (array or JSON text)
     * @param array<string, mixed>|string|null $profileMetadata core_profiles.metadata (array or JSON text)
     */
    public static function enabledFor(array|string|null $npcExtendedData, array|string|null $profileMetadata, ?ConfigManager $config = null): bool
    {
        try {
            $explained = ($config ?? ConfigManager::shared())->explain(self::SETTING_KEY, self::settings($profileMetadata), self::settings($npcExtendedData));
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, self::LOG, 'Private thought setting not read (' . $exception::class . '); the feature stays off.');

            return false;
        }

        return self::truthy($explained['value'] ?? null);
    }

    /**
     * Decides whether this reply asks for FIELD, and returns the decision. On only for a native (protocol v2) dialogue request
     * of a stored NPC (not the narrator) whose connector driver is in DRIVERS and whose setting is on.
     *
     * The decision is kept for the request, the speaking NPC and the connector driver it was made for: the reply format is
     * also built before the NPC and connector are known, and again when a fallback connector takes over, so a change of
     * either decides again.
     */
    public static function requestField(): bool
    {
        $key = self::decisionKey();
        $kept = \Synth\Bootstrap::config(self::ACTIVE);
        if (is_array($kept) && ($kept['key'] ?? null) === $key) {
            return (bool) ($kept['on'] ?? false);
        }
        $active = self::owner() !== null;
        \Synth\Bootstrap::set(self::ACTIVE, ['key' => $key, 'on' => $active]);

        return $active;
    }

    /** Whether the latest reply format asked for FIELD (decided by requestField(); false before it ran). */
    public static function active(): bool
    {
        $kept = \Synth\Bootstrap::config(self::ACTIVE);

        return is_array($kept) && ($kept['on'] ?? false) === true;
    }

    /**
     * Adds FIELD, last, to the reply instructions and, when one is built, to the strict JSON schema (required, empty allowed).
     * Existing keys are never changed.
     */
    public static function addToReplyFormat(): void
    {
        if (!self::requestField()) {
            return;
        }
        $template = \Synth\Bootstrap::config('responseTemplate');
        if (is_array($template) && !array_key_exists(self::FIELD, $template)) {
            \Synth\Bootstrap::setAt('responseTemplate', self::FIELD, self::INSTRUCTIONS);
        }
        $properties = \Synth\Bootstrap::config('structuredOutputTemplate')['json_schema']['schema']['properties'] ?? null;
        if (is_array($properties) && !array_key_exists(self::FIELD, $properties)) {
            \Synth\Bootstrap::setPath('structuredOutputTemplate', ['json_schema', 'schema', 'properties', self::FIELD],
                ['type' => 'string', 'description' => self::INSTRUCTIONS, 'maxLength' => self::MAX_LENGTH]);
            \Synth\Bootstrap::appendPath('structuredOutputTemplate', ['json_schema', 'schema', 'required'], self::FIELD);
        }
    }

    /**
     * Notes the raw reply of the request's dialogue call and the provider's finish reason (null when it reported none). Called
     * by the logged provider wrapper; a later call (a fallback connector) replaces an earlier one.
     */
    public static function noteReply(?string $raw, ?string $finishReason): void
    {
        if (!self::active()) {
            return;
        }
        \Synth\Bootstrap::set(self::NOTED, ['raw' => $raw, 'finish_reason' => $finishReason]);
    }

    /** Forgets a noted reply (a new attempt starts). */
    public static function forgetReply(): void
    {
        \Synth\Bootstrap::forget(self::NOTED);
    }

    /**
     * Returns the clean thought of a complete reply, or null when there is none to keep.
     *
     * $raw must be one JSON object (after the usual lenient parse) with a string message, and the provider must have stopped
     * with "stop", so a reply cut off by length, a filter or an unknown reason keeps nothing. When the reply names a character
     * it must be the owner.
     */
    public static function extract(?string $raw, ?string $finishReason, string $ownerName): ?string
    {
        if ($finishReason !== 'stop' || !is_string($raw) || trim($raw) === '') {
            return null;
        }
        $reply = self::decode($raw);
        if (!is_array($reply) || array_is_list($reply) || !is_string($reply['message'] ?? null)) {
            return null;
        }
        $character = $reply['character'] ?? null;
        if (is_string($character) && trim($character) !== '' && !self::sameName($character, $ownerName)) {
            return null;
        }

        return self::clean($reply[self::FIELD] ?? null);
    }

    /**
     * After the turn's lines were emitted: extracts the noted reply's thought and attaches it to the owner's first line of the
     * request. Returns where it went ('waiting', 'attached') or why not ('off', 'none', 'no_line', 'unheard', 'failed').
     */
    public static function attachNoted(): string
    {
        if (!self::active()) {
            return 'off';
        }
        $noted = \Synth\Bootstrap::config(self::NOTED);
        \Synth\Bootstrap::forget(self::NOTED);
        $owner = self::owner();
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? null;
        if ($owner === null || !is_array($noted) || !is_array($event)) {
            return 'none';
        }
        $thought = self::extract($noted['raw'] ?? null, $noted['finish_reason'] ?? null, $owner['name']);
        if ($thought === null) {
            return 'none';
        }

        return self::attach(strval($event['session_id'] ?? ''), strval($event['request_id'] ?? ''), $owner['id'], $owner['name'], $thought);
    }

    /**
     * Attaches a thought to the owner's first line of one request; returns 'waiting', 'attached', 'no_line', 'unheard' or
     * 'failed'. A database failure is logged without the thought and never fails the dialogue.
     */
    public static function attach(string $sessionId, string $requestId, int $ownerNpcId, string $ownerName, string $thought, ?PrivateThoughtDao $dao = null): string
    {
        $thought = self::clean($thought);
        $ownerName = trim($ownerName);
        if ($thought === null || $sessionId === '' || $requestId === '' || $ownerNpcId < 1 || $ownerName === '') {
            return 'no_line';
        }
        try {
            $dao ??= PrivateThoughtDao::current();
            $line = $dao->firstRoutedLine($sessionId, $requestId, $ownerNpcId);
            if ($line !== null && $line['state'] === 'generated'
                && $dao->waitOnLine($sessionId, $requestId, $line['line_id'], $ownerNpcId, $ownerName, $thought)) {
                return 'waiting';
            }
            if ($line !== null && $line['state'] !== null) {
                // An enrolled line: only its heard receipt row may carry the thought (a receipt may have arrived first).
                $row = $dao->heardRow($sessionId, $requestId, $line['utterance_id'], $ownerName);
            } else {
                // A line without receipts (or without a route): its emission-time row.
                $row = $dao->heardRow($sessionId, $requestId, $line['utterance_id'] ?? null, $ownerName);
            }
            if ($row === null) {
                return $line === null ? 'no_line' : 'unheard';
            }

            return $dao->attachToRow($row, $sessionId, $requestId, $ownerNpcId, $ownerName, $thought) ? 'attached' : 'unheard';
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, self::LOG, 'Thought not stored (' . $exception::class . '); the dialogue is kept.');

            return 'failed';
        }
    }

    /**
     * Records the history ids the owner's prompt history fetched (buildHistoricContext); promptBlock() reads only those.
     *
     * @param array<int, mixed> $historyEventIds
     */
    public static function noteRenderedHistory(array $historyEventIds): void
    {
        $ids = [];
        foreach ($historyEventIds as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }
        \Synth\Bootstrap::set(self::RENDERED, $ids);
    }

    /**
     * The owner's [YOUR PRIVATE THOUGHTS] block for this request's prompt, or '' when off or when it has none on lines its
     * history shows. Oldest first, at most MAX_PROMPT_THOUGHTS.
     */
    public static function promptBlock(?PrivateThoughtDao $dao = null): string
    {
        $owner = self::requestField() ? self::owner() : null;
        $rendered = \Synth\Bootstrap::config(self::RENDERED);
        if ($owner === null || !is_array($rendered) || $rendered === [] || $owner['playthrough_id'] === '') {
            return '';
        }

        return self::formatBlock(self::forOwner($owner['playthrough_id'], $owner['id'], $rendered, $dao));
    }

    /**
     * The owner's thoughts on these history rows, newest row first, by history event id. A failed read returns none.
     *
     * @param array<int, mixed> $historyEventIds
     * @return array<int, string>
     */
    public static function forOwner(string $playthroughId, int $ownerNpcId, array $historyEventIds, ?PrivateThoughtDao $dao = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($historyEventIds, 'is_numeric')), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || $ownerNpcId < 1 || trim($playthroughId) === '') {
            return [];
        }
        rsort($ids);
        try {
            return ($dao ?? PrivateThoughtDao::current())->findForOwner($playthroughId, $ownerNpcId, array_slice($ids, 0, self::MAX_READ_IDS), self::MAX_PROMPT_THOUGHTS);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, self::LOG, 'Thoughts not read for the prompt (' . $exception::class . ').');

            return [];
        }
    }

    /**
     * The block text for some thoughts keyed by history id (any order); '' for none.
     *
     * @param array<int, string> $thoughts
     */
    public static function formatBlock(array $thoughts): string
    {
        if ($thoughts === []) {
            return '';
        }
        ksort($thoughts);
        $lines = [self::BLOCK_START, 'Your own earlier unspoken thoughts. Nobody else knows them; never say them aloud or quote them.'];
        foreach ($thoughts as $thought) {
            $lines[] = '- ' . str_replace(["\r", "\n"], ' ', $thought);
        }
        $lines[] = self::BLOCK_END;

        return implode("\n", $lines);
    }

    /**
     * The owner's name and the thought kept with one delivered Event Log line of a playthrough, for the local viewer, or null.
     * It does not depend on the owner's current setting: turning the feature off stops new thoughts and prompt reads, not this.
     *
     * @return array{owner: string, text: string}|null
     */
    public static function forViewer(string $playthroughId, int $eventlogRowid, ?PrivateThoughtDao $dao = null): ?array
    {
        if ($eventlogRowid < 1 || trim($playthroughId) === '') {
            return null;
        }

        return ($dao ?? PrivateThoughtDao::current())->findForViewer($playthroughId, $eventlogRowid);
    }

    /** Returns a trimmed thought of valid UTF-8 without NUL and of 1 to MAX_LENGTH characters, or null. */
    public static function clean(mixed $value): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            return null;
        }
        $thought = trim($value);

        return $thought === '' || mb_strlen($thought, 'UTF-8') > self::MAX_LENGTH ? null : $thought;
    }

    /**
     * The speaking NPC of this request when the field may be asked for: its core_npc id, name and playthrough. Null for a
     * non-native or non-dialogue request, the narrator, an unsupported driver, an NPC without a stored row, or the setting off.
     *
     * @return array{id: int, name: string, playthrough_id: string}|null
     */
    private static function owner(): ?array
    {
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? null;
        $request = strtolower(trim(strval(\Synth\Bootstrap::gameRequest()[0] ?? '')));
        $driver = strval(\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA')['driver'] ?? '');
        $npc = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA');
        if (!is_array($event) || ($event['protocol_version'] ?? 1) !== 2 || !is_string($event['session_id'] ?? null)
            || !is_string($event['request_id'] ?? null) || $request === '' || in_array($request, self::NON_DIALOGUE_REQUESTS, true)
            || !in_array($driver, self::DRIVERS, true) || !is_array($npc) || !is_numeric($npc['id'] ?? null)
            || (function_exists('synth_protocol_response_is_narrator') && synth_protocol_response_is_narrator())) {
            return null;
        }
        $name = trim(strval($npc['npc_name'] ?? ''));
        $speaker = trim(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || !self::sameName($name, $speaker)) {
            return null;
        }
        $profile = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_PROFILE_DATA');
        if (!self::enabledFor($npc['extended_data'] ?? null, is_array($profile) ? ($profile['metadata'] ?? null) : null)) {
            return null;
        }

        return ['id' => (int) $npc['id'], 'name' => $name, 'playthrough_id' => self::playthrough($event)];
    }

    /** What a requestField() decision depends on: the request, the speaking NPC and the connector driver. */
    private static function decisionKey(): string
    {
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? null;
        $npc = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA');

        return (string) json_encode([
            is_array($event) ? strval($event['request_id'] ?? '') : '',
            is_array($npc) ? strval($npc['id'] ?? '') : '',
            strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''),
            strval(\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA')['driver'] ?? ''),
            strtolower(trim(strval(\Synth\Bootstrap::gameRequest()[0] ?? ''))),
        ]);
    }

    /** The playthrough of the request's runtime context, or '' when it cannot be read. */
    private static function playthrough(array $event): string
    {
        try {
            return PrivateThoughtDao::current()->playthroughOf(strval($event['session_id']), intval($event['generation'] ?? 0),
                intval($event['context_sequence'] ?? 0)) ?? '';
        } catch (Throwable) {
            return '';
        }
    }

    /** @return array<string, mixed>|null */
    private static function settings(array|string|null $value): ?array
    {
        if (is_string($value) && $value !== '') {
            try {
                $value = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return null;
            }
        }
        if (!is_array($value) || !array_key_exists(self::SETTING_KEY, $value) || $value[self::SETTING_KEY] === '') {
            return null;
        }

        return [self::SETTING_KEY => $value[self::SETTING_KEY]];
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true));
    }

    /** One JSON reply object: strict first, then the lenient dialogue parser on a fresh buffer. @return mixed */
    private static function decode(string $raw): mixed
    {
        try {
            return json_decode(trim($raw), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
        }
        if (!function_exists('__jpd_decode_lazy')) {
            return null;
        }
        \Synth\Bootstrap::forget('_JSON_BUFFER');
        $decoded = __jpd_decode_lazy($raw);
        \Synth\Bootstrap::forget('_JSON_BUFFER');
        if (is_array($decoded) && isset($decoded[0]) && is_array($decoded[0])) {
            $decoded = $decoded[0];
        }

        return $decoded;
    }

    /** Whether two character names are the same, ignoring case and surrounding spaces. */
    private static function sameName(string $name, string $ownerName): bool
    {
        $owner = trim($ownerName);

        return $owner !== '' && mb_strtolower(trim($name), 'UTF-8') === mb_strtolower($owner, 'UTF-8');
    }
}
