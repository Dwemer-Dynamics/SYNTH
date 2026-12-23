<?php

// The chat Scene drawer's narrator editor (CHIM 4 chat screens 27-28): read and save private narrators from the flat menu
// through the Narration page's own library (PrivateNarratorLibrary::read and ::save), its revision check and its refusals.
// Selecting, retiring and talking stay on the private narrator protocol (narrator_command and narrator_turn).
declare(strict_types=1);

namespace Synth\Managers\Narrator;

use Synth\Core\Entities\System\RuntimeContext;

final class NativeNarratorEditor
{
    public const TYPES = ['narrator.library.v1', 'narrator.library.save.v1'];
    private const OWNER = ['type', 'session_id', 'playthrough_id', 'generation', 'context_request_id', 'context_sequence',
        'opening', 'request_id'];
    private const SAVE = ['definition_id', 'expected_revision', 'name', 'personality', 'background', 'style', 'voice', 'profile_id'];
    // The list carries names only and the full text of one narrator, so a library of long narrators still fits.
    public const MAX_BYTES = 262144;

    /** Accept only the fields of the named operation, bound to one flat menu opening. */
    public static function parse(string $body): array
    {
        if (strlen($body) > 49152 || !str_starts_with(ltrim($body), '{')) {
            throw new \InvalidArgumentException();
        }
        $input = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
        // A flat request has exactly one member per decoded key.
        if (!is_array($input) || preg_match_all('/"(?:[^"\\\\]|\\\\.)*+"\s*:/', $body) !== count($input)
            || !in_array($input['type'] ?? null, self::TYPES, true)) {
            throw new \InvalidArgumentException();
        }
        $keys = array_keys($input);
        $expected = $input['type'] === 'narrator.library.v1' ? [...self::OWNER, 'definition_id'] : [...self::OWNER, ...self::SAVE];
        sort($keys);
        sort($expected);
        if ($keys !== $expected) {
            throw new \InvalidArgumentException();
        }
        foreach (['session_id', 'playthrough_id', 'context_request_id'] as $key) {
            if (!is_string($input[$key]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input[$key])) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['generation', 'context_sequence', 'request_id', 'opening'] as $key) {
            if (!is_int($input[$key]) || $input[$key] < 1 || $input[$key] > 9007199254740991) {
                throw new \InvalidArgumentException();
            }
        }
        // A read names the narrator whose text it shows, or null; a save names the one it edits, or null for a new one.
        if ($input['definition_id'] !== null && !PrivateNarratorProtocol::validDefinitionId($input['definition_id'])) {
            throw new \InvalidArgumentException();
        }
        if ($input['type'] === 'narrator.library.save.v1') {
            $revision = $input['expected_revision'];
            if ($input['definition_id'] === null ? $revision !== null : !PrivateNarratorProtocol::validRecordId($revision)) {
                throw new \InvalidArgumentException();
            }
            foreach (array_keys(PrivateNarratorLibrary::FIELDS) as $field) {
                if (!is_string($input[$field])) {
                    throw new \InvalidArgumentException();
                }
            }
            if ($input['profile_id'] !== null && (!is_int($input['profile_id']) || $input['profile_id'] < 1
                || $input['profile_id'] > 2147483647)) {
                throw new \InvalidArgumentException();
            }
        }
        return $input;
    }

    /**
     * Read, or save then read. A refused or stale save still answers with the current library. The load is checked before
     * a save; the library's own transaction cannot nest in the session guard, so a save that committed always answers.
     */
    public static function exchange(array $input): array
    {
        if (!RuntimeContext::canReadGlobals($input)) {
            throw new \DomainException();
        }
        $outcome = 'read';
        $message = '';
        $saved = null;
        if ($input['type'] === 'narrator.library.save.v1') {
            try {
                // The scope keeps this editor to narrators: a talking object's id is refused, never rewritten.
                [$saved] = PrivateNarratorLibrary::save($input['definition_id'], ['expected_revision' => $input['expected_revision'],
                    'profile_id' => $input['profile_id'], 'scope' => 'narrator'] + array_intersect_key($input, PrivateNarratorLibrary::FIELDS));
                $outcome = $input['definition_id'] === null ? 'created' : 'saved';
            } catch (\InvalidArgumentException $error) {
                $outcome = 'refused';
                $message = $error->getMessage();
            } catch (\DomainException $error) {
                // The library's stale or retired refusal names a changed narrator; every other refusal is final.
                $outcome = str_starts_with($error->getMessage(), 'This narrator changed') ? 'conflict' : 'refused';
                $message = $error->getMessage();
            }
        }
        $library = PrivateNarratorLibrary::read();
        if (!$library['ready']) {
            throw new \DomainException();
        }
        $want = $saved ?? $input['definition_id'];
        $narrators = [];
        $shown = null;
        foreach ($library['narrators'] as $row) {
            if ($row['scope'] !== 'narrator') {
                continue;
            }
            $narrators[] = ['definition_id' => $row['definition_id'], 'revision_id' => $row['revision_id'], 'name' => $row['name']];
            if ($row['definition_id'] === $want) {
                $shown = ['definition_id' => $row['definition_id'], 'revision_id' => $row['revision_id']]
                    + array_intersect_key($row, PrivateNarratorLibrary::FIELDS) + ['profile_id' => $row['profile_id']];
            }
        }
        $profiles = array_map(static fn (array $row): array => ['id' => $row['id'],
            'label' => mb_substr($row['label'], 0, 128, 'UTF-8')], array_slice($library['profiles'], 0, 256));
        $reply = array_intersect_key($input, array_flip(self::OWNER)) + ['ok' => true, 'outcome' => $outcome]
            + ($message === '' ? [] : ['message' => mb_substr($message, 0, 200, 'UTF-8')])
            + ($saved === null ? [] : ['definition_id' => $saved])
            + ['narrators' => $narrators, 'shown' => $shown, 'profiles' => $profiles, 'max' => $library['max']];
        if (($saved === null && !RuntimeContext::canReadGlobals($input))
            || strlen(json_encode($reply, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > self::MAX_BYTES - 2) {
            throw new \DomainException();
        }
        return $reply;
    }
}
