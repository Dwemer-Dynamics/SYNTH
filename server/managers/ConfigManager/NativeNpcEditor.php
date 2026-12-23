<?php

// Edit one placed NPC's Roleplay and Details text from the flat Settings view through the web NPC editor's save path.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Bootstrap;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\RuntimeContext;
use Synth\Managers\ExtensionManager\CommittedEvents;

final class NativeNpcEditor {
    public const TYPES = ['settings.npc.v1', 'settings.npc.save.v1'];
    private const OWNER = ['type', 'session_id', 'playthrough_id', 'generation', 'context_request_id', 'context_sequence',
        'opening', 'request_id'];
    // The columns the in-game Roleplay and Details tabs edit. Everything else stays on the web NPC editor.
    public const COLUMNS = ['core', 'npc_static_bio', 'appearance', 'personality', 'occupation', 'speechstyle', 'voiceid',
        'tags', 'worldknowledge_tags', 'emote_moods'];
    // Longer texts stay on the web. One line for the voice type.
    public const TEXT_LIMIT = 8000;
    public const VOICE_LIMIT = 256;
    public const BODY_LIMIT = 32768;

    /** Accept only the fields of the named operation. The host builds every body from its retained NPC selection. */
    public static function parse(string $body): array {
        if (strlen($body) > self::BODY_LIMIT || !str_starts_with(ltrim($body), '{')) {
            throw new \InvalidArgumentException();
        }
        $input = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
        $tab = is_array($input) && in_array($input['type'] ?? null, NativeNpcTabs::TYPES, true);
        if (!is_array($input) || (!$tab && !in_array($input['type'] ?? null, self::TYPES, true))) {
            throw new \InvalidArgumentException();
        }
        $owner = array_intersect_key($input, array_flip(self::OWNER));
        if (count($owner) !== count(self::OWNER)) {
            throw new \InvalidArgumentException();
        }
        NativeProfiles::parse(json_encode(['type' => 'settings.profiles.v1'] + $owner, JSON_THROW_ON_ERROR));
        $save = $input['type'] === 'settings.npc.save.v1';
        $allowed = $tab ? ['actor', 'plugin', ...NativeNpcTabs::fields($input['type'])]
            : ($save ? ['actor', 'plugin', 'npc', 'expected', 'columns'] : ['actor', 'plugin']);
        $extra = array_diff_key($input, $owner);
        if (array_keys($extra) !== array_intersect(array_keys($extra), $allowed) || count($extra) !== count($allowed)) {
            throw new \InvalidArgumentException();
        }
        // The same placement selectors the web handoff accepts. Runtime actors have no placement here.
        $actor = $input['actor'];
        $plugin = $input['plugin'];
        if (!is_string($actor) || !preg_match('/^(?:0x[0-9A-F]{8}|local-[0-9a-f]{6})$/D', $actor)
            || str_starts_with($actor, '0xFF') || in_array($actor, ['0x00000000', '0x00000014', 'local-000000'], true)
            || !is_string($plugin) || strlen($plugin) > 255 || !preg_match('~^[^/\\\\\x00-\x1f\x7f]+\.(esm|esp|esl)$~iuD', $plugin)) {
            throw new \InvalidArgumentException();
        }
        if ($tab) {
            return NativeNpcTabs::parse($input);
        }
        if (!$save) {
            return $input;
        }
        if (!is_int($input['npc']) || $input['npc'] < 1 || $input['npc'] > 2147483647
            || !is_string($input['expected']) || !preg_match('/^[a-f0-9]{64}$/D', $input['expected'])) {
            throw new \InvalidArgumentException();
        }
        $columns = $input['columns'];
        if (!is_array($columns) || $columns === [] || array_is_list($columns)
            || array_diff(array_keys($columns), self::COLUMNS) !== []) {
            throw new \InvalidArgumentException();
        }
        foreach ($columns as $column => $value) {
            if (!is_string($value) || strlen($value) > self::TEXT_LIMIT || str_contains($value, "\0")
                || ($column === 'voiceid' && (mb_strlen($value, 'UTF-8') > self::VOICE_LIMIT
                    || preg_match('/[\x00-\x1f\x7f]/u', $value) !== 0))) {
                throw new \InvalidArgumentException();
            }
        }
        return $input;
    }

    /** Bind the read or save to the acknowledged flat context. A refused save still answers with a fresh snapshot. */
    public static function exchange(array $input): array {
        if (!RuntimeContext::canReadGlobals($input)) {
            throw new \DomainException();
        }
        $editor = EntityEditor::createDefault();
        $id = Npc::editorIdForActor(Bootstrap::db(), $input['playthrough_id'], $input['actor'], $input['plugin'], '');
        if ($id === null || $id < 1) {
            throw new \DomainException();
        }
        if (in_array($input['type'], NativeNpcTabs::TYPES, true)) {
            $reply = array_intersect_key($input, array_flip(self::OWNER)) + NativeNpcTabs::exchange($input, $editor, $id);
            if (!RuntimeContext::canReadGlobals($input)
                || strlen(json_encode($reply, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > 524286) {
                throw new \DomainException();
            }
            return $reply;
        }
        $outcome = 'read';
        $message = '';
        $shown = $id;
        if ($input['type'] === 'settings.npc.save.v1') {
            try {
                if ($id !== $input['npc']) {
                    // Answer about the NPC the player was editing, not the one now at this placement.
                    $shown = $input['npc'];
                    throw EditError::conflict('This placement now belongs to another NPC. Reload before saving.', 'stale_revision');
                }
                // The web NPC editor's PATCH: recorded profile history and the entity update in one transaction.
                // Inside it the row is locked, so the revision check cannot race another save. The Globals session
                // guard runs in the same transaction, so a superseded load can never commit a write.
                CommittedEvents::editNpc($id, static function () use ($editor, $id, $input): array {
                    if (!RuntimeContext::guardOpenTransaction($input)) {
                        throw new \DomainException();
                    }
                    if (($editor->read('npc', [(string) $id])['revision'] ?? '') !== $input['expected']) {
                        throw EditError::conflict('The NPC changed. Reload before saving.', 'stale_revision');
                    }
                    return $editor->update('npc', [(string) $id], $input['columns']);
                });
                $outcome = 'saved';
            } catch (EditError $error) {
                $outcome = in_array($error->errorCode(), ['stale_revision', 'record_not_found'], true) ? 'conflict' : 'refused';
                $message = mb_substr($error->getMessage(), 0, 200, 'UTF-8');
            } catch (\InvalidArgumentException $error) {
                $outcome = 'refused';
                $message = mb_substr($error->getMessage(), 0, 200, 'UTF-8');
            }
            if ($message === '' && $outcome !== 'saved') {
                $message = 'The server refused this change.';
            }
        }
        try {
            $values = ['npc' => self::snapshot($editor, $shown)];
        } catch (EditError) {
            // The NPC is gone. The view rereads and finds the placement unavailable.
            throw new \DomainException();
        }
        if (!RuntimeContext::canReadGlobals($input)) {
            throw new \DomainException();
        }
        $reply = array_intersect_key($input, array_flip(self::OWNER)) + ['ok' => true, 'outcome' => $outcome]
            + ($message === '' ? [] : ['message' => $message]) + ['values' => $values];
        if (strlen(json_encode($reply, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > 524286) {
            throw new \DomainException();
        }
        return $reply;
    }

    /** The NPC's header, read-only Details and editable texts. A text too long to edit here is null. */
    private static function snapshot(EntityEditor $editor, int $id): array {
        $row = $editor->read('npc', [(string) $id]);
        $shown = static fn (string $column, int $limit): string => mb_substr((string) ($row[$column] ?? ''), 0, $limit, 'UTF-8');
        $profile = null;
        if (is_numeric($row['profile_id'] ?? null) && (int) $row['profile_id'] > 0) {
            try {
                $profile = mb_substr((string) ($editor->read('profile', [(string) (int) $row['profile_id']])['label'] ?? ''), 0, 128, 'UTF-8');
            } catch (EditError) {
                $profile = null;
            }
        }
        $texts = [];
        foreach (self::COLUMNS as $column) {
            $text = (string) ($row[$column] ?? '');
            $fits = strlen($text) <= self::TEXT_LIMIT && !str_contains($text, "\0")
                && ($column !== 'voiceid' || (mb_strlen($text, 'UTF-8') <= self::VOICE_LIMIT && preg_match('/[\x00-\x1f\x7f]/u', $text) === 0));
            $texts[$column] = $fits ? $text : null;
        }
        $goals = (string) ($row['goals'] ?? '');
        return [
            'id' => $id, 'revision' => (string) $row['revision'], 'name' => $shown('npc_name', 128),
            'gender' => $shown('gender', 64), 'race' => $shown('race', 128), 'base' => $shown('base', 64),
            'refid' => $shown('refid', 16), 'profile' => $profile === '' ? null : $profile,
            'goals' => strlen($goals) <= self::TEXT_LIMIT ? $goals : null, 'texts' => $texts,
        ];
    }
}
