<?php

// Select one model before spending a feature's one-call budget.
declare(strict_types=1);

namespace Synth\Managers\DecisionManager;

use Synth\Core\DbManager\Connectors\LLMConnector;
use Synth\Drivers\Llm\Drivers\JevDecisionsDriver;
use Synth\Drivers\Llm\PlayerRewriteDriver;

final class DecisionRoute
{
    // Existing installations keep their feature switches. An explicit off blocks both routes.
    public static function enabled(): bool
    {
        return filter_var(\Synth\Bootstrap::config('DECISIONS_ENABLED') ?? true, FILTER_VALIDATE_BOOLEAN);
    }

    // Reject malformed IDs instead of silently selecting the numeric prefix.
    private static function id(string $key): int
    {
        $value = \Synth\Bootstrap::config($key);
        return is_int($value) || is_string($value)
            ? (int) filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]])
            : 0;
    }

    // A dedicated assignment is never used as a chat endpoint.
    public static function connector(): int
    {
        if (!self::enabled()) {
            return 0;
        }
        $id = self::id('CORE_CONNECTOR_DECISION');
        if ($id > 0 && JevDecisionsDriver::connector($id) !== null) {
            return $id;
        }
        $small = self::chat();
        return $small === $id ? 0 : $small;
    }

    // Preserve an explicit task-specific chat assignment, including when it needs repair.
    public static function chat(?string $role = null): int
    {
        if (!self::enabled()) {
            return 0;
        }
        $id = ($role === null ? 0 : self::id($role)) ?: self::id('CORE_CONNECTOR_SMALL');
        $row = $id > 0 ? (new LLMConnector())->getById($id) : null;
        return is_array($row) && self::supportsChat($row) ? $id : 0;
    }

    // Apply the bounded chat driver's validation also when saving and previewing settings.
    public static function supportsChat(array $row): bool
    {
        return PlayerRewriteDriver::supportsDecisionChat($row);
    }

    // The connector was resolved for this question only. Never retry a billed call.
    public static function choice(int $id, float $floor = TypedChoice::CONFIDENCE_FLOOR): TypedChoice
    {
        if (!self::enabled() || $id <= 0) {
            return new TypedChoice(enabled: false);
        }
        return self::dedicated($id) ? TypedChoice::forJevConnector($id, $floor) : TypedChoice::forChatConnector($id, $floor);
    }

    // A valid Small connector cannot be a Jev model.
    public static function dedicated(int $id): bool
    {
        return $id > 0 && $id === self::id('CORE_CONNECTOR_DECISION');
    }
}
