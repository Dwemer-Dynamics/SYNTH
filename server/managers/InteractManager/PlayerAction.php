<?php

declare(strict_types=1);

namespace Synth\Managers\InteractManager;

use Synth\Bootstrap;
use Synth\Core\Entities\System\RuntimeContext;
use Synth\Lib\RuntimeTemp;
use Synth\Managers\ConfigManager\ConfigManager;

/**
 * A described Interact action from the flat wheel: typed text the player does rather than says, with the
 * chosen inventory item and amount when there is one. It rides on input_text as payload.player_action and on
 * the wheel's existing grants, because the v2 capability manifest is full. The NPC answers through the ordinary
 * dialogue turn and its normal action allowlist; this class only validates the field and words the turn.
 */
final class PlayerAction
{
    public const MODES = ['STANDARD', 'WHISPER', 'CLOSE', 'SHOUT'];
    private const CAPABILITIES = ['menu.profile_scene.v1', 'action.inventory_observation'];

    public static function present(array $event): bool
    {
        return ($event['type'] ?? null) === 'input_text' && is_array($event['payload'] ?? null)
            && array_key_exists('player_action', $event['payload']);
    }

    /** The ingress issue for an invalid player_action, or null when it is absent or valid. */
    public static function issue(array $event): ?array
    {
        if (!self::present($event)) return null;
        $invalid = ['field' => 'payload.player_action', 'issue' => 'invalid'];
        $payload = $event['payload'];
        $action = $payload['player_action'];
        if (($event['protocol_version'] ?? null) !== 2 || ($event['runtime_variant'] ?? null) !== 'flat'
            || !is_int($event['context_sequence'] ?? null) || $event['context_sequence'] < 1
            || array_diff(self::CAPABILITIES, is_array($event['capabilities'] ?? null) ? $event['capabilities'] : [])) {
            return ['field' => 'capabilities', 'issue' => 'flat_wheel_interact_required'];
        }
        if (array_key_exists('intent', $payload) || array_key_exists('selected_reply', $payload)
            || array_key_exists('audience_intent', $payload)
            || (isset($payload['control']) && !in_array($payload['control']['mode'] ?? null, self::MODES, true))) {
            return $invalid;
        }
        if (!is_array($action) || ($action !== [] && array_is_list($action)) || array_diff(array_keys($action), ['item', 'count'])
            || array_key_exists('item', $action) !== array_key_exists('count', $action)) {
            return $invalid;
        }
        if (array_key_exists('item', $action)) {
            $item = $action['item'];
            if (!is_string($item) || $item === '' || strlen($item) > 255 || !mb_check_encoding($item, 'UTF-8')
                || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $item) === 1 || trim($item) === ''
                || !is_int($action['count']) || $action['count'] < 1 || $action['count'] > 1000000) {
                return $invalid;
            }
        }
        return null;
    }

    /**
     * Why the Interact settings turn this described action down now (interact_disabled, interact_too_far or
     * rate_limited), or null to admit it, as CHIM's planner gate: Interact and Describe Your Own Actions must both be on,
     * and at most INTERACT_RATE_PER_MINUTE described actions are admitted per game session in any 60 seconds. A repeated
     * request id is not counted twice. A rate file that cannot be opened or locked turns the action down.
     */
    public static function refusal(array $event): ?string
    {
        if (!self::present($event)) return null;
        // Admission runs before the turn opens its database session (as SpectatorAdmission), so it reads through its own.
        $db = Bootstrap::db() ?? Bootstrap::boot(dirname(__DIR__, 2))->db;
        $settings = ConfigManager::forSession($db)->effectiveMany(['INTERACT_ENABLED', 'INTERACT_FREETEXT', 'INTERACT_RATE_PER_MINUTE']);
        if ($settings['INTERACT_ENABLED'] === false || $settings['INTERACT_FREETEXT'] === false) return 'interact_disabled';
        if (!self::inReach($event['session_id'], $event['generation'], $event['context_sequence'], $db)) return 'interact_too_far';
        $handle = @fopen(RuntimeTemp::path('interact-actions.rate'), 'c+');
        if ($handle === false) return 'rate_limited';
        try {
            if (!flock($handle, LOCK_EX)) return 'rate_limited';
            $now = time();
            $seen = json_decode((string) stream_get_contents($handle), true);
            $seen = array_filter(is_array($seen) ? $seen : [], static fn ($at) => is_int($at) && $at > $now - 60 && $at <= $now);
            $session = $event['session_id'].'|';
            if (isset($seen[$session.$event['request_id']])) return null;
            $recent = count(array_filter(array_keys($seen), static fn ($key) => str_starts_with((string) $key, $session)));
            if ($recent >= max(1, (int) $settings['INTERACT_RATE_PER_MINUTE'])) return 'rate_limited';
            $seen[$session.$event['request_id']] = $now;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($seen, JSON_THROW_ON_ERROR));
            fflush($handle);
            return null;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Whether the NPC picked on the wheel stood within INTERACT_MAX_RANGE when the game published it. 0 leaves the wheel's
     * own reach; with a reach set, a publication without the NPC's distance is out of reach. */
    public static function inReach(string $sessionId, int $generation, int $sequence, ?object $db = null): bool
    {
        $settings = $db === null ? ConfigManager::shared() : ConfigManager::forSession($db);
        $reach = (int) $settings->effective('INTERACT_MAX_RANGE');
        if ($reach < 1) return true;
        $distance = RuntimeContext::targetDistance($sessionId, $generation, $sequence, $db);
        return $distance !== null && $distance <= $reach;
    }

    /** Whether this turn is a described action the NPC only takes note of, because NPC Reactions is off. */
    public static function endsWithoutReply(array $event): bool
    {
        return self::present($event) && ConfigManager::shared()->effective('INTERACT_NPC_REACTION') === false;
    }

    /** The player's line as history keeps it: the action in asterisks and the item it uses ("x<count>" above one).
     * Unchanged for speech. */
    public static function historyText(array $event, string $text): string
    {
        if (!self::present($event) || trim($text) === '') return $text;
        $line = '*'.trim(str_replace('*', '', $text)).'*';
        $action = $event['payload']['player_action'];
        if (is_array($action) && isset($action['item'], $action['count'])) {
            $item = trim(str_replace(['(', ')', '*'], '', $action['item']));
            if ($item !== '') $line .= ' (using '.$item.($action['count'] > 1 ? ' x'.$action['count'] : '').')';
        }
        return $line;
    }

    /** Decorate only the final user message, so the model reacts to an action rather than answering speech. */
    public static function promptText(array $event, string $text): string
    {
        if (!self::present($event) || trim($text) === '') return $text;
        return "The player does this instead of speaking. React to the action in character.\n".$text;
    }
}
