<?php

/**
 * Actions other Fallout 4 mods registered with the game client through SYNTH's public mod API (capability
 * action.plugin, protocol/v2/schemas/plugin-actions.schema.json).
 *
 * The client lists them once, in its init (payload.plugin_actions). This class checks that list, offers each action to
 * the model beside the built-in ones (under the function name <mod>__<action>) and turns the model's choice into one
 * plugin_action wire action. The game hands it to the mod that registered it; the mod's result comes back as an
 * ordinary synth.action.result.v1. A declaration is data only: its text is shown to the model as written and its id
 * only routes the call back to the registering mod. It never names a game command, script, URL or built-in action.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use DomainException;

final class PluginActions
{
    public const CAPABILITY = 'action.plugin';
    public const WIRE_NAME = 'plugin_action';
    public const LIMIT = 16;
    public const DESCRIPTION_LIMIT = 300;
    public const ARGUMENT_DESCRIPTION_LIMIT = 200;
    public const ARGUMENT_LIMIT = 255;
    public const DEADLINE_MS = 30000;
    // <mod>.<action>: a mod id of at most 24 and an action of at most 32 lowercase letters, digits or underscores.
    private const ID_PATTERN = '/^([a-z][a-z0-9_]{0,23})\.([a-z][a-z0-9_]{0,31})$/D';

    /** @var array<string, list<array{id: string, description: string, argument?: string}>> Declarations by session:generation. */
    private static array $cache = [];

    /**
     * Checks an init's plugin_actions list against the closed contract and returns it unchanged.
     *
     * @return list<array{id: string, description: string, argument?: string}>
     * @throws DomainException When a shape, bound or id rule is wrong.
     */
    public static function validate(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > self::LIMIT) {
            throw new DomainException('invalid_plugin_actions');
        }
        $seen = [];
        foreach ($value as $declaration) {
            if (!is_array($declaration) || array_is_list($declaration)
                || array_diff(array_keys($declaration), ['id', 'description', 'argument']) !== []
                || !is_string($declaration['id'] ?? null) || preg_match(self::ID_PATTERN, $declaration['id']) !== 1
                || isset($seen[$declaration['id']])
                || !self::validText($declaration['description'] ?? null, self::DESCRIPTION_LIMIT)
                || (array_key_exists('argument', $declaration) && !self::validText($declaration['argument'], self::ARGUMENT_DESCRIPTION_LIMIT))) {
                throw new DomainException('invalid_plugin_actions');
            }
            $seen[$declaration['id']] = true;
        }

        return $value;
    }

    /**
     * Tells whether an init asks for plugin actions on a protocol that may have them.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isOffered(array $event): bool
    {
        return ($event['type'] ?? '') === 'init' && self::isAllowedOn($event);
    }

    /**
     * Tells whether an event's session negotiated plugin actions: v2 and the capability listed.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isAllowedOn(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2 && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * The function name the model sees and the legacy pipeline uses as the action's code: <mod>__<action>.
     */
    public static function codeName(string $id): string
    {
        return str_replace('.', '__', $id);
    }

    /**
     * The declarations of the request's session, as its current generation's init listed them; empty when the session
     * did not negotiate plugin actions or the init cannot be read.
     *
     * @param array<string, mixed> $event The decoded wire event of the request.
     * @return list<array{id: string, description: string, argument?: string}>
     */
    public static function forEvent($db, array $event): array
    {
        if (!self::isAllowedOn($event) || !is_string($event['session_id'] ?? null) || !is_int($event['generation'] ?? null)) {
            return [];
        }
        $key = $event['session_id'] . ':' . $event['generation'];
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }
        try {
            $stored = \Synth\Core\DbManager\Dao\ProtocolEventDao::current($db)->initPluginActions($event['session_id'], $event['generation']);
            $declarations = $stored === null ? [] : self::validate(json_decode($stored, true, flags: JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            // A stored init was checked when it arrived; an unreadable one offers nothing rather than failing the turn.
            $declarations = [];
        }

        return self::$cache[$key] = $declarations;
    }

    /**
     * The declaration whose function name is $code in this request, or null.
     *
     * @param array<string, mixed> $event The decoded wire event of the request.
     * @return array{id: string, description: string, argument?: string}|null
     */
    public static function find($db, array $event, string $code): ?array
    {
        foreach (self::forEvent($db, $event) as $declaration) {
            if (self::codeName($declaration['id']) === $code) {
                return $declaration;
            }
        }

        return null;
    }

    /**
     * The function entry the model is offered for one declaration. A declared argument becomes the one optional
     * string parameter "target", the slot the legacy command line carries.
     *
     * @param array{id: string, description: string, argument?: string} $declaration
     * @return array{name: string, description: string, parameters: array<string, mixed>}
     */
    public static function functionEntry(array $declaration): array
    {
        $properties = isset($declaration['argument'])
            ? ['target' => ['type' => 'string', 'description' => $declaration['argument']]]
            : (object) [];

        return [
            'name' => self::codeName($declaration['id']),
            'description' => $declaration['description'],
            'parameters' => ['type' => 'object', 'additionalProperties' => false, 'properties' => $properties, 'required' => []],
        ];
    }

    /**
     * The wire arguments of the model's choice: the action id and, when the action declares one, the trimmed argument.
     * Null when the model filled an argument the action does not take, or one that breaks the bounds.
     *
     * @param array{id: string, description: string, argument?: string} $declaration
     * @return array{plugin_action: string, argument?: string}|null
     */
    public static function arguments(array $declaration, string $argument): ?array
    {
        $argument = trim($argument);
        if ($argument === '') {
            return ['plugin_action' => $declaration['id']];
        }
        if (!isset($declaration['argument']) || !self::validText($argument, self::ARGUMENT_LIMIT)) {
            return null;
        }

        return ['plugin_action' => $declaration['id'], 'argument' => $argument];
    }

    /** Tests reset the per-request cache. */
    public static function resetForTest(): void
    {
        self::$cache = [];
    }

    // UTF-8, not only spaces, at most $limit characters, no control characters.
    private static function validText(mixed $text, int $limit): bool
    {
        return is_string($text) && mb_check_encoding($text, 'UTF-8') && trim($text) !== ''
            && mb_strlen($text, 'UTF-8') <= $limit && preg_match('/[\x00-\x1F\x7F]/', $text) !== 1;
    }
}
