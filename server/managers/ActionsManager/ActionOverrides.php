<?php

/**
 * The Action Editor's overrides of one action, as the owner scoped them for the Slim pages: its text (prompt name,
 * description, return message) and whether it is activated. Parameters, configuration and offers stay as declared.
 *
 * Text and activation share one locked write to core_action_custom. Text is stored the classic way: "the PLAYER"
 * and "PLAYER" become #PLAYER_NAME#, "the NPC" and "NPC" #SYNTH_NAME#. Prompt names stay unique.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use Synth\Core\Entities\System\ActionCustom;

require_once __DIR__ . '/Native/action_catalog.php';

final class ActionOverrides
{
    public const MAX_TEXT = 4000;
    public const MAX_NAME = 128;
    private const TEXT_FIELDS = ['action_name', 'description', 'return_message'];

    /**
     * Applies the given overrides of one action: any of action_name, description, return_message (text) and activated
     * (bool). $narratorOnly refuses an action the narrator is not offered (the Narrator page's switch).
     *
     * @param array<string, mixed> $changes
     * @return array{code: string, activated: bool, action: array}
     * @throws ActionOverrideRefused When the action is unknown, a value is invalid or a prompt name is taken.
     */
    public static function apply(string $code, array $changes, bool $narratorOnly = false): array
    {
        $code = trim($code);
        if ($code === '' || strlen($code) > 128 || preg_match('/\A[A-Za-z0-9_.:-]+\z/', $code) !== 1) {
            throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'Name the action by its code name.');
        }
        $expected = $changes['expected_revision'] ?? null;
        if (array_key_exists('expected_revision', $changes)) {
            if (!is_string($expected) || preg_match('/\A[a-f0-9]{64}\z/', $expected) !== 1) {
                throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'Send the revision returned by the catalog.');
            }
            unset($changes['expected_revision']);
        }
        $unknown = array_diff(array_keys($changes), [...self::TEXT_FIELDS, 'activated']);
        if ($changes === [] || $unknown !== []) {
            throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'Send action_name, description, return_message or activated.');
        }
        if (!synthActionCatalogDbReady()) {
            throw new ActionOverrideRefused(ActionOverrideRefused::UNAVAILABLE, 'The action catalog tables are not available yet.');
        }
        $patch = [];
        foreach (self::TEXT_FIELDS as $field) {
            if (!array_key_exists($field, $changes)) {
                continue;
            }
            $value = $changes[$field];
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > ($field === 'action_name' ? self::MAX_NAME : self::MAX_TEXT)) {
                throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, $field . ' must be text of at most ' . ($field === 'action_name' ? self::MAX_NAME : self::MAX_TEXT) . ' characters.');
            }
            $patch[$field] = self::forStorage($value);
            // Runtime tokens can expand beyond the registry's byte limit even for short input.
            if (strlen($patch[$field]) > ActionRegistry::MAX_OVERRIDE_TEXT_BYTES) {
                throw new ActionOverrideRefused(ActionOverrideRefused::INVALID,
                    $field . ' exceeds ' . ActionRegistry::MAX_OVERRIDE_TEXT_BYTES . ' bytes after name substitution.');
            }
        }
        if (array_key_exists('action_name', $patch)) {
            $patch['action_name'] = synthNormalizeActionCatalogDisplayActionName($patch['action_name']);
            if ($patch['action_name'] === '') {
                throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'The prompt name cannot be blank.');
            }
        }
        if (array_key_exists('activated', $changes) && !is_bool($changes['activated'])) {
            throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'activated must be true or false.');
        }

        if (isset($changes['activated'])) {
            $patch['activated'] = $changes['activated'];
        }

        try {
            return ActionCustom::withCatalogLock(static function () use ($code, $patch, $expected, $narratorOnly): array {
                synthActionCatalogResetCache();
                $row = synthGetActionCatalogRow($code);
                if (!is_array($row)) {
                    throw new ActionOverrideRefused(ActionOverrideRefused::NOT_FOUND, 'No action has this code name.');
                }
                if ($narratorOnly && !synthActionCatalogToBool($row['available_to_narrator'] ?? false)) {
                    throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'That action is not offered to the narrator.');
                }

                if ($expected !== null && $expected !== (ActionCatalog::readAction($code)['revision'] ?? null)) {
                    throw new ActionOverrideRefused(ActionOverrideRefused::STALE, 'This action changed. Reload before saving.');
                }
                if (array_intersect_key($patch, array_flip(self::TEXT_FIELDS)) !== []) {
                    $name = $patch['action_name'] ?? $row['action_name'];
                    $conflict = synthFindActionCatalogActionNameConflict($name, $code);
                    if (is_array($conflict) && !empty($conflict['code_name'])) {
                        throw new ActionOverrideRefused(ActionOverrideRefused::CONFLICT, 'The prompt name is taken by ' . trim((string) $conflict['code_name']) . '. Keep prompt names unique.');
                    }
                }
                if (!ActionCustom::patchCatalog($code, $patch, self::missingDefaults($code))) {
                    throw new ActionOverrideRefused(ActionOverrideRefused::FAILED, 'The action could not be saved.');
                }
                $after = ActionCatalog::readAction($code);
                if ($after === null) {
                    throw new ActionOverrideRefused(ActionOverrideRefused::FAILED, 'The saved action could not be read.');
                }

                return ['code' => $code, 'activated' => $after['activated'], 'action' => $after];
            });
        } catch (\Doctrine\DBAL\Exception) {
            throw new ActionOverrideRefused(ActionOverrideRefused::FAILED, 'The action could not be saved.');
        } finally {
            synthActionCatalogResetCache();
        }
    }

    /** Use raw defaults only for an unbacked built-in. Catalog reads fold case and trim stored codes. */
    private static function missingDefaults(string $code): ?array {
        $owner = null;
        foreach (ActionRegistry::declarations() as $declaration) {
            if (strcasecmp(trim($declaration->code), $code) !== 0) {
                continue;
            }
            if ($owner !== null || $declaration->code !== $code) {
                throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'The action code is ambiguous.');
            }
            $owner = $declaration;
        }

        // An exact base and its exact override are one action. A differently spelled match is unsafe to edit.
        $stored = false;
        foreach (ActionCustom::storedCodes() as $candidate) {
            if (strcasecmp(trim($candidate), $code) !== 0) {
                continue;
            }
            if ($candidate !== $code) {
                throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'The action code is ambiguous.');
            }
            $stored = true;
        }

        return $stored ? null : $owner?->row();
    }

    /** The classic editor's storage form: player and NPC words become the runtime name tokens. */
    private static function forStorage(string $text): string
    {
        $text = (string) preg_replace('/\b[Tt]he\s+PLAYER\b/u', '#PLAYER_NAME#', $text);
        $text = (string) preg_replace('/\bPLAYER\b/u', '#PLAYER_NAME#', $text);
        $text = (string) preg_replace('/\b[Tt]he\s+NPC\b/u', '#SYNTH_NAME#', $text);

        return (string) preg_replace('/\bNPC\b/u', '#SYNTH_NAME#', $text);
    }
}
