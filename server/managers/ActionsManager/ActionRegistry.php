<?php

/**
 * Reads the built-in action declarations and merges the Action Editor's overrides over them.
 *
 * Every built-in row the server uses comes from here: the canonical code list, the base catalog rows, the function
 * entries the prompt shows and the effective row after an Action Editor edit. core_action keeps a copy of the base
 * rows for the Action Editor's combined view (synth.combined_core_action); the runtime no longer reads built-in rows
 * from it.
 *
 * An Action Editor row (core_action_custom) may change only (owner decision, 2026-12-08):
 * - text: the prompt name (action_name), the description, the follow-up return message and the description of a
 *   declared parameter;
 * - activation: is_activated and the npc, follower and narrator offers;
 * - its own follow-up settings (metadata.custom_config), which the editor has always kept.
 * Wire name, capability, parameter names, types and required list, receipt shape, confirmation and cooldown never
 * change: they are read from the declaration whatever the row says.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

final class ActionRegistry
{
    /** The longest overriding text the merge accepts, in bytes; longer text keeps the declared text. */
    public const MAX_OVERRIDE_TEXT_BYTES = 4000;

    /** @var array<string, ActionDeclaration>|null */
    private static ?array $byCode = null;

    /** @return list<ActionDeclaration> */
    public static function declarations(): array
    {
        return ActionDefinitions::all();
    }

    public static function find(string $code): ?ActionDeclaration
    {
        if (self::$byCode === null) {
            self::$byCode = [];
            foreach (ActionDefinitions::all() as $declaration) {
                self::$byCode[$declaration->code] = $declaration;
            }
        }

        return self::$byCode[$code] ?? null;
    }

    /** The declaration whose wire name (capability suffix) is $wire, or null. */
    public static function findByWireName(string $wire): ?ActionDeclaration
    {
        foreach (ActionDefinitions::all() as $declaration) {
            if ($declaration->wireName() === $wire) {
                return $declaration;
            }
        }

        return null;
    }

    /**
     * The 36 canonical action codes in prompt order.
     *
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_map(static fn (ActionDeclaration $declaration): string => $declaration->code, ActionDefinitions::all());
    }

    /**
     * The built-in catalog rows by code, with no override applied.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function baseRows(): array
    {
        $rows = [];
        foreach (ActionDefinitions::all() as $declaration) {
            $rows[$declaration->code] = $declaration->row();
        }

        return $rows;
    }

    /**
     * The function entries (name, description, parameters) of every built-in action, with no override applied.
     *
     * @return list<array{name: string, description: string, parameters: array<string, mixed>}>
     */
    public static function functionEntries(): array
    {
        return array_map(static fn (ActionDeclaration $declaration): array => [
            'name' => $declaration->promptName,
            'description' => $declaration->description,
            'parameters' => $declaration->parameters,
        ], ActionDefinitions::all());
    }

    /**
     * The effective catalog rows by code: each declaration's row with its Action Editor row merged over it.
     *
     * @param array<string, array<string, mixed>> $customRowsByCode Normalised core_action_custom rows by code name.
     * @return array<string, array<string, mixed>>
     */
    public static function rows(array $customRowsByCode): array
    {
        $rows = [];
        foreach (ActionDefinitions::all() as $declaration) {
            $rows[$declaration->code] = self::merge($declaration, $customRowsByCode[$declaration->code] ?? null);
        }

        return $rows;
    }

    /**
     * Merges one Action Editor row over a declaration; see the class comment for what it may change.
     *
     * @param array<string, mixed>|null $custom A core_action_custom row (JSON columns decoded or not).
     * @return array<string, mixed>
     */
    public static function merge(ActionDeclaration $declaration, ?array $custom): array
    {
        $row = $declaration->row();
        if ($custom === null) {
            return $row;
        }
        foreach (['action_name', 'description', 'return_message'] as $field) {
            $text = self::text($custom[$field] ?? null);
            // An empty name or description would leave the model a blank row; keep the declared text then.
            if ($text !== null && ($text !== '' || $field === 'return_message')) {
                $row[$field] = $text;
            }
        }
        foreach (['is_activated', 'available_to_npc', 'available_to_followers', 'available_to_narrator'] as $field) {
            if (array_key_exists($field, $custom)) {
                $row[$field] = self::flag($custom[$field]);
            }
        }
        $row['parameters_json'] = self::parameterTexts($declaration->parameters, self::json($custom['parameters_json'] ?? null));
        $customConfig = self::json($custom['metadata'] ?? null)['custom_config'] ?? null;
        if (is_array($customConfig) && $customConfig !== []) {
            $row['metadata']['custom_config'] = $customConfig;
        }

        return $row;
    }

    /**
     * Takes only new descriptions of declared parameters from an edited schema. Names, types, enums and the required
     * list stay as declared.
     *
     * @param array<string, mixed> $declared
     * @param array<string, mixed> $edited
     * @return array<string, mixed>
     */
    private static function parameterTexts(array $declared, array $edited): array
    {
        $editedProperties = is_array($edited['properties'] ?? null) ? $edited['properties'] : [];
        foreach ($declared['properties'] ?? [] as $name => $property) {
            $text = self::text($editedProperties[$name]['description'] ?? null);
            if ($text !== null && $text !== '' && is_array($property)) {
                $declared['properties'][$name]['description'] = $text;
            }
        }

        return $declared;
    }

    private static function text(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > self::MAX_OVERRIDE_TEXT_BYTES || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        return $value;
    }

    private static function flag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 't', 'true', 'yes', 'on'], true);
    }

    /** @return array<string, mixed> */
    private static function json(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
