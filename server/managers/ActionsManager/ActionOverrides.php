<?php

/**
 * The Action Editor's overrides of one action, as the owner scoped them for the Slim pages: its text (prompt name,
 * description, return message) and whether it is activated. Parameters, configuration and offers stay as declared.
 *
 * Writes go to core_action_custom through the action catalog's own upserts (Native/action_catalog.php), so the stored rows
 * and the catalog cache stay exactly as the classic Action Editor left them. Text is stored the classic way: "the PLAYER"
 * and "PLAYER" become #PLAYER_NAME#, "the NPC" and "NPC" #SYNTH_NAME#. Prompt names stay unique.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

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
     * @return array{code: string, activated: bool}
     * @throws ActionOverrideRefused When the action is unknown, a value is invalid or a prompt name is taken.
     */
    public static function apply(string $code, array $changes, bool $narratorOnly = false): array
    {
        $code = trim($code);
        if ($code === '' || strlen($code) > 128 || preg_match('/\A[A-Za-z0-9_.:-]+\z/', $code) !== 1) {
            throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'Name the action by its code name.');
        }
        $unknown = array_diff(array_keys($changes), [...self::TEXT_FIELDS, 'activated']);
        if ($changes === [] || $unknown !== []) {
            throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'Send action_name, description, return_message or activated.');
        }
        if (!synthActionCatalogDbReady()) {
            throw new ActionOverrideRefused(ActionOverrideRefused::UNAVAILABLE, 'The action catalog tables are not available yet.');
        }
        $row = synthGetActionCatalogRow($code);
        if (!is_array($row)) {
            throw new ActionOverrideRefused(ActionOverrideRefused::NOT_FOUND, 'No action has this code name.');
        }
        if ($narratorOnly && !synthActionCatalogToBool($row['available_to_narrator'] ?? false)) {
            throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'That action is not offered to the narrator.');
        }

        $text = [];
        foreach (self::TEXT_FIELDS as $field) {
            if (!array_key_exists($field, $changes)) {
                continue;
            }
            $value = $changes[$field];
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > ($field === 'action_name' ? self::MAX_NAME : self::MAX_TEXT)) {
                throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, $field . ' must be text of at most ' . ($field === 'action_name' ? self::MAX_NAME : self::MAX_TEXT) . ' characters.');
            }
            $text[$field] = self::forStorage($value);
        }
        if (array_key_exists('action_name', $text)) {
            if (trim($text['action_name']) === '') {
                throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'The prompt name cannot be blank.');
            }
            $conflict = synthFindActionCatalogActionNameConflict($text['action_name'], $code);
            if (is_array($conflict) && !empty($conflict['code_name'])) {
                throw new ActionOverrideRefused(ActionOverrideRefused::CONFLICT, 'The prompt name is taken by ' . trim((string) $conflict['code_name']) . '. Keep prompt names unique.');
            }
        }
        if (array_key_exists('activated', $changes) && !is_bool($changes['activated'])) {
            throw new ActionOverrideRefused(ActionOverrideRefused::INVALID, 'activated must be true or false.');
        }

        if ($text !== [] && !synthActionCatalogUpsertCustomTextFields($code, $text)) {
            throw new ActionOverrideRefused(ActionOverrideRefused::FAILED, 'The action text could not be saved.');
        }
        if (array_key_exists('activated', $changes) && !synthActionCatalogUpsertCustomToggle($code, $changes['activated'])) {
            throw new ActionOverrideRefused(ActionOverrideRefused::FAILED, 'The action could not be switched.');
        }
        $after = synthGetActionCatalogRow($code);

        return ['code' => $code, 'activated' => synthActionCatalogToBool(is_array($after) ? ($after['is_activated'] ?? false) : false)];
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
