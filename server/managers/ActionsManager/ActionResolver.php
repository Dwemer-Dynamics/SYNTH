<?php

/**
 * One resolution path for every built-in action: registry rows, then a typed choice, then eligibility, then the
 * existing payload encoders.
 *
 * 1. Registry rows. ActionRegistry gives the declared rows with the Action Editor's text and activation merged in;
 *    functions.php turns them into the prompt's function list (FUNCTIONS) and the enabled codes.
 * 2. Typed choice. The model's own reply, Jev and the two-step call pick one code. Jev and two-step ask through
 *    TypedChoice (managers/DecisionManager); options() builds their closed list from the registry, and offerable()
 *    keeps out an action the game could not carry out now.
 * 3. Eligibility. admit() checks the chosen action once more where it is about to be sent: its game-time cooldown
 *    and, for a player-confirmed action, that the game can ask the player. A refusal sends nothing and leaves a
 *    refused receipt for the NPC's next turn.
 * 4. Encoders. An admitted action goes through the existing encoders (synthEncodeActionLine,
 *    synth_protocol_action_from_legacy_line). A player-confirmed action gets confirmation() on its wire action.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

final class ActionResolver
{
    /** The v2 capability of a game that asks the player before a player-confirmed action. */
    public const PLAYER_CONFIRM_CAPABILITY = 'action.player_confirm';

    /** How long the game keeps a confirmation open, in milliseconds (as long as a sale offer's box). */
    public const CONFIRM_DEADLINE_MS = 60000;

    /** The longest confirmation summary the player is shown, in characters. */
    public const CONFIRM_SUMMARY_MAX = 200;

    /**
     * The closed option list of a typed choice over action codes: the registry's codes among $descriptions, in the
     * caller's order, each with a one-line description (the code when the description is empty).
     *
     * @param array<string, string> $descriptions Code => effective prompt description.
     * @return list<array{id: string, description: string}>
     */
    public static function options(array $descriptions): array
    {
        $options = [];
        foreach ($descriptions as $code => $description) {
            $code = (string) $code;
            if (ActionRegistry::find($code) === null) {
                continue;
            }
            $line = trim(preg_replace('/\R+/u', ' ', (string) $description) ?? '');
            $options[] = ['id' => $code, 'description' => $line === '' ? $code : $line];
        }

        return $options;
    }

    /**
     * True when a choice may offer the action at all in this request: it is declared, and a player-confirmed action
     * has a game that can ask the player. The cooldown is left to the offer filter and to admit().
     *
     * @param array<string, mixed> $event
     * @param list<string> $capabilities
     */
    public static function offerable(string $code, array $event, array $capabilities): bool
    {
        $declaration = ActionRegistry::find($code);
        if ($declaration === null) {
            return false;
        }

        return !$declaration->needsPlayerConfirm() || ActionEligibility::confirmAvailable($event, $capabilities);
    }

    /**
     * Checks a chosen action where it is about to be sent. A refusal is logged and, on a v2 request, stored as a
     * refused receipt for the actor.
     *
     * @return array{admitted: bool, reason: string, declaration: ?ActionDeclaration}
     */
    public static function admit(string $code, string $actorName, ?string $actorFormId = null, ?object $db = null): array
    {
        $declaration = ActionRegistry::find($code);
        $verdict = ActionEligibility::evaluate($declaration, $declaration === null ? [] : ActionEligibility::facts($declaration));
        if ($verdict['eligible']) {
            return ['admitted' => true, 'reason' => $verdict['reason'], 'declaration' => $declaration];
        }
        if (class_exists(\Synth\Lib\Logger::class)) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'ActionResolver', "Action {$code} was not sent: {$verdict['reason']}"
                . ($verdict['remaining_seconds'] > 0 ? " ({$verdict['remaining_seconds']} game seconds left)." : '.'));
        }
        if ($declaration !== null && in_array($verdict['reason'], [ActionEligibility::COOLDOWN, ActionEligibility::CONFIRM_UNAVAILABLE], true)) {
            $scope = self::requestScope();
            if ($scope !== null && trim($actorName) !== '') {
                $now = ActionEligibility::gameSeconds(\Synth\Bootstrap::gameRequest()[2] ?? null) ?? 0;
                ActionReceipt::record($db ?? (\Synth\Bootstrap::db() ?? null),
                    ActionReceipt::refusal($scope, trim($actorName), $actorFormId, $code, $verdict['reason'], $now));
            }
        }

        return ['admitted' => false, 'reason' => $verdict['reason'], 'declaration' => $declaration];
    }

    /**
     * The confirmation a player-confirmed wire action carries: the mode and one line the game shows the player.
     * The line is the declaration's own return message with the action's arguments filled in, never Action Editor
     * text, so the player always sees what will really happen.
     *
     * @param array<string, mixed> $arguments The wire action's arguments.
     * @return array{mode: string, summary: string}
     */
    public static function confirmation(ActionDeclaration $declaration, array $arguments, ?string $targetName = null): array
    {
        $target = trim((string) ($targetName ?? ($arguments['target_name'] ?? '')));
        if ($declaration->code === 'DirectorCommand') {
            $summary = 'Director: ' . trim((string) ($arguments['instruction'] ?? ($arguments['message'] ?? '')));
        } else {
            $summary = strtr($declaration->returnMessage, [
                '#TARGET#' => $target === '' ? 'the player' : $target,
                '#AMOUNT#' => (string) ($arguments['amount'] ?? ''),
                '#ITEM#' => (string) ($arguments['item'] ?? ''),
                '#LOCATION#' => (string) ($arguments['location'] ?? ''),
            ]);
        }
        $summary = trim(preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $summary) ?? '');
        if (mb_strlen($summary, 'UTF-8') > self::CONFIRM_SUMMARY_MAX) {
            $summary = rtrim(mb_substr($summary, 0, self::CONFIRM_SUMMARY_MAX - 3, 'UTF-8')) . '...';
        }

        return ['mode' => ActionDeclaration::CONFIRM_PLAYER, 'summary' => $summary === '' ? $declaration->code : $summary];
    }

    /** @return array{request_id: string, session_id: string, generation: int}|null */
    private static function requestScope(): ?array
    {
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? null;
        if (!is_array($event) || ($event['protocol_version'] ?? 1) !== 2 || !is_string($event['session_id'] ?? null)
            || !is_string($event['request_id'] ?? null) || $event['session_id'] === '' || $event['request_id'] === '') {
            return null;
        }

        return ['request_id' => $event['request_id'], 'session_id' => $event['session_id'], 'generation' => max(0, intval($event['generation'] ?? 0))];
    }
}
