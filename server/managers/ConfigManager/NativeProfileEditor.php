<?php

// Edit profiles from the flat Settings view through the web profile editor's entity, revision and refusals.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Entities\System\RuntimeContext;

final class NativeProfileEditor {
    public const TYPES = ['settings.profile.v1', 'settings.profile.save.v1', 'settings.profile.create.v1',
        'settings.profile.delete.v1'];
    private const OWNER = ['type', 'session_id', 'playthrough_id', 'generation', 'context_request_id', 'context_sequence',
        'opening', 'request_id'];
    // Keys the web Profiles page gives their own controls (profiles.js RESERVED). Never offered as overrides here.
    private const RESERVED = ['RPG_COMMENTS_COMPANION_CHANCE', 'RPG_COMMENTS_QUEST_CHANCE', 'DYNAMIC_PROFILE_ENABLED',
        'MIDDLE_TERM_MEMORY_ENABLED', 'AUTO_DIARY_ENABLED', 'AUTO_DIARY_WAIT_ENABLED', 'AUTO_DIARY_NEARBY_ENABLED', 'LATEST_DIARY_CONTEXT_ENABLED',
        'LLM_RANDOMIZER_ENABLED', 'LLM_FALLBACK_ENABLED', 'LLM_FALLBACK_2_ID', 'LLM_FALLBACK_3_ID', 'RPG_COMMENTS',
        'RPG_COMMENTS_CHANCE', 'DYNAMIC_PROFILE_FIELDS', 'TTSFUNCTION', 'ENFORCE_ACTIONS_PROMPT', 'RECHAT_H', 'RECHAT_P',
        'RECHAT_ALLOW_ACTIONS', 'SALUTATION_AFTER_A_WHILE'];
    // Longer names and prompts stay readable in game but are edited on the web.
    public const LABEL_LIMIT = 128;
    public const PROMPT_LIMIT = 2000;
    private const KEY = '/^[A-Za-z0-9_@.-]{1,96}$/D';

    /** Accept only the fields of the named operation. The host builds every body; the owner reuses the Profiles parser. */
    public static function parse(string $body): array {
        if (strlen($body) > 8192 || !str_starts_with(ltrim($body), '{')) {
            throw new \InvalidArgumentException();
        }
        $input = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
        if (!is_array($input) || !in_array($input['type'] ?? null, self::TYPES, true)) {
            throw new \InvalidArgumentException();
        }
        $owner = array_intersect_key($input, array_flip(self::OWNER));
        if (count($owner) !== count(self::OWNER)) {
            throw new \InvalidArgumentException();
        }
        NativeProfiles::parse(json_encode(['type' => 'settings.profiles.v1'] + $owner, JSON_THROW_ON_ERROR));
        $extra = array_diff_key($input, $owner);
        $allowed = match ($input['type']) {
            'settings.profile.v1' => ['profile'],
            'settings.profile.create.v1' => ['label'],
            'settings.profile.delete.v1' => ['profile', 'expected'],
            default => ['profile', 'expected', 'label', 'slot', 'prompt', 'set', 'clear'],
        };
        if (array_diff(array_keys($extra), $allowed) !== []) {
            throw new \InvalidArgumentException();
        }
        $type = $input['type'];
        if ($type !== 'settings.profile.create.v1') {
            $profile = $input['profile'] ?? null;
            if (!is_int($profile) || $profile < ($type === 'settings.profile.v1' ? 0 : 1) || $profile > 2147483647) {
                throw new \InvalidArgumentException();
            }
        }
        if (in_array($type, ['settings.profile.save.v1', 'settings.profile.delete.v1'], true)
            && (!is_string($input['expected'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $input['expected']))) {
            throw new \InvalidArgumentException();
        }
        if ($type === 'settings.profile.create.v1' && !array_key_exists('label', $input)) {
            throw new \InvalidArgumentException();
        }
        if (array_key_exists('label', $input) && (!is_string($input['label']) || trim($input['label']) === ''
            || mb_strlen($input['label'], 'UTF-8') > self::LABEL_LIMIT || preg_match('/[\x00-\x1f\x7f]/u', $input['label']) !== 0)) {
            throw new \InvalidArgumentException();
        }
        if ($type !== 'settings.profile.save.v1') {
            return $input;
        }
        if (array_key_exists('slot', $input) && (!is_int($input['slot']) || $input['slot'] < 0 || $input['slot'] > 4)) {
            throw new \InvalidArgumentException();
        }
        if (array_key_exists('prompt', $input) && (!is_string($input['prompt'])
            || mb_strlen($input['prompt'], 'UTF-8') > self::PROMPT_LIMIT || str_contains($input['prompt'], "\0"))) {
            throw new \InvalidArgumentException();
        }
        $set = $input['set'] ?? [];
        $clear = $input['clear'] ?? [];
        if (!is_array($set) || !is_array($clear) || ($set !== [] && array_is_list($set)) || !array_is_list($clear)
            || count($set) + count($clear) > 200 || array_intersect(array_keys($set), $clear) !== []) {
            throw new \InvalidArgumentException();
        }
        foreach ($set as $key => $value) {
            if (!preg_match(self::KEY, (string) $key) || !(is_bool($value) || is_int($value) || is_float($value)
                || (is_string($value) && strlen($value) <= 512))) {
                throw new \InvalidArgumentException();
            }
        }
        foreach ($clear as $key) {
            if (!is_string($key) || !preg_match(self::KEY, $key)) {
                throw new \InvalidArgumentException();
            }
        }
        if ($set === [] && $clear === [] && array_diff_key($extra, array_flip(['profile', 'expected', 'set', 'clear'])) === []) {
            throw new \InvalidArgumentException();
        }
        return $input;
    }

    /** Bind every operation to the acknowledged flat context. A refused write still answers with a fresh snapshot. */
    public static function exchange(array $input): array {
        if (!RuntimeContext::canReadGlobals($input)) {
            throw new \DomainException();
        }
        $editor = EntityEditor::createDefault();
        $select = (int) ($input['profile'] ?? 0);
        $outcome = 'read';
        $message = '';
        if ($input['type'] !== 'settings.profile.v1') {
            // Hold the session guard, as Globals saves do, so a superseded load can never commit a write.
            RuntimeContext::withGlobalsLock($input['session_id'], ConfigManager::EDITABLE_SCOPE, [],
                static function () use ($input, $editor, &$select, &$outcome, &$message): array {
                    if (!RuntimeContext::canReadGlobals($input, true)) {
                        throw new \DomainException();
                    }
                    try {
                        switch ($input['type']) {
                            case 'settings.profile.save.v1':
                                self::save($editor, $input);
                                $outcome = 'saved';
                                break;
                            case 'settings.profile.create.v1':
                                $select = (int) $editor->create('profile', ['label' => trim($input['label'])])['id'];
                                $outcome = 'created';
                                break;
                            default:
                                $editor->delete('profile', [(string) $select], $input['expected']);
                                $select = 0;
                                $outcome = 'deleted';
                        }
                    } catch (EditError $error) {
                        $outcome = in_array($error->errorCode(), ['stale_revision', 'record_not_found'], true) ? 'conflict' : 'refused';
                        $message = mb_substr($error->getMessage(), 0, 200, 'UTF-8');
                    } catch (\InvalidArgumentException $error) {
                        $outcome = 'refused';
                        $message = mb_substr($error->getMessage(), 0, 200, 'UTF-8');
                    }
                    return [];
                });
        }
        $values = self::snapshot($editor, $select);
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

    /** Write the changed columns and overrides as one profile PATCH of the web editor, against the read revision. */
    private static function save(EntityEditor $editor, array $input): void {
        $id = (string) $input['profile'];
        $profile = $editor->read('profile', [$id]);
        if (($profile['revision'] ?? '') !== $input['expected']) {
            throw EditError::conflict('The profile changed. Reload before saving.', 'stale_revision');
        }
        $values = [];
        if (array_key_exists('label', $input)) {
            $values['label'] = trim($input['label']);
        }
        if (array_key_exists('prompt', $input)) {
            $values['prompt'] = trim($input['prompt']) === '' ? null : $input['prompt'];
        }
        if (array_key_exists('slot', $input)) {
            // Match the web editor: a slot is never taken from another profile.
            if ($input['slot'] > 0) {
                foreach ($editor->list('profile', ['limit' => '10', 'filter' => ['slot' => (string) $input['slot']]])['items'] as $item) {
                    if ((string) $item['id'] !== $id) {
                        throw new \InvalidArgumentException('Slot ' . $input['slot'] . ' is already assigned to another profile.');
                    }
                }
            }
            $values['slot'] = $input['slot'] ?: null;
        }
        $settings = self::catalog();
        if (($input['set'] ?? []) !== [] || ($input['clear'] ?? []) !== []) {
            $metadata = is_array($profile['metadata'] ?? null) ? $profile['metadata']
                : (is_object($profile['metadata'] ?? null) ? (array) $profile['metadata'] : []);
            $config = ConfigManager::shared();
            foreach ($input['set'] ?? [] as $key => $value) {
                if (!isset($settings[$key])) {
                    throw new \InvalidArgumentException('This setting cannot be changed in game.');
                }
                $metadata[$key] = $config->normaliseOverride($key, $value);
            }
            foreach ($input['clear'] ?? [] as $key) {
                if (!isset($settings[$key])) {
                    throw new \InvalidArgumentException('This setting cannot be changed in game.');
                }
                unset($metadata[$key]);
            }
            $values['metadata'] = (object) $metadata;
        }
        $editor->update('profile', [$id], $values, $input['expected']);
    }

    /** The declared scalar settings a profile may override here, by key, with their display labels. */
    private static function catalog(): array {
        $settings = [];
        foreach (ConfigManager::shared()->definitions() as $key => $definition) {
            $type = $definition['type'];
            $options = $definition['options'];
            if ($definition['global_only'] || !empty($definition['npc_only']) || $definition['readonly'] || in_array($key, self::RESERVED, true)
                || !preg_match(self::KEY, (string) $key) || !in_array($type, ['boolean', 'integer', 'number', 'select'], true)
                || ($type === 'select' && (!is_array($options) || $options === [] || count($options) > 64))) {
                continue;
            }
            $settings[$key] = $definition + ['label' => mb_substr(synthPrettySettingLabel((string) $key), 0, 128, 'UTF-8')];
        }
        return $settings;
    }

    /** The profile list and the chosen profile (else the NPC default, else the first) with its override rows. */
    private static function snapshot(EntityEditor $editor, int $select): array {
        $rows = $editor->list('profile', ['limit' => '257', 'order' => 'id'])['items'];
        if ($rows === [] || count($rows) > 256) {
            throw new \DomainException();
        }
        $profiles = [];
        $chosen = $fallback = null;
        foreach ($rows as $row) {
            $item = ['id' => (int) $row['id'], 'label' => mb_substr((string) ($row['label'] ?? ''), 0, self::LABEL_LIMIT, 'UTF-8'),
                'slot' => max(0, (int) ($row['slot'] ?? 0)), 'npc' => ($row['default_npc'] ?? null) === '1',
                'narrator' => ($row['default_narrator'] ?? null) === '1'];
            $profiles[] = $item;
            if ($item['id'] === $select) {
                $chosen = $row;
            }
            if ($fallback === null && $item['npc']) {
                $fallback = $row;
            }
        }
        // A missing or deleted profile falls back to the NPC default, then the first.
        $chosen ??= $fallback ?? $rows[0];
        $metadata = is_array($chosen['metadata'] ?? null) ? $chosen['metadata']
            : (is_object($chosen['metadata'] ?? null) ? (array) $chosen['metadata'] : []);
        $catalog = self::catalog();
        $globals = ConfigManager::shared()->effectiveMany(array_keys($catalog));
        $settings = [];
        foreach ($catalog as $key => $definition) {
            $present = array_key_exists($key, $metadata) && $metadata[$key] !== null;
            $stored = $present ? $metadata[$key] : null;
            $value = null;
            if ($present && is_scalar($stored)) {
                $value = synthSettingsNormalizeScalar(is_bool($stored) ? ($stored ? 'true' : 'false') : (string) $stored,
                    ['type' => $definition['type']]);
            }
            $setting = ['key' => (string) $key, 'label' => $definition['label'], 'type' => $definition['type'],
                'present' => $present, 'value' => self::scalar($value, $definition),
                'global' => self::scalar($globals[$key] ?? null, $definition)];
            if ($definition['type'] === 'select') {
                $setting['options'] = array_map(static fn ($option): string => mb_substr((string) $option, 0, 128, 'UTF-8'),
                    $definition['options']);
            }
            foreach (['min', 'max'] as $limit) {
                if (isset($definition[$limit])) {
                    $setting[$limit] = $definition[$limit];
                }
            }
            $settings[] = $setting;
        }
        $label = (string) ($chosen['label'] ?? '');
        $prompt = (string) ($chosen['prompt'] ?? '');
        return ['profiles' => $profiles, 'profile' => [
            'id' => (int) $chosen['id'], 'revision' => (string) $chosen['revision'],
            'label' => mb_strlen($label, 'UTF-8') <= self::LABEL_LIMIT ? $label : null,
            'slot' => max(0, (int) ($chosen['slot'] ?? 0)),
            'prompt' => mb_strlen($prompt, 'UTF-8') <= self::PROMPT_LIMIT ? $prompt : null,
            'npc' => ($chosen['default_npc'] ?? null) === '1', 'narrator' => ($chosen['default_narrator'] ?? null) === '1',
            'settings' => $settings,
        ]];
    }

    /** A value the view can show: a valid scalar of the setting's type, else null. */
    private static function scalar(mixed $value, array $definition): bool|int|float|string|null {
        return match ($definition['type']) {
            'boolean' => is_bool($value) ? $value : null,
            'integer' => is_int($value) ? $value : null,
            'number' => is_int($value) || (is_float($value) && is_finite($value)) ? $value : null,
            default => is_string($value) && in_array($value, array_map('strval', $definition['options']), true) ? $value : null,
        };
    }
}
