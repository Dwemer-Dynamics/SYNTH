<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Core\Entities\System\LlmConnector;
use Synth\Core\Entities\System\Profile;
use Synth\Core\LlmDriver;
use Synth\Drivers\Llm\LlmWrapper;
use Synth\Managers\ConfigManager\ConfigManager;

/** Named models are opt-in. An absent key keeps the existing per-profile slot contract. */
final class ChatModes
{
    public static function supported(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2
            && in_array('control.menu', $event['capabilities'] ?? [], true)
            && in_array('control.chat_modes', $event['capabilities'] ?? [], true);
    }

    public static function validKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $key) === 1;
    }

    /** The dashboard and negotiated control ACK share the same credential-free projection. */
    public static function state(): array
    {
        $modes = LlmConnector::chatModes();
        $key = ConfigManager::shared()->get('conf', 'synth_chat_mode', '') ?? '';
        return [
            'selected' => $key === '' || $key === 'rotate' || isset($modes[$key]) ? $key : 'standard',
            'items' => array_map(static fn (array $row): array => [
                'key' => $row['mode_key'], 'name' => $row['name'], 'icon' => $row['icon'], 'color' => $row['color'],
            ], array_values($modes)),
        ];
    }

    public static function select(ConfigManager $config, string $key, ?object $db = null): void
    {
        if ($key !== '' && $key !== 'rotate' && (!self::validKey($key) || !isset(LlmConnector::chatModes($db)[$key]))) {
            throw new \DomainException('unknown_chat_mode');
        }
        if (!$config->set('conf', 'synth_chat_mode', $key)) {
            throw new \RuntimeException('control_write_failed');
        }
    }

    // Supply only positive connector IDs to the mode join. Deleted modes cannot be selected.
    private static function overrides(array $metadata): array {
        $ids = [];
        foreach ($metadata as $field => $value) {
            if (str_starts_with((string) $field, 'CHAT_MODE_CONNECTOR_') && (is_string($value) || is_int($value))
                && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]])) {
                $ids[substr($field, strlen('CHAT_MODE_CONNECTOR_'))] = (int) $value;
            }
        }
        return $ids;
    }

    /** Use the same dialogue eligibility checks for saved choices and each speaker inheriting a rotated mode. */
    public static function eligible(array $mode, ?LlmDriver $native): bool
    {
        if (empty($mode['connector_id'])) {
            return false;
        }
        $decisions = parse_url(\Synth\Drivers\Llm\Drivers\JevDecisionsDriver::ENDPOINT);
        $url = trim((string) $mode['url']);
        if (!\Synth\Core\DbManager\Connectors\LLMConnector::validEndpoint($url)) {
            return false;
        }
        $parts = parse_url($url);
        $model = strtolower(trim((string) $mode['model']));
        if ($model === '' || str_starts_with(ltrim($model, '~'), 'typesafe/jev-')
            || (strtolower($parts['host']) === $decisions['host'] && ($parts['path'] ?? '') === $decisions['path'])) {
            return false;
        }
        return $native !== null
            ? $native->supports($mode)
            : LlmWrapper::hasLegacyConnector((string) $mode['driver']);
    }

    /** Pick once for the exchange. Rechat inherits the key, never a model-supplied connector id. */
    public static function exchange(array $event, ?object $db = null, ?LlmDriver $native = null, ?array $profile = null): ?array
    {
        $control = $event['payload']['control'] ?? [];
        $key = $control['model_mode'] ?? null;
        if (!self::validKey($key) || !self::supported($event) || !in_array($event['type'], ['input_text', 'input_audio'], true)
            || ($control['mode'] ?? '') === 'NARRATOR') {
            return null;
        }
        if ($key !== 'rotate') {
            return ['key' => $key, 'rotated' => false];
        }
        // Admission and profile loading share one pick only on the same session and route.
        static $rotations = null;
        $rotations ??= new \WeakMap();
        $session = $db ?? \Synth\Bootstrap::db();
        $route = $native === null ? 'legacy' : 'native';
        $owner = [$event['session_id'], $event['generation'], $event['request_id']];
        $cached = $session === null ? null : ($rotations[$session][$route] ?? null);
        if (($cached['owner'] ?? null) === $owner) {
            return $cached['choice'];
        }
        $eligible = [];
        $metadata = $profile === null ? Profile::targetMetadata() : Profile::routingMetadata($profile);
        foreach (LlmConnector::chatModes($db, self::overrides($metadata)) as $mode) {
            $id = (int) $mode['connector_id'];
            if (!$id || isset($eligible[$id])) {
                continue;
            }
            if ($mode['in_rotation'] && self::eligible($mode, $native)) {
                $eligible[$id] = $mode['mode_key'];
            }
        }
        $choice = ['key' => $eligible === [] ? 'standard' : $eligible[array_rand($eligible)], 'rotated' => true];
        if ($session !== null) {
            $rotations[$session] ??= [];
            $rotations[$session][$route] = ['owner' => $owner, 'choice' => $choice];
        }
        return $choice;
    }

    /** Respect each speaker's rotation opt-in. Standard inherits this profile's primary until explicitly assigned. */
    public static function connector(array $profile, array $choice, ?object $db = null, ?LlmDriver $native = null): ?int
    {
        $metadata = Profile::routingMetadata($profile);
        $modes = LlmConnector::chatModes($db, self::overrides($metadata));
        $key = $choice['key'];
        if ($choice['rotated']) {
            if (!empty($modes[$key]['in_rotation'])
                && filter_var($metadata['LLM_RANDOMIZER_ENABLED'] ?? false, FILTER_VALIDATE_BOOLEAN)
                && self::eligible($modes[$key], $native)) {
                return (int) $modes[$key]['connector_id'];
            }
            // Standard need not participate in rotation, but neither fallback may be a decision model.
            if (self::eligible($modes['standard'] ?? [], $native)) {
                return (int) $modes['standard']['connector_id'];
            }
            $primary = (int) ($profile['llm_primary_id'] ?? 0);
            if ($primary <= 0) {
                return null;
            }
            $fallback = LlmConnector::chatModes($db, ['standard' => $primary])['standard'] ?? [];
            return (int) ($fallback['connector_id'] ?? 0) === $primary && self::eligible($fallback, $native)
                ? $primary : null;
        }
        $id = $modes[$key]['connector_id'] ?? $modes['standard']['connector_id'] ?? $profile['llm_primary_id'] ?? null;
        return $id === null ? null : (int) $id;
    }

    /** The legacy path also honours the forced local-provider override. */
    public static function legacyConnector(array $profile, array $choice): ?int
    {
        return \LLMRandomizer::getConnectorIdForField(['id' => self::connector($profile, $choice)], 'id');
    }
}
